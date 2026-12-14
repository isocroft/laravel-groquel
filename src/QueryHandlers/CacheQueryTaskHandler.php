<?php
namespace Groquel\Laravel\QueryHandlers;

use \Throwable;
use \RuntimeException;

use Groquel\Laravel\QueryHandlers\Contracts\StorageQueryTask;
use Groquel\Laravel\QueryHandlerSupport\TransactionCacheJournal;
use Groquel\Laravel\QueryHandlers\StorageQueryTaskHandler;
use Groquel\Laravel\QueryHandlerTasks\EloquentQueryBuilderTask;

use Illuminate\Support\Facades\Cache as QueryCache;
use Illuminate\Support\Facades\Config as QueryConfig;
use Illuminate\Support\Facades\DB;

/**
 *
 * @HINT:  Invalidation uses a per-table "version" counter that is part of every
 *         cache key. A write bumps the counter, which orphans all cached reads of
 *         that table at once on ANY cache store (old entries die by TTL).
 */
final class CacheQueryTaskHandler extends StorageQueryTaskHandler {

  /**
   * Prefix for the per-table version counters.
   */
  private const TABLE_VERSION_PREFIX = "groquel:table-version:";

  /**
   * @param string $skipHandlerErrorMessage
   */
  public function __construct (string $skipHandlerErrorMessage = "") {
      parent::__construct($skipHandlerErrorMessage);
      /*
          @HINT:

          We don't want a failed cache write (upon finalizing processing) to
          stop a data source read (down the chain) from returning because of
          the failed write error.
      */
      $this->keepResultOnFinalizeError = true;
  }

  /**
    * @param string $cacheKey
    * @return bool
    */
  private function canQuery(string $cacheKey): bool {
    /* @NOTE: `has()` is false for a cached `null`, so null results (e.g. `first()` with no row) are never served from cache. */
    return QueryCache::has($cacheKey);
  }

  /**
   * Builds the versioned cache key for a read task.
   *
   * @INFO: The key carries the version of EVERY table the result depends on
   *        (own table, joined tables, tables declared with
   *        `setQueryKey($key, tables: [...])`), so a write to any of them
   *        orphans the entry:
   *
   *        query:<sha256>|posts@v3                 (one table)
   *        query:<sha256>|@default:orders=v2,default:users=v7   (several, or a callback)
   * 
   * @param EloquentQueryBuilderTask $queryTask
   * @return string
   */
  private function versionedCacheKey(EloquentQueryBuilderTask $queryTask): string {
    $dependencies = $this->resolveConnections($queryTask->getDependentTables());

    if ($dependencies === []) {
      return $queryTask->getQueryCacheKey() . "@v0";
    }

    if (count($dependencies) === 1 && $dependencies[0]["table"] === $queryTask->getQueryBuilderTableName()) {
      return $queryTask->getQueryCacheKey()
        . "@v" . $this->currentTableVersion($dependencies[0]);
    }

    $versions = array_map(
      fn (array $dependency): string => $dependency["connection"] . ":" . $dependency["table"]
        . "=v" . $this->currentTableVersion($dependency),
      $dependencies
    );
    
    return $queryTask->getQueryCacheKey() . "@" . implode(",", $versions);
  }

  /**
   * Fills in the default connection name for dependencies that have none.
   *
   * @param list<array{ connection: string, table: string}> $dependencies
   * @return list<array{ connection: string, table: string}>
   */
  private function resolveConnections(array $dependencies): array {
    return array_map(function (array $dependency): array {
      if ($dependency["connection"] === "") {
        $dependency["connection"] = DB::getDefaultConnection();
      }
      
      return $dependency;
    }, $dependencies);
  }

  /**
   * @param array{ connection: string, table: string } $dependency
   * @return string
   */
  private function tableVersionKey(array $dependency): string {
    return self::TABLE_VERSION_PREFIX . $dependency["connection"] . ":" . $dependency["table"];
  }

  /**
   * @param array{ connection: string, table: string } $dependency
   * @return int
   */
  private function currentTableVersion(array $dependency): int {
    return (int) QueryCache::get($this->tableVersionKey($dependency), 0);
  }

  /**
   * Invalidates every cached read of the tables a write touches: its own
   * table plus any declared with `setQueryKey($key, tables: [...])`.
   * 
   * @NOTE: Joined tables are not bumped; a write only changes its own table.
   *
   * @param EloquentQueryBuilderTask $queryTask
   * @return void
   */
  private function bumpTableVersion(EloquentQueryBuilderTask $queryTask): void {
    foreach ($this->resolveConnections($queryTask->getDependentTables(false)) as $dependency) {
      $versionKey = $this->tableVersionKey($dependency);

      /* @HINT: `add()` is atomic on Redis/Memcached, so concurrent writers can't reset each other's bump. */
      QueryCache::add($versionKey, 0);
      QueryCache::increment($versionKey);
    }
  }

