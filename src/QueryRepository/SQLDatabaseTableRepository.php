<?php

namespace Groquel\Laravel\QueryRepository;

use Closure;
use \Exception as Exception;

use Groquel\Laravel\QueryHandlerTasks\EloquentQueryBuilderTask;
use Groquel\Laravel\QueryHandlers\StorageQueryTaskHandler;
use Groquel\Laravel\QueryHandlerSupport\StorageQueryTaskHandlersManager;
use Groquel\Laravel\QueryRepository\FluentSQLQueryBuilderExecutor;
use Groquel\Laravel\Events\QueryTransactionRolledBack;

use Illuminate\Database\Eloquent\Model as RootModel;
use Illuminate\Database\Eloquent\Builder as QueryBuilder;

abstract class SQLDatabaseTableRepository {
  /**
   * @var FluentSQLQueryBuilderExecutor $executor
   */
  private $executor;

  /**
   * @var RootModel|null $dataModel
   */
  private $dataModel;

  /**
   * @param StorageQueryTaskHandler[] $storageQueryHandlers
   * @throws Exception
   */
  public function __construct(array $storageQueryHandlers = [], ?RootModel $dataModel = null) {
    $queryManager = new StorageQueryTaskHandlersManager($storageQueryHandlers);
    $this->dataModel = is_null($dataModel) ? $dataModel : $this->checkRootModelFullClassname($dataModel);
    $this->executor = new FluentSQLQueryBuilderExecutor(
      $queryManager,
      /* @HINT: run each batch's transaction on the model's own connection. */
      $this->dataModel?->getConnectionName()
    );
  }

  /**
   * @param RootModel $rootDataModel
   * @throws Exception
   *
   * @return RootModel
   */
   private function checkRootModelFullClassname($rootDataModel) {
     $classNameString = $this->getRootModelFullClassName();

     if (get_class($rootDataModel) !== $classNameString) {
       throw new Exception("RootModel object is not an instance of class: ".$classNameString);
     }

     return $rootDataModel;
   }

   /**
    *
    * @return string
    */
   abstract public function getRootModelFullClassName(): string;

  /**
   *
   * @return string
   */
  final protected function getLastExecutedSQLQueryAsString(): string {
    return $this->executor->getLastExecutedSQLQueryAsString();
  }

  /**
    * 
    * @throws Exception
    *
    * @return string
    */
  public function getTableName(): string {
    if (is_null($this->dataModel)) {
      throw new Exception("RootModel instance for repository: '".get_called_class()."' is null");
    }

    return $this->dataModel->getTable();
  }

  /**
    * 
    * @throws Exception
    *
    * @return QueryBuilder
    */
  protected function getQueryBuilder(): QueryBuilder {
    if (is_null($this->dataModel)) {
      throw new Exception("RootModel instance for repository: '".get_called_class()."' is null");
    }

    $brandNewModelInstance = $this->dataModel->newInstance();
    return $brandNewModelInstance->newQuery();
  }

  /**
    * @param StorageQueryTaskHandler $newRootHandler
    * @throws Exception
    *
    * @return void
    */
  final public function setNewRootHandler(StorageQueryTaskHandler $newRootHandler): void {
    $this->executor->setNewRootHandler($newRootHandler);
  }

  /**
   * Runs `$listener` whenever a batch from this repository rolls back.
   *
   * @INFO: The listener receives a QueryTransactionRolledBack event (connection,
   *        forgotten cache keys, query keys of the batch, the exception). The
   *        exception is still thrown to the caller of executeAllAndReturnResults().
   *        The same event is dispatched through Laravel's event dispatcher.
   *
   * @param Closure(QueryTransactionRolledBack): void $listener
   * @return void
   */
  final public function onTransactionRollback(Closure $listener): void {
    $this->executor->addRollbackListener($listener);
  }

  /**
   *
   * @param QueryBuilder $queryBuilder
   * @param array $columns
   * @param string $operator
   * @param mixed $value
   *
   * @return QueryBuilder
   */
  final protected function whereAll(
      QueryBuilder $queryBuilder,
      array $columns = [],
      string $operator = "like",
      $value = "%.*%"
  ): QueryBuilder {
    return !empty($columns) ? $queryBuilder->whereAll($columns, $operator, $value) : $queryBuilder;
  }

