<?php

namespace Groquel\Laravel\Events;

use Throwable;

/**
 * Dispatched when a repository batch (`executeAllAndReturnResults()`) rolls back.
 *
 * @INFO: The original exception is still re-thrown to the caller; this event
 *        (and listeners registered with `onTransactionRollback()`) only report
 *        what happened, including the cache entries that were forgotten because
 *        they were cached from uncommitted data.
 */
final class QueryTransactionRolledBack {
    /**
     * @param string $connectionName
     * @param list<string> $invalidatedCacheKeys
     * @param list<string> $queryKeys  query keys of the tasks in the failed batch
     * @param Throwable $reason
     */
    public function __construct(
        public readonly string $connectionName,
        public readonly array $invalidatedCacheKeys,
        public readonly array $queryKeys,
        public readonly Throwable $reason
    ) {
    }
}