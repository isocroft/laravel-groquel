<?php

namespace Groquel\Laravel\QueryHandlerSupport;

use Illuminate\Database\Connection;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\Cache as QueryCache;

/**
 * Remembers which cache entries were written while a database transaction was
 * open, so they can be forgotten if that transaction rolls back.
 *
 * @INFO: A read that runs inside a transaction after a write sees uncommitted
 *        rows. CacheQueryTaskHandler caches that read like any other, and
 *        records it here with the transaction level it ran at. When that
 *        level rolls back, the entry is forgotten; when the outermost
 *        transaction commits, the record is dropped.
 *
 * Rollbacks are detected in two ways:
 *
 * 1. Laravel's `TransactionRolledBack` / `TransactionCommitted` connection
 *    events, when the connection has an event dispatcher (always true in a
 *    full Laravel app). This covers any `DB::transaction()`.
 * 2. FluentSQLQueryBuilderExecutor calls rolledBack() itself when its batch
 *    transaction fails, so repository batches are covered even without
 *    events.
 *
 * Both paths are safe to run for the same rollback: entries are only
 * invalidated once.
 */
final class TransactionCacheJournal
{
    /**
     * @var array<string, list<array{level: int, key: string}>>  connection => entries
     */
    private static array $entries = [];

    /**
     * Keys invalidated by rollbacks since takeInvalidatedKeys() was last called.
     *
     * @var array<string, list<string>>
     */
    private static array $invalidated = [];

    /**
     * spl_object_id() of event dispatchers we already listen on.
     *
     * @var array<int, true>
     */
    private static array $listeningOn = [];

    /**
     * Records a cache entry written inside an open transaction.
     *
     * @param Connection $connection
     * @param string $cacheKey
     * @return void
     */
    public static function recordCachedRead(Connection $connection, string $cacheKey): void
    {
        $level = $connection->transactionLevel();

        if ($level < 1) {
            return;
        }

        self::listenTo($connection);

        self::$entries[$connection->getName()][] = ['level' => $level, 'key' => $cacheKey];
    }

    /**
     * Forgets every entry recorded above `$newLevel` on that connection.
     *
     * @param string $connectionName
     * @param int $newLevel  the transaction level after the rollback
     * @return list<string>  the cache keys forgotten by this call
     */
    public static function rolledBack(string $connectionName, int $newLevel): array
    {
        $kept = [];
        $forgotten = [];

        foreach (self::$entries[$connectionName] ?? [] as $entry) {
            if ($entry['level'] > $newLevel) {
                QueryCache::forget($entry['key']);
                $forgotten[] = $entry['key'];
            } else {
                $kept[] = $entry;
            }
        }

        self::$entries[$connectionName] = $kept;

        if ($forgotten !== []) {
            self::$invalidated[$connectionName] = array_merge(
                self::$invalidated[$connectionName] ?? [],
                $forgotten
            );
        }

        return $forgotten;
    }

    /**
     * Hands entries of a committed (nested) transaction to its parent, or
     * drops them once the outermost transaction has committed.
     *
     * @param string $connectionName
     * @param int $newLevel  the transaction level after the commit
     * @return void
     */
    public static function committed(string $connectionName, int $newLevel): void
    {
        if ($newLevel < 1) {
            unset(self::$entries[$connectionName]);
            return;
        }

        foreach (self::$entries[$connectionName] ?? [] as $index => $entry) {
            if ($entry['level'] > $newLevel) {
                self::$entries[$connectionName][$index]['level'] = $newLevel;
            }
        }
    }

    /**
     * Returns, and clears, the keys invalidated by rollbacks on a connection.
     *
     * @param string $connectionName
     * @return list<string>
     */
    public static function takeInvalidatedKeys(string $connectionName): array
    {
        $keys = self::$invalidated[$connectionName] ?? [];
        unset(self::$invalidated[$connectionName]);

        return array_values(array_unique($keys));
    }

    /**
     * Cache keys currently waiting on a transaction outcome.
     *
     * @param string $connectionName
     * @return list<string>
     */
    public static function pendingKeys(string $connectionName): array
    {
        return array_column(self::$entries[$connectionName] ?? [], 'key');
    }

    /**
     * Clears all state (tests, long-running workers between jobs).
     *
     * @return void
     */
    public static function reset(): void
    {
        self::$entries = [];
        self::$invalidated = [];
        self::$listeningOn = [];
    }

    /**
     * @param Connection $connection
     * @return void
     */
    private static function listenTo(Connection $connection): void
    {
        $events = $connection->getEventDispatcher();

        if ($events === null || isset(self::$listeningOn[spl_object_id($events)])) {
            return;
        }

        self::$listeningOn[spl_object_id($events)] = true;

        $events->listen(TransactionRolledBack::class, function (TransactionRolledBack $event): void {
            self::rolledBack($event->connectionName, $event->connection->transactionLevel());
        });

        $events->listen(TransactionCommitted::class, function (TransactionCommitted $event): void {
            self::committed($event->connectionName, $event->connection->transactionLevel());
        });
    }
}
