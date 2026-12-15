<?php

namespace Groquel\Laravel\QueryRepository;

use Exception;
use Groquel\Laravel\Events\QueryTransactionRolledBack;
use Groquel\Laravel\QueryHandlers\StorageQueryTaskHandler;
use Groquel\Laravel\QueryHandlerSupport\StorageQueryTaskHandlersManager;
use Groquel\Laravel\QueryHandlerTasks\EloquentQueryBuilderTask;
use Illuminate\Database\Eloquent\Builder as QueryBuilder;
use Illuminate\Database\Eloquent\Model as RootModel;

abstract class SQLDatabaseTableRepository
{
    /**
     * @var FluentSQLQueryBuilderExecutor
     */
    private $executor;

    /**
     * @var null|RootModel
     */
    private $dataModel;

    /**
     * @param StorageQueryTaskHandler[] $storageQueryHandlers
     *
     * @throws \Exception
     */
    public function __construct(array $storageQueryHandlers = [], ?RootModel $dataModel = null)
    {
        $queryManager = new StorageQueryTaskHandlersManager($storageQueryHandlers);
        $this->dataModel = is_null($dataModel) ? $dataModel : $this->checkRootModelFullClassname($dataModel);
        $this->executor = new FluentSQLQueryBuilderExecutor(
            $queryManager,
            // @HINT: run each batch's transaction on the model's own connection.
            $this->dataModel?->getConnectionName()
        );
    }

    abstract public function getRootModelFullClassName(): string;

    /**
     * @throws \Exception
     */
    public function getTableName(): string
    {
        if (is_null($this->dataModel)) {
            throw new \Exception("RootModel instance for repository: '".static::class."' is null");
        }

        return $this->dataModel->getTable();
    }