  /**
   *
   * @param QueryBuilder $queryBuilder
   * @param array $columns
   * @param string $operator
   * @param mixed $value
   *
   * @return QueryBuilder
   */
  final protected function whereNone(
      QueryBuilder $queryBuilder,
      array $columns = [],
      string $operator = "like",
      $value = "%.*%"): QueryBuilder {
    return !empty($columns) ? $queryBuilder->whereNone($columns, $operator, $value) : $queryBuilder;
  }

  /**
   *
   * @param QueryBuilder $queryBuilder
   * @param array $columns
   * @param string $operator
   * @param mixed $value
   *
   * @return QueryBuilder
   */
  final protected function whereAny(
      QueryBuilder $queryBuilder,
      array $columns = [],
      string $operator = "like",
      $value = "%.*%"
  ): QueryBuilder {  
    return !empty($columns) ? $queryBuilder->whereAny($columns, $operator, $value) : $queryBuilder;
  }

  /**
   *
   * @param QueryBuilder $queryBuilder
   * @param Closure|null $whereClausesCallback
   *
   * @return QueryBuilder
   */
  final protected function addWhereClauses(
      QueryBuilder $queryBuilder,
      ?Closure $whereClausesCallback = null
  ): QueryBuilder {
    /* @NOTE: Eloquent passes an `Illuminate\Database\Eloquent\Builder` to this callback (not `Query\Builder` as the README type-hints). */
    return is_callable($whereClausesCallback) ? $queryBuilder->where($whereClausesCallback) : $queryBuilder;
  }

  /**
   *
   * @param QueryBuilder $queryBuilder
   * @param Closure|null $whereClausesCallback
   *
   * @return QueryBuilder
   */
  final protected function addOrWhereClauses(
      QueryBuilder $queryBuilder,
      ?Closure $whereClausesCallback = null
  ): QueryBuilder {
    return is_callable($whereClausesCallback) ? $queryBuilder->orWhere($whereClausesCallback) : $queryBuilder;
  }

  /**
   *
   * @param QueryBuilder $queryBuilder
   * @param mixed[] $whereClauseDetails
   *
   * @return QueryBuilder
   */
  final protected function addWhereClause(
      QueryBuilder $queryBuilder,
      array $whereClauseDetails = []
  ): QueryBuilder {
    /*
     * @SMELL: tested `is_callable($whereClausesCallback)` — a variable that doesn't
     *         exist in this method — so the where clause was never applied.
     */
    return !empty($whereClauseDetails)
      ? $queryBuilder->where(...array_values($whereClauseDetails))
      : $queryBuilder;
  }

  /**
   * Eager-loads relations on the builder.
   *
   * @param QueryBuilder $queryBuilder
   * @param string|array $relations  e.g. 'posts' or ['posts' => fn ($q) => $q->latest()]
   *
   * @return QueryBuilder
   */
  final protected function withRelation (QueryBuilder $queryBuilder, string|array $relations = []): QueryBuilder {
    return empty($relations) ? $queryBuilder : $queryBuilder->with($relations);
  }

  /**
   *
   * @param QueryBuilder $queryBuilder
   * @throws Exception
   *
   * @return EloquentQueryBuilderTask
   */
  final protected function executeDeleteOnQuery (
      QueryBuilder $queryBuilder
  ): EloquentQueryBuilderTask {
    return $this->executor->recordExecutorBuilderTask(
        $queryBuilder,
        'delete'
    );
  }

  /**
   *
   * @param QueryBuilder $queryBuilder
   * @throws Exception
   *
   * @return EloquentQueryBuilderTask
   */
  final protected function executeGetOnQuery (
      QueryBuilder|Closure $queryBuilder
  ): EloquentQueryBuilderTask {
    /*
     *
     * @HINT:  A callback may return a builder; the trigger ('get' here) runs on it.
     */
    return $this->executor->recordExecutorBuilderTask(
        $queryBuilder,
        'get'
    );
  }

  /**
   *
   * @param QueryBuilder $queryBuilder
   * @throws Exception
   *
   * @return EloquentQueryBuilderTask
   */
  final protected function executeExistsOnQuery (
      QueryBuilder|Closure $queryBuilder
  ): EloquentQueryBuilderTask {
    return $this->executor->recordExecutorBuilderTask(
        $queryBuilder,
        'exists'
    );
  }

