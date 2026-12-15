<?php

namespace Groquel\Laravel\QueryRepository;

use Exception;
use Groquel\Laravel\Events\QueryTransactionRolledBack;
use Groquel\Laravel\QueryHandlers\StorageQueryTaskHandler;
use Groquel\Laravel\QueryHandlerSupport\StorageQueryTaskHandlersManager;
use Groquel\Laravel\QueryHandlerSupport\TransactionCacheJournal;
use Groquel\Laravel\QueryHandlerTasks\EloquentQueryBuilderTask;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Executor for query tasks.
 */
final class FluentSQLQueryBuilderExecutor
{
    /**
     * @var EloquentQueryBuilderTask[]
     */
    private array $queryBuilderTasks;

    /**
     * Called with a QueryTransactionRolledBack event when a batch rolls back.
     *
     * @var list<\Closure(QueryTransactionRolledBack): void>
     */
    private array $rollbackListeners = [];

    public function __construct(private readonly StorageQueryTaskHandlersManager $queryManager, /**
     * Connection used for the transaction around a batch (null = default).
     */
    private readonly ?string $connectionName = null)
    {
        $this->queryBuilderTasks = [];
    }

    /**
     * Registers a listener for batch rollbacks.
     *
     * @param \Closure(QueryTransactionRolledBack): void $listener
     */
    public function addRollbackListener(\Closure $listener): void
    {
        $this->rollbackListeners[] = $listener;
    }

    public function setNewRootHandler(StorageQueryTaskHandler $newRootHandler): void
    {
        $this->queryBuilderTasks = [];
        $this->queryManager->swapRootHandler($newRootHandler);
    }

    /**
     * Records a task and runs it through the chain immediately.
     */
    public function runExecutorBuildTask(
        \Closure|QueryBuilder $queryBuilder,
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

        // @HINT: mark it here so `extractExecutorResults()` doesn't run it a second time.
        $queryBuilderTask->setAsCompletelyExecuted();

        return $result;
    }

    public function recordExecutorBuilderTask(
        \Closure|QueryBuilder $queryBuilder,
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
     */
    public function getLastExecutedSQLQueryAsString(): string
    {
        for ($index = count($this->queryBuilderTasks) - 1; $index >= 0; --$index) {
            $lastQueryBuilderTask = $this->queryBuilderTasks[$index];
            if ($lastQueryBuilderTask->isExecuted()) {
                return $lastQueryBuilderTask->getQueryBuilderSqlString();
            }
        }

        return '';
    }

    /**
     * @return mixed[] results keyed by explicit query key, or by cache key when no key was set
     *
     * @throws \Exception
     */
    public function extractExecutorResults(): array
    {
        $connection = DB::connection($this->connectionName);
        $connectionName = $connection->getName();
        $queryKeys = array_map(
            fn (EloquentQueryBuilderTask $task): string => $task->getQueryKey(),
            array_values(array_filter($this->queryBuilderTasks, fn ($task) => !$task->isExecuted()))
        );

        // @HINT: start each batch with a clean report so an older rollback isn't reported again.
        TransactionCacheJournal::takeInvalidatedKeys($connectionName);

        try {
            $results = $connection->transaction(function () {
                $executorResults = [];

                foreach ($this->queryBuilderTasks as $queryBuilderTask) {
                    if ($queryBuilderTask->isExecuted()) {
                        continue;
                    }

                    // @HINT:  Results arrive as the callback's last argument.
                    $queryBuilderTask->setPreviousResults($executorResults);

                    $resultKey = $queryBuilderTask->hasExplicitQueryKey()
                      ? $queryBuilderTask->getQueryKey()
                      : $queryBuilderTask->getQueryCacheKey();

                    $executorResults[$resultKey] = $this->queryManager->execute(
                        $queryBuilderTask
                    );

                    // @NOTE: DatabaseQueryTaskHandler marks DB-served tasks as executed; cache hits must be marked too.
                    $queryBuilderTask->setAsCompletelyExecuted();
                }

                return $executorResults;
            });

            if (0 === $connection->transactionLevel()) {
                TransactionCacheJournal::committed($connectionName, 0);
            }
        } catch (\Throwable $error) {
            $this->reportRollback($connection->transactionLevel(), $connectionName, $queryKeys, $error);

            throw $error;
        } finally {
            // @HINT: Only keep last query task so the list doesn't consume memory unbounded
            $lastTask = end($this->queryBuilderTasks);
            $this->queryBuilderTasks = (false !== $lastTask && $lastTask->isExecuted()) ? [$lastTask] : [];
        }

        return $results;
    }

    /**
     * Forgets cache entries built from the rolled-back data, then notifies.
     *
     * @INFO: The caller still receives the original exception (re-thrown by
     *         `extractExecutorResults()`); this only adds the report.
     *
     * @param list<string> $queryKeys
     */
    private function reportRollback(int $levelAfterRollback, string $connectionName, array $queryKeys, \Throwable $error): void
    {
        // @NOTE: a no-op when the TransactionRolledBack event already did the work.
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
