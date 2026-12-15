<?php

namespace Groquel\Laravel\Events;

/**
 * Dispatched when a repository batch (`executeAllAndReturnResults()`) rolls back.
 *
 * @INFO: The original exception is still re-thrown to the caller; this event
 *        (and listeners registered with `onTransactionRollback()`) only report
 *        what happened, including the cache entries that were forgotten because
 *        they were cached from uncommitted data.
 */
final readonly class QueryTransactionRolledBack
{
    /**
     * @param list<string> $invalidatedCacheKeys
     * @param list<string> $queryKeys            query keys of the tasks in the failed batch
     */
    public function __construct(
        public string $connectionName,
        public array $invalidatedCacheKeys,
        public array $queryKeys,
        public \Throwable $reason
    ) {}
}
