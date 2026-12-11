<?php
namespace Groquel\Laravel\QueryHandlers;

use \Exception as Exception;

use Groquel\Laravel\QueryHandlers\Contracts\StorageQueryTask;
use Groquel\Laravel\QueryHandlers\StorageQueryTaskHandler;
use Groquel\Laravel\QueryHandlerTasks\EloquentQueryBuilderTask;

use Illuminate\Support\Facades\Cache as QueryCache;
use Illuminate\Support\Facades\Config as QueryConfig;
use Illuminate\Support\Facades\Redis;

final class CacheQueryTaskHandler extends StorageQueryTaskHandler {
    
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
      $this->$keepResultOnFinalizeError = true;
  }

  /**
    * @param string $queryKey
    * @return boolean
    */
  private function canQuery(string $queryKey): boolean {
    return QueryCache::has($queryKey);
  }

  /**
   * @param StorageQueryTask $queryTask
   * @throws Exception
   *
   * @return StorageQueryTask
   */
  protected function migrateQueryTask(StorageQueryTask $queryTask): StorageQueryTask {
    if ($queryTask instanceof EloquentQueryBuilderTask) {
      return $queryTask;
    }

    $this->skipHandlerProcessing();
  }

  /**
    * @param EloquentQueryBuilderTask $queryTask
    * @throws Exception
    *
    * @return mixed
    */
  protected function beginProcessing(EloquentQueryBuilderTask $queryTask): mixed {
    $canProceedWithProcessing = $queryTask->isRead();
    $isSQLDatabaseQueryTask = false;

    $queryHash = $queryTask->getQueryCacheKey();

    if (isset($queryHash)) {
      $isSQLDatabaseQueryTask = true;
    }

    if (!canProceedWithProcessing or !$isSQLDatabaseQueryTask) {
      $this->skipHandlerProcessing();
    }

    $isCacheHit = $this->canQuery($queryHash);

    if ($isCacheHit) {
      return QueryCache::get($queryHash);
    }

    $this->skipHandlerProcessing();
  }

  /**
    * @param EloquentQueryBuilderTask $queryTask
    * @param mixed $result
    * @throws Exception
    *
    * @return void
    */
  protected function finalizeProcessing(EloquentQueryBuilderTask $queryTask, $result): void {
    $canProceedWithProcessing = $queryTask->isRead();
    $isSQLDatabaseQueryTask = false;

    $queryHash = $queryTask->getQueryCacheKey();
    $endingTableName = $queryTask->getQueryBuilderTableName();
      
    if (isset($queryHash)) {
      $isSQLDatabaseQueryTask = true
    }

    /* @HINT: If it is not a read, then it is a write */
    /* @NOTE: Write or mutation (e.g. `insert`, `delete` or `update` query) */
    if (!$canProceedWithProcessing) {
        /* @INFO: mutations always trigger an invalidation of queries based on table name. */
        $lprefix = QueryConfig::get("cache.prefix", "");
        $pattern = "query:";
        $redis = QueryCache::getStore()->client();
        
        // @INFO: Use the KEYS command in develpoment/for small datasets
        // @TODO: Use the SCAN command in production/for large datasets
        $storedKeys = $redis->keys(
            $lprefix . $pattern . '*' . $endingTableName
        );
        
        foreach ($storedKeys as $key) {
            // @HINT: Extract the original key name
            $originalKey = str_replace($redis->getOption(Redis::OPT_PREFIX), '', $key);
            QueryCache::forget($originalKey);
        }
        return;
    }

    if (!$isSQLDatabaseQueryTask) {
      return;
    }

    $ttl = QueryConfig::get("groquel.handler.cache.ttl", 2300); // @HINT: integer value
    $isCacheMiss = !$this->canQuery($queryHash);

    if (isCacheMiss) {
      QueryCache::put($queryHash, $result, $ttl);
      /*
       QueryCache::remember(
         $queryHash,
         now()->addMinutes(30),
         function () use ($queryTask) {
           return $queryTask->getQueryTaskResult();
         }
       );
       */
    }
  }

  /**
    * @param EloquentQueryBuilderTask $queryTask
    * @param Throwable $error
    * @throws Exception
    *
    * @return void
    */
  protected function finalizeProcessingWithError(EloquentQueryBuilderTask $queryTask, Throwable $error): void {
    $queryKey = $queryTask->getQueryKey();
    throw new Exception("Cache query task='".$queryKey."' failed; reason: ('".$error->getMessage()."')");
  }

  /**
    * @param EloquentQueryBuilderTask $queryTask
    * @throws Exception
    *
    * @return mixed
    */
  protected function alternateProcessing(EloquentQueryBuilderTask $queryTask) {
    $queryKey = $queryTask->getQueryKey();
    throw new Exception("Cache query task='".$queryKey."' failed; reason: unknown");
  }
}

?>