  /**
   * Connections whose open transaction a cached read may belong to.
   *
   * @param EloquentQueryBuilderTask $queryTask
   * @return list<string>
   */
  private function connectionsOf(EloquentQueryBuilderTask $queryTask): array {
    $names = array_column($this->resolveConnections($queryTask->getDependentTables()), "connection");
    
    if ($names === []) {
      $names[] = DB::getDefaultConnection();
    }
    
    return array_values(array_unique($names));
  }

  /**
   * @param StorageQueryTask $queryTask
   * @throws Throwable
   *
   * @return StorageQueryTask
   */
  /** @phpstan-ignore return.missing */
  protected function migrateQueryTask(StorageQueryTask $queryTask): StorageQueryTask {
    if ($queryTask instanceof EloquentQueryBuilderTask) {
      return $queryTask;
    }

    $this->skipHandlerProcessing();
  }

  /**
    * @param StorageQueryTask $queryTask
    * @throws Throwable
    *
    * @return mixed
    */
  protected function beginProcessing(StorageQueryTask $queryTask): mixed {
    /** @var EloquentQueryBuilderTask $queryTask */

    if (!$queryTask->isCacheable()) {
      $this->skipHandlerProcessing();
    }

    $cacheKey = $this->versionedCacheKey($queryTask);

    if ($this->canQuery($cacheKey)) {
      return QueryCache::get($cacheKey);
    }

    $this->skipHandlerProcessing();
  }

  /**
    * @param StorageQueryTask $queryTask
    * @param mixed $result
    * @throws Throwable
    *
    * @return void
    */
  protected function finalizeProcessing(StorageQueryTask $queryTask, mixed $result): void {
    /** @var EloquentQueryBuilderTask $queryTask */

    /* @HINT: If it is not a read, then it is a write */
    /* @NOTE: Write or mutation (e.g. `insert`, `delete` or `update` query) */
    if ($queryTask->isWrite()) {
        /* @INFO: mutations always trigger an invalidation of queries based on table name. */
        $this->bumpTableVersion($queryTask);

        /*
         * @HINT: Inside a transaction, another request can still read the OLD
         *        committed rows and re-cache them under the new version before
         *        we commit. Bump once more after commit to evict those.
         * @NOTE: `afterCommit()` needs Laravel's transaction manager (always
         *         present in a full Laravel app; optional with a bare Capsule).
         */
        $connection = DB::connection($queryTask->getQueryBuilderConnectionName() ?: null);

        if ($connection->transactionLevel() > 0) {
          try {
            $connection->afterCommit(fn () => $this->bumpTableVersion($queryTask));
          } catch (RuntimeException $noTransactionManager) {
            // @NOTE: no transaction manager the immediate bump above is all we can do.
          }
        }
        return;
    }

    if (!$queryTask->isCacheable()) {
      return;
    }

    $ttl = QueryConfig::get("groquel.handler.cache.ttl", 2300);
    $cacheKey = $this->versionedCacheKey($queryTask);

    if (!$this->canQuery($cacheKey)) {
      QueryCache::put($cacheKey, $result, $ttl);

      /*
       * @HINT: Inside a transaction this read may include uncommitted writes.
       *        TransactionCacheJournal forgets the entry if that transaction
       *        rolls back (and drops the record once it commits).
       */
      foreach ($this->connectionsOf($queryTask) as $connectionName) {
        TransactionCacheJournal::recordCachedRead(DB::connection($connectionName), $cacheKey);
      }
    }
  }

  /**
    * @param StorageQueryTask $queryTask
    * @param Throwable $error
    *
    * @return void
    */
  protected function finalizeProcessingWithError(
      StorageQueryTask $queryTask,
      Throwable $error
  ): void {
    /**
     * 
     * @HINT:  The cache is an optimisation: record the problem, let the base class
     *         propagate the original error unchanged.
     */
    /* @INFO: Only a failed cache write/invalidation (kept result, see constructor) is ours to report. */
    if (str_starts_with($error->getMessage(), "finalizeProcessing() failed") && $error->getPrevious() !== null) {
      error_log(
        "Groquel cache handler: query task='" . $queryTask->getQueryKey()
        . "' → " . $error->getMessage() . " (" . $error->getPrevious()->getMessage() . ")"
      );
    }
  }

  /**
    * @param StorageQueryTask $queryTask
    * @throws Throwable
    *
    * @return mixed
    */
  protected function alternateProcessing(StorageQueryTask $queryTask): mixed {
    $queryKey = $queryTask->getQueryKey();
    throw new RuntimeException("Cache query task='".$queryKey."' failed; reason: cache miss and no next handler to fall back to");
  }
}
