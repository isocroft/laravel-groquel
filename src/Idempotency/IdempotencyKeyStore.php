<?php

namespace Groquel\Laravel\Idempotency;

use DateTimeInterface;
use InvalidArgumentException;
use PDO;
use RuntimeException;

use Illuminate\Support\Facades\Config as QueryConfig;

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
final class IdempotencyKeyStore
{
    public const MAX_KEY_LENGTH = 255;

    private PDO $pdo;

    private string $driver;

    private string $table;

    /**
     * @param PDO $pdo
     * @param string $tableName  plain or schema-qualified, e.g. "public.groquel_idempotency_keys"
     */
    public function __construct(PDO $pdo, string $tableName)
    {
        if (trim($tableName) === '') {
            throw new InvalidArgumentException('The idempotency table has not been configured.');
        }

        $this->pdo = $pdo;
        $this->driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $this->table = $this->quoteTableName($tableName);
    }

    /**
     * Current time as a Unix timestamp in milliseconds.
     *
     * @return int
     */
    public static function nowInMilliseconds(): int
    {
        return (int) floor(microtime(true) * 1000);
    }

    /**
     * The configured reconciliation wait, in milliseconds.
     *
     * @return int
     */
    public static function reconciliationWaitMilliseconds(): int
    {
        $wait = (int) QueryConfig::get('groquel.tasks.reconciliationWaitMilliseconds', 50_000);

        if ($wait < 0) {
            throw new InvalidArgumentException('The reconciliation wait duration cannot be negative.');
        }

        return $wait;
    }

    /**
     * @param int $waitMilliseconds
     * @return string
     */
    private function waitUntil(int $waitMilliseconds): string
    {
        return sprintf('%013d', self::nowInMilliseconds() + $waitMilliseconds);
    }

    /**
     * Inserts an in-progress record unless one exists.
     *
     * @param string $key
     * @param string $scope
     * @param string $requestHash
     * @param int|null $waitMilliseconds  defaults to the configured wait
     * @return bool  true when this call created the record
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
            default => throw new RuntimeException(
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
        return $statement->rowCount() === 1;
    }

    /**
     * Fetches a record, optionally locking it (`FOR UPDATE`, not on SQLite).
     *
     * @param string $key
     * @param string $scope
     * @param bool $lock
     * @return array<string, mixed>|null
     */
    public function find(string $key, string $scope, bool $lock = false): ?array
    {
        $sql = "SELECT * FROM {$this->table} WHERE idempotency_key = :idempotency_key AND scope = :scope";

        if ($lock && $this->driver !== 'sqlite') {
            $sql .= ' FOR UPDATE';
        }

        $statement = $this->pdo->prepare($sql);
        $statement->execute([':idempotency_key' => $key, ':scope' => $scope]);

        $record = $statement->fetch(PDO::FETCH_ASSOC);

        return $record === false ? null : $record;
    }

    /**
     * Whether an in-progress record's reconciliation deadline has passed.
     *
     * @param array<string, mixed> $record
     * @return bool
     */
    public static function isAbandoned(array $record): bool
    {
        return $record['completed_at'] === null
            && (int) $record['reconcilation_wait_until'] < self::nowInMilliseconds();
    }

    /**
     * Milliseconds until an in-progress record may be reclaimed (0 when it already may).
     *
     * @param array<string, mixed> $record
     * @return int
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
     * @param array<string, mixed> $record  as returned by find()
     * @param string $requestHash  must equal the record's hash (same payload)
     * @param int|null $waitMilliseconds
     * @return bool  true when this call now owns the record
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

        return $statement->rowCount() === 1;
    }

    /**
     * Stores a query result (typed, see ResultCodec) and completes the record.
     *
     * @param string $key
     * @param string $scope
     * @param string $requestHash
     * @param mixed $result
     * @return void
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
     * @param string $key
     * @param string $scope
     * @param string $requestHash
     * @param int $statusCode
     * @param array<string, list<string|null>> $headers
     * @param string $responseClass
     * @param string $body
     * @return void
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
     * @param string $key
     * @param string $scope
     * @param string $requestHash
     * @param array<string, mixed> $columns
     * @return void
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
                SET " . implode(', ', $assignments) . ", completed_at = CURRENT_TIMESTAMP
              WHERE idempotency_key = :idempotency_key
                AND scope = :scope
                AND request_hash = :request_hash
                AND completed_at IS NULL"
        );

        $statement->execute($bindings);

        if ($statement->rowCount() !== 1) {
            throw new RuntimeException('Unable to persist the completed idempotency record.');
        }
    }

    /**
     * Deletes an in-progress record so the key can be used again.
     *
     * @param string $key
     * @param string $scope
     * @param string $requestHash
     * @return void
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
     * @param int $graceMilliseconds
     * @return int  number of deleted records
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
     * @param DateTimeInterface $before
     * @return int  number of deleted records
     */
    public function purgeCompletedBefore(DateTimeInterface $before): int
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
     *
     * @return bool
     */
    public function inTransaction(): bool
    {
        return $this->pdo->inTransaction();
    }

    /**
     * Quotes a configured table identifier (table names cannot be bound).
     *
     * @param string $tableName
     * @return string
     */
    private function quoteTableName(string $tableName): string
    {
        $segments = explode('.', $tableName);

        foreach ($segments as $segment) {
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $segment)) {
                throw new InvalidArgumentException('The configured idempotency table name is invalid.');
            }
        }

        $quote = $this->driver === 'mysql' ? '`' : '"';

        return implode('.', array_map(fn (string $segment): string => $quote . $segment . $quote, $segments));
    }
}
