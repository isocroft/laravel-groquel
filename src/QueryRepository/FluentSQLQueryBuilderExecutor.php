<?php

namespace Groquel\Laravel\QueryRepository;

use Closure;
use Throwable;
use \Exception;

use Groquel\Laravel\Events\QueryTransactionRolledBack;
use Groquel\Laravel\QueryHandlerSupport\TransactionCacheJournal;
use Groquel\Laravel\QueryHandlerTasks\EloquentQueryBuilderTask;
use Groquel\Laravel\QueryHandlers\StorageQueryTaskHandler;
use Groquel\Laravel\QueryHandlerSupport\StorageQueryTaskHandlersManager;

use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Executor for query tasks.
 */
final class FluentSQLQueryBuilderExecutor {
  /**
   *
   * @var EloquentQueryBuilderTask[] $queryBuilderTasks
   */
  private array $queryBuilderTasks;

  /**
   * @var StorageQueryTaskHandlersManager $queryManager
   */
  private StorageQueryTaskHandlersManager $queryManager;

  /**
   * Connection used for the transaction around a batch (null = default).
   *
   * @var string|null
   */
  private ?string $connectionName;

  /**
   * Called with a QueryTransactionRolledBack event when a batch rolls back.
   *
   * @var list<Closure(QueryTransactionRolledBack): void>
   */
  private array $rollbackListeners = [];

  /**
   * @param StorageQueryTaskHandlersManager $queryManager
   * @param string|null $connectionName
   */
  public function __construct(StorageQueryTaskHandlersManager $queryManager, ?string $connectionName = null) {
    $this->queryBuilderTasks = [];
    $this->queryManager = $queryManager;
    $this->connectionName = $connectionName;
  }
  
  /**
   * Registers a listener for batch rollbacks.
   *
   * @param Closure(QueryTransactionRolledBack): void $listener
   * @return void
   */
  public function addRollbackListener(Closure $listener): void {
    $this->rollbackListeners[] = $listener;
  }

  /**
   *
   * @param StorageQueryTaskHandler $newRootHandler
   * @return void
   */
  public function setNewRootHandler(StorageQueryTaskHandler $newRootHandler): void {
    $this->queryBuilderTasks = [];
    $this->queryManager->swapRootHandler($newRootHandler);
  }

  /**
   * Records a task and runs it through the chain immediately.
   *
   * @param QueryBuilder|Closure $queryBuilder
   * @param string $nameOfDeferedMethodToCall
   * @param array $defferedMethodArguments
   *
   * @return mixed
   */
  public function runExecutorBuildTask(
    QueryBuilder|Closure $queryBuilder,
    string $nameOfDeferredMethodToCall,
    array $deferredMethodArguments = []
  ): mixed {
    $queryBuilderTask = $this->recordExecutorBuilderTask(
      $queryBuilder,
      $nameOfDeferredMethodToCall,
      $deferredMethodArguments
    );

    // if ($queryBuilderTask->isExecuted()) { return ... }

    $result = $this->queryManager->execute($queryBuilderTask);

    /* @HINT: mark it here so `extractExecutorResults()` doesn't run it a second time. */
    $queryBuilderTask->setAsCompletelyExecuted();

    return $result;
  }

  /**
   *
   * @param QueryBuilder|Closure $queryBuilder
   * @param string $nameOfDeferedMethodToCall
   * @param array $defferedMethodArguments
   *
   * @return EloquentQueryBuilderTask
   */
  public function recordExecutorBuilderTask (
    QueryBuilder|Closure $queryBuilder,
    string $nameOfDeferredMethodToCall,
    array $deferredMethodArguments = []
  ): EloquentQueryBuilderTask {
    $queryBuilderTask = new EloquentQueryBuilderTask(
      $queryBuilder,
      $nameOfDeferredMethodToCall,
      $deferredMethodArguments
    );
    $this->queryBuilderTasks[] = $queryBuilderTask;

    return $queryBuilderTask;
  }

  /**
   * Get the last executed task.
   * 
   * @return string
   */
  public function getLastExecutedSQLQueryAsString (): string {
    for ($index = count($this->queryBuilderTasks) - 1; $index >= 0; $index--) {
      $lastQueryBuilderTask = $this->queryBuilderTasks[$index];
      if ($lastQueryBuilderTask->isExecuted()) {
        return $lastQueryBuilderTask->getQueryBuilderSqlString();
      }
    }

    return "";
  }

  /**
   *
   * @throws Exception
   *
   * @return mixed[] results keyed by explicit query key, or by cache key when no key was set
   */
  public function extractExecutorResults (): array {
    $connection = DB::connection($this->connectionName);
    $connectionName = $connection->getName();
    $queryKeys = array_map(
      fn (EloquentQueryBuilderTask $task): string => $task->getQueryKey(),
      array_values(array_filter($this->queryBuilderTasks, fn ($task) => !$task->isExecuted()))
    );
    
    /* @HINT: start each batch with a clean report so an older rollback isn't reported again. */
    TransactionCacheJournal::takeInvalidatedKeys($connectionName);
  
    try {
      $results = $connection->transaction(function () {
        $executorResults = array();

        foreach ($this->queryBuilderTasks as $queryBuilderTask) {
          if ($queryBuilderTask->isExecuted()) {
            continue;
          }

          /**
           *
           * @HINT:  Results arrive as the callback's last argument.
           */
          $queryBuilderTask->setPreviousResults($executorResults);

          $resultKey = $queryBuilderTask->hasExplicitQueryKey()
            ? $queryBuilderTask->getQueryKey()
            : $queryBuilderTask->getQueryCacheKey();

          $executorResults[$resultKey] = $this->queryManager->execute(
            $queryBuilderTask
          );

          /* @NOTE: DatabaseQueryTaskHandler marks DB-served tasks as executed; cache hits must be marked too. */
          $queryBuilderTask->setAsCompletelyExecuted();
        }

        return $executorResults;
      });

      if ($connection->transactionLevel() === 0) {
        TransactionCacheJournal::committed($connectionName, 0);
      }
    } catch (Throwable $error) {
      $this->reportRollback($connection->transactionLevel(), $connectionName, $queryKeys, $error);
      
      throw $error;      
    } finally {
      /* @HINT: Only keep last query task so the list doesn't consume memory unbounded */
      $lastTask = end($this->queryBuilderTasks);
      $this->queryBuilderTasks = ($lastTask !== false && $lastTask->isExecuted()) ? [$lastTask] : [];
    }

    return $results;
  }

  /**
   * Forgets cache entries built from the rolled-back data, then notifies.
   *
   * @INFO: The caller still receives the original exception (re-thrown by
   *         `extractExecutorResults()`); this only adds the report.
   *
   * @param int $levelAfterRollback
   * @param string $connectionName
   * @param list<string> $queryKeys
   * @param Throwable $error
   * @return void
   */
  private function reportRollback(int $levelAfterRollback, string $connectionName, array $queryKeys, Throwable $error): void {
    /* @NOTE: a no-op when the TransactionRolledBack event already did the work. */
    TransactionCacheJournal::rolledBack($connectionName, $levelAfterRollback);

    $event = new QueryTransactionRolledBack(
      $connectionName,
      TransactionCacheJournal::takeInvalidatedKeys($connectionName),
      $queryKeys,
      $error
    );
    
    $container = Container::getInstance();

    if ($container->bound('events')) {
      $container->make('events')->dispatch($event);
    }
    
    foreach ($this->rollbackListeners as $listener) {
      $listener($event);
    }
  }
}