  /**
    * @param QueryBuilder $queryBuilder
    * @throws Exception
    *
    * @return EloquentQueryBuilderTask
    */
  final protected function executeDoesntExistOnQuery (
      QueryBuilder|Closure $queryBuilder
  ): EloquentQueryBuilderTask {
    return $this->executor->recordExecutorBuilderTask(
        $queryBuilder,
        'doesntExist'
    );
  }

  /**
    * @param QueryBuilder $queryBuilder
    * @throws Exception
    *
    * @return EloquentQueryBuilderTask
    */
  final protected function  executeCountOnQuery (
      QueryBuilder|Closure $queryBuilder
  ): EloquentQueryBuilderTask {
    return $this->executor->recordExecutorBuilderTask(
        $queryBuilder,
        'count'
    );
  }

  /**
    * @param QueryBuilder $queryBuilder
    * @throws Exception
    *
    * @return EloquentQueryBuilderTask
    */
  final protected function executeFirstOnQuery (
      QueryBuilder|Closure $queryBuilder
  ): EloquentQueryBuilderTask {
    return $this->executor->recordExecutorBuilderTask(
      $queryBuilder,
      'first'
    );
  }

  /**
   * @param QueryBuilder $queryBuilder
   * @param mixed[] $arguments
   * @throws Exception
   *
   * @return EloquentQueryBuilderTask
   */
  final protected function executeUpdateOnQuery (
      QueryBuilder $queryBuilder,
      $arguments = []
  ): EloquentQueryBuilderTask {
    return $this->executor->recordExecutorBuilderTask(
      $queryBuilder,
      'update',
      $arguments
    );
  }

  /**
   * @param QueryBuilder $queryBuilder
   * @param mixed[] $arguments
   * @throws Exception
   *
   * @return EloquentQueryBuilderTask
   */
  final protected function executeInsertOnQuery (
      QueryBuilder $queryBuilder,
      $arguments = []
  ): EloquentQueryBuilderTask {
    return $this->executor->recordExecutorBuilderTask(
      $queryBuilder,
      'insert',
      $arguments
    );
  }

  /**
    * @param string[] $columnsToFetch
    * @param Closure|null $whereClausesCallback
    * @throws Exception
    *
    * @return EloquentQueryBuilderTask
    */
  final public function fetchAllWhereCallback(
      array $columnsToFetch = ["*"],
      ?Closure $whereClausesCallback = null
  ): EloquentQueryBuilderTask {
    $queryBuilder = $this->getQueryBuilder();

    $columnsToFetch = empty($columnsToFetch) ? ["*"] : $columnsToFetch;
    $modifiedQueryBuilder = $this->addWhereClauses($queryBuilder, $whereClausesCallback);

    return $this->executeGetOnQuery(
      $modifiedQueryBuilder->select($columnsToFetch)
    );
  }

  /**
    * @param array $rowsToUpdate
    * @param Closure|null $whereClausesCallback
    * @throws Exception
    *
    * @return EloquentQueryBuilderTask
    */
  final public function modify(
      array $rowsToUpdate = [],
      ?Closure $whereClausesCallback = null
  ): EloquentQueryBuilderTask {
    $queryBuilder = $this->getQueryBuilder();

    if (empty($rowsToUpdate)) {
      throw new Exception("Cannot proceed with sql query; No rows to update found");
    }

    $modifiedQueryBuilder = $this->addWhereClauses($queryBuilder, $whereClausesCallback);

    return $this->executeUpdateOnQuery(
      $modifiedQueryBuilder,
      [$rowsToUpdate]
    );
  }

  /**
   *
   * @throws Exception
   *
   * @return EloquentQueryBuilderTask
   */
  final public function fetchFirst(): EloquentQueryBuilderTask {
    $queryBuilder = $this->getQueryBuilder();

    return $this->executeFirstOnQuery(
      $queryBuilder
    );
  }

  /**
   *
   * @throws Exception
   *
   * @return mixed
   */
  final protected function executeAllAndReturnResults (): array {
    return $this->executor->extractExecutorResults();
  }

  /**
    * @param Closure|null $whereClausesCallback
    * @throws Exception
    *
    * @return EloquentQueryBuilderTask
    */
  final protected function addWhereCallback(?Closure $whereClausesCallback = null): EloquentQueryBuilderTask {
    $queryBuilder = $this->getQueryBuilder();

    $modifiedQueryBuilder = $this->addWhereClauses($queryBuilder, $whereClausesCallback);

    return $this->executeFirstOnQuery(
      $modifiedQueryBuilder
    );
  }
}
