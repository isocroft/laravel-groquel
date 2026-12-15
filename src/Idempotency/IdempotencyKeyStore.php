<?php

namespace Groquel\Laravel\Idempotency;

use Illuminate\Support\Facades\Config as QueryConfig;
use PDO;

/**
 * Reads and writes the `groquel_idempotency_keys` table.
 *
 * @INFO: Shared by `DatabaseQueryTaskHandler` (query-level idempotency, inside
 *        the caller's transaction) and the `EnforceIdempotency` middleware
 *        (HTTP-level idempotency, auto-committed statements).
 *
 * Lifecycle of a record:
 *
 *   reserve()  → in progress (completed_at IS NULL, a wait deadline is set)
 *   complete() / completeHttp()  → completed (completed_at set)
 *   reclaim()  → an in-progress record whose deadline has passed is taken over
 *   release()  → an in-progress record is deleted (nothing worth replaying)
 *   purgeAbandoned() / purgeCompletedBefore()  → housekeeping
 *
 * @NOTE: `reconcilation_wait_until` keeps the column spelling of existing tables.
 *        It holds a 13-digit Unix timestamp in milliseconds.
 */
final readonly class IdempotencyKeyStore
{
    public const MAX_KEY_LENGTH = 255;

    private string $driver;

    private string $table;

    /**
     * @param string $tableName plain or schema-qualified, e.g. "public.groquel_idempotency_keys"
     */
    public function __construct(private \PDO $pdo, string $tableName)
    {
        if ('' === trim($tableName)) {
            throw new \InvalidArgumentException('The idempotency table has not been configured.');
        }
        $this->driver = (string) $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
        $this->table = $this->quoteTableName($tableName);
    }

    /**
     * Current time as a Unix timestamp in milliseconds.
     */
    public static function nowInMilliseconds(): int
    {
        return (int) floor(microtime(true) * 1000);
    }

    /**
     * The configured reconciliation wait, in milliseconds.
     */
    public static function reconciliationWaitMilliseconds(): int
    {
        $wait = (int) QueryConfig::get('groquel.tasks.reconciliationWaitMilliseconds', 50_000);

        if ($wait < 0) {
            throw new \InvalidArgumentException('The reconciliation wait duration cannot be negative.');
        }

        return $wait;
    }

    /**
     * Inserts an in-progress record unless one exists.
     *
     * @param null|int $waitMilliseconds defaults to the configured wait
     *
     * @return bool true when this call created the record
     */
    public function reserve(string $key, string $scope, string $requestHash, ?int $waitMilliseconds = null): bool
    {
        $columns = 'idempotency_key, request_hash, reconcilation_wait_until, scope, response, created_at, completed_at';
        $values = ':idempotency_key, :request_hash, :reconcilation_wait_until, :scope, NULL, CURRENT_TIMESTAMP, NULL';

        $sql = match ($this->driver) {
            'pgsql', 'sqlite' => "INSERT INTO {$this->table} ({$columns}) VALUES ({$values})
                ON CONFLICT (idempotency_key, scope) DO NOTHING",
            'mysql' => "INSERT INTO {$this->table} ({$columns}) VALUES ({$values})
                ON DUPLICATE KEY UPDATE idempotency_key = idempotency_key",
            default => throw new \RuntimeException(
                "Unsupported database driver for idempotency: {$this->driver}"
            ),
        };

        $statement = $this->pdo->prepare($sql);
        $statement->execute([
            ':idempotency_key' => $key,
            ':request_hash' => $requestHash,
            ':reconcilation_wait_until' => $this->waitUntil($waitMilliseconds ?? self::reconciliationWaitMilliseconds()),
            ':scope' => $scope,
        ]);

        /*
         * @NOTE: PostgreSQL/SQLite report 0 rows when ON CONFLICT DO NOTHING
         *        skipped the insert; MySQL's no-op duplicate-key update does too.
         */
        return 1 === $statement->rowCount();
    }

    /**
     * Fetches a record, optionally locking it (`FOR UPDATE`, not on SQLite).
     *
     * @return null|array<string, mixed>
     */
    public function find(string $key, string $scope, bool $lock = false): ?array
    {
        $sql = "SELECT * FROM {$this->table} WHERE idempotency_key = :idempotency_key AND scope = :scope";

        if ($lock && 'sqlite' !== $this->driver) {
            $sql .= ' FOR UPDATE';
        }

        $statement = $this->pdo->prepare($sql);
        $statement->execute([':idempotency_key' => $key, ':scope' => $scope]);

        $record = $statement->fetch(\PDO::FETCH_ASSOC);

        return false === $record ? null : $record;
    }

    /**
     * Whether an in-progress record's reconciliation deadline has passed.
     *
     * @param array<string, mixed> $record
     */
    public static function isAbandoned(array $record): bool
    {
        return null === $record['completed_at']
            && (int) $record['reconcilation_wait_until'] < self::nowInMilliseconds();
    }

    /**
     * Milliseconds until an in-progress record may be reclaimed (0 when it already may).
     *
     * @param array<string, mixed> $record
     */
    public static function millisecondsUntilReclaimable(array $record): int
    {
        return max(0, (int) $record['reconcilation_wait_until'] - self::nowInMilliseconds());
    }

    /**
     * Takes over an abandoned in-progress record.
     *
     * @HINT: Compare-and-swap on the old deadline: when two retries race for the
     *        same abandoned record, exactly one UPDATE matches and wins.
     *
     * @param array<string, mixed> $record      as returned by find()
     * @param string               $requestHash must equal the record's hash (same payload)
     *
     * @return bool true when this call now owns the record
     */
    public function reclaim(array $record, string $requestHash, ?int $waitMilliseconds = null): bool
    {
        if (!self::isAbandoned($record) || !hash_equals((string) $record['request_hash'], $requestHash)) {
            return false;
        }

        $statement = $this->pdo->prepare(
            "UPDATE {$this->table}
                SET reconcilation_wait_until = :new_wait_until, created_at = CURRENT_TIMESTAMP
              WHERE idempotency_key = :idempotency_key
                AND scope = :scope
                AND completed_at IS NULL
                AND request_hash = :request_hash
                AND reconcilation_wait_until = :old_wait_until"
        );

        $statement->execute([
            ':new_wait_until' => $this->waitUntil($waitMilliseconds ?? self::reconciliationWaitMilliseconds()),
            ':idempotency_key' => $record['idempotency_key'],
            ':scope' => $record['scope'],
            ':request_hash' => $requestHash,
            ':old_wait_until' => $record['reconcilation_wait_until'],
        ]);

        return 1 === $statement->rowCount();
    }

    /**
     * Stores a query result (typed, see ResultCodec) and completes the record.
     */
    public function complete(string $key, string $scope, string $requestHash, mixed $result): void
    {
        $this->completeWith($key, $scope, $requestHash, [
            'response' => ResultCodec::encode($result),
        ]);
    }

    /**
     * Stores an HTTP response's metadata and body, and completes the record.
     *
     * @param array<string, list<null|string>> $headers
     */
    public function completeHttp(
        string $key,
        string $scope,
        string $requestHash,
        int $statusCode,
        array $headers,
        string $responseClass,
        string $body
    ): void {
        $this->completeWith($key, $scope, $requestHash, [
            'response_status_code' => $statusCode,
            'response_headers' => json_encode($headers, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'response_class' => $responseClass,
            'response_body' => $body,
        ]);
    }

    /**
     * Deletes an in-progress record so the key can be used again.
     */
    public function release(string $key, string $scope, string $requestHash): void
    {
        $statement = $this->pdo->prepare(
            "DELETE FROM {$this->table}
              WHERE idempotency_key = :idempotency_key
                AND scope = :scope
                AND request_hash = :request_hash
                AND completed_at IS NULL"
        );

        $statement->execute([':idempotency_key' => $key, ':scope' => $scope, ':request_hash' => $requestHash]);
    }

    /**
     * Resolution for records nobody came back for: deletes in-progress records
     * whose reconciliation deadline passed more than `$graceMilliseconds` ago.
     *
     * @return int number of deleted records
     */
    public function purgeAbandoned(int $graceMilliseconds = 0): int
    {
        $statement = $this->pdo->prepare(
            "DELETE FROM {$this->table}
              WHERE completed_at IS NULL
                AND reconcilation_wait_until < :cutoff"
        );

        $statement->execute([':cutoff' => sprintf('%013d', self::nowInMilliseconds() - max(0, $graceMilliseconds))]);

        return $statement->rowCount();
    }

    /**
     * Deletes completed records older than the given moment.
     *
     * @return int number of deleted records
     */
    public function purgeCompletedBefore(\DateTimeInterface $before): int
    {
        $statement = $this->pdo->prepare(
            "DELETE FROM {$this->table}
              WHERE completed_at IS NOT NULL
                AND completed_at < :before"
        );

        $statement->execute([':before' => $before->format('Y-m-d H:i:s')]);

        return $statement->rowCount();
    }

    /**
     * Whether the PDO connection currently has an open transaction.
     */
    public function inTransaction(): bool
    {
        return $this->pdo->inTransaction();
    }

    private function waitUntil(int $waitMilliseconds): string
    {
        return sprintf('%013d', self::nowInMilliseconds() + $waitMilliseconds);
    }

    /**
     * @param array<string, mixed> $columns
     */
    private function completeWith(string $key, string $scope, string $requestHash, array $columns): void
    {
        $assignments = [];
        $bindings = [
            ':idempotency_key' => $key,
            ':scope' => $scope,
            ':request_hash' => $requestHash,
        ];

        foreach ($columns as $column => $value) {
            $assignments[] = "{$column} = :{$column}";
            $bindings[":{$column}"] = $value;
        }

        $statement = $this->pdo->prepare(
            "UPDATE {$this->table}
                SET ".implode(', ', $assignments).', completed_at = CURRENT_TIMESTAMP
              WHERE idempotency_key = :idempotency_key
                AND scope = :scope
                AND request_hash = :request_hash
                AND completed_at IS NULL'
        );

        $statement->execute($bindings);

        if (1 !== $statement->rowCount()) {
            throw new \RuntimeException('Unable to persist the completed idempotency record.');
        }
    }

    /**
     * Quotes a configured table identifier (table names cannot be bound).
     */
    private function quoteTableName(string $tableName): string
    {
        $segments = explode('.', $tableName);

        foreach ($segments as $segment) {
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $segment)) {
                throw new \InvalidArgumentException('The configured idempotency table name is invalid.');
            }
        }

        $quote = 'mysql' === $this->driver ? '`' : '"';

        return implode('.', array_map(fn (string $segment): string => $quote.$segment.$quote, $segments));
    }
}