    /**
     * @throws \Exception
     */
    final public function setNewRootHandler(StorageQueryTaskHandler $newRootHandler): void
    {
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
     * @param \Closure(QueryTransactionRolledBack): void $listener
     */
    final public function onTransactionRollback(\Closure $listener): void
    {
        $this->executor->addRollbackListener($listener);
    }

    /**
     * @param string[] $columnsToFetch
     *
     * @throws \Exception
     */
    final public function fetchAllWhereCallback(
        array $columnsToFetch = ['*'],
        ?\Closure $whereClausesCallback = null
    ): EloquentQueryBuilderTask {
        $queryBuilder = $this->getQueryBuilder();

        $columnsToFetch = empty($columnsToFetch) ? ['*'] : $columnsToFetch;
        $modifiedQueryBuilder = $this->addWhereClauses($queryBuilder, $whereClausesCallback);

        return $this->executeGetOnQuery(
            $modifiedQueryBuilder->select($columnsToFetch)
        );
    }

    /**
     * @throws \Exception
     */
    final public function modify(
        array $rowsToUpdate = [],
        ?\Closure $whereClausesCallback = null
    ): EloquentQueryBuilderTask {
        $queryBuilder = $this->getQueryBuilder();

        if (empty($rowsToUpdate)) {
            throw new \Exception('Cannot proceed with sql query; No rows to update found');
        }

        $modifiedQueryBuilder = $this->addWhereClauses($queryBuilder, $whereClausesCallback);

        return $this->executeUpdateOnQuery(
            $modifiedQueryBuilder,
            [$rowsToUpdate]
        );
    }

    /**
     * @throws \Exception
     */
    final public function fetchFirst(): EloquentQueryBuilderTask
    {
        $queryBuilder = $this->getQueryBuilder();

        return $this->executeFirstOnQuery(
            $queryBuilder
        );
    }

    final protected function getLastExecutedSQLQueryAsString(): string
    {
        return $this->executor->getLastExecutedSQLQueryAsString();
    }

    /**
     * @throws \Exception
     */
    protected function getQueryBuilder(): QueryBuilder
    {
        if (is_null($this->dataModel)) {
            throw new \Exception("RootModel instance for repository: '".static::class."' is null");
        }

        $brandNewModelInstance = $this->dataModel->newInstance();

        return $brandNewModelInstance->newQuery();
    }

    final protected function whereAll(
        QueryBuilder $queryBuilder,
        array $columns = [],
        string $operator = 'like',
        mixed $value = '%.*%'
    ): QueryBuilder {
        return !empty($columns) ? $queryBuilder->whereAll($columns, $operator, $value) : $queryBuilder;
    }

    final protected function whereNone(
        QueryBuilder $queryBuilder,
        array $columns = [],
        string $operator = 'like',
        mixed $value = '%.*%'
    ): QueryBuilder {
        return !empty($columns) ? $queryBuilder->whereNone($columns, $operator, $value) : $queryBuilder;
    }

    final protected function whereAny(
        QueryBuilder $queryBuilder,
        array $columns = [],
        string $operator = 'like',
        mixed $value = '%.*%'
    ): QueryBuilder {
        return !empty($columns) ? $queryBuilder->whereAny($columns, $operator, $value) : $queryBuilder;
    }

    final protected function addWhereClauses(
        QueryBuilder $queryBuilder,
        ?\Closure $whereClausesCallback = null
    ): QueryBuilder {
        // @NOTE: Eloquent passes an `Illuminate\Database\Eloquent\Builder` to this callback (not `Query\Builder` as the README type-hints).
        return is_callable($whereClausesCallback) ? $queryBuilder->where($whereClausesCallback) : $queryBuilder;
    }

    final protected function addOrWhereClauses(
        QueryBuilder $queryBuilder,
        ?\Closure $whereClausesCallback = null
    ): QueryBuilder {
        return is_callable($whereClausesCallback) ? $queryBuilder->orWhere($whereClausesCallback) : $queryBuilder;
    }

    /**
     * @param mixed[] $whereClauseDetails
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
     * @param array|string $relations e.g. 'posts' or ['posts' => fn ($q) => $q->latest()]
     */
    final protected function withRelation(QueryBuilder $queryBuilder, array|string $relations = []): QueryBuilder
    {
        return empty($relations) ? $queryBuilder : $queryBuilder->with($relations);
    }

    /**
     * @throws \Exception
     */
    final protected function executeDeleteOnQuery(
        QueryBuilder $queryBuilder
    ): EloquentQueryBuilderTask {
        return $this->executor->recordExecutorBuilderTask(
            $queryBuilder,
            'delete'
        );
    }

    /**
     * @param \Closure|QueryBuilder $queryBuilder
     *
     * @throws \Exception
     */
    final protected function executeGetOnQuery(
        \Closure|QueryBuilder $queryBuilder
    ): EloquentQueryBuilderTask {
        // @HINT:  A callback may return a builder; the trigger ('get' here) runs on it.
        return $this->executor->recordExecutorBuilderTask(
            $queryBuilder,
            'get'
        );
    }

    /**
     * @param QueryBuilder $queryBuilder
     *
     * @throws \Exception
     */
    final protected function executeExistsOnQuery(
        \Closure|QueryBuilder $queryBuilder
    ): EloquentQueryBuilderTask {
        return $this->executor->recordExecutorBuilderTask(
            $queryBuilder,
            'exists'
        );
    }

    /**
     * @param QueryBuilder $queryBuilder
     *
     * @throws \Exception
     */
    final protected function executeDoesntExistOnQuery(
        \Closure|QueryBuilder $queryBuilder
    ): EloquentQueryBuilderTask {
        return $this->executor->recordExecutorBuilderTask(
            $queryBuilder,
            'doesntExist'
        );
    }

    /**
     * @param QueryBuilder $queryBuilder
     *
     * @throws \Exception
     */
    final protected function executeCountOnQuery(
        \Closure|QueryBuilder $queryBuilder
    ): EloquentQueryBuilderTask {
        return $this->executor->recordExecutorBuilderTask(
            $queryBuilder,
            'count'
        );
    }

    /**
     * @param QueryBuilder $queryBuilder
     *
     * @throws \Exception
     */
    final protected function executeFirstOnQuery(
        \Closure|QueryBuilder $queryBuilder
    ): EloquentQueryBuilderTask {
        return $this->executor->recordExecutorBuilderTask(
            $queryBuilder,
            'first'
        );
    }

    /**
     * @param mixed[] $arguments
     *
     * @throws \Exception
     */
    final protected function executeUpdateOnQuery(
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
     * @param mixed[] $arguments
     *
     * @throws \Exception
     */
    final protected function executeInsertOnQuery(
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
     * @return mixed
     *
     * @throws \Exception
     */
    final protected function executeAllAndReturnResults(): array
    {
        return $this->executor->extractExecutorResults();
    }

    /**
     * @throws \Exception
     */
    final protected function addWhereCallback(?\Closure $whereClausesCallback = null): EloquentQueryBuilderTask
    {
        $queryBuilder = $this->getQueryBuilder();

        $modifiedQueryBuilder = $this->addWhereClauses($queryBuilder, $whereClausesCallback);

        return $this->executeFirstOnQuery(
            $modifiedQueryBuilder
        );
    }

    /**
     * @param RootModel $rootDataModel
     *
     * @return RootModel
     *
     * @throws \Exception
     */
    private function checkRootModelFullClassname($rootDataModel)
    {
        $classNameString = $this->getRootModelFullClassName();

        if ($rootDataModel::class !== $classNameString) {
            throw new \Exception('RootModel object is not an instance of class: '.$classNameString);
        }

        return $rootDataModel;
    }
}
