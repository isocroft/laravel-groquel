<?php

namespace Groquel\Laravel\QueryHandlers;

use Exception;
use Throwable;
use PDO;
use RuntimeException;
use LogicException;
use InvalidArgumentException;
use JsonException;

use Groquel\Laravel\QueryHandlers\Contracts\StorageQueryTask;
use Groquel\Laravel\QueryHandlerTasks\EloquentQueryBuilderTask;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Config as QueryConfig;

final class DatabaseQueryTaskHandler extends StorageQueryTaskHandler
{
    /**
     * The maximum length of the idempotency key.
     */
    private const MAX_IDEMPOTENCY_KEY_LENGTH = 255;

    /**
     * @var PDO
     */
    private PDO $pdo;

    /**
     * @var string
     */
    private string $driver;

    /**
     * Tracks whether the reservation insert created a new record.
     *
     * @var bool
     */
    private bool $idempotencyRecordInserted = false;

    /**
     * @param string $skipHandlerErrorMessage
     * @param PDO|null $pdoInstance
     */
    public function __construct(
        string $skipHandlerErrorMessage = "",
        ?PDO $pdoInstance = null
    ) {
        parent::__construct($skipHandlerErrorMessage);

        $this->pdo = $pdoInstance ?? null;

        /*
         * @HINT:
         *
         * A finalization failure MUST propagate.
         * The caller's transaction is responsible for rolling back
         * the database write and its idempotency record together.
         */
        $this->keepResultOnFinalizeError = false;
    }

    /**
     * @return void
     */
    public function __destruct()
    {
        parent::__destruct();

        /*
         * Do not close or commit the PDO connection here.
         * Its lifecycle belongs to Laravel/the caller.
         */
        unset($this->pdo);
    }

    /**
     * @param StorageQueryTask $queryTask
     * @return StorageQueryTask
     */
    protected function migrateQueryTask(
        StorageQueryTask $queryTask
    ): StorageQueryTask {
        if ($queryTask instanceof EloquentQueryBuilderTask) {
            return $queryTask;
        }

        $this->skipHandlerProcessing();
    }

    /**
     * Executes a read or write task.
     *
     * Writes with idempotency metadata are processed through
     * processIdempotentWrite().
     *
     * @param EloquentQueryBuilderTask $queryTask
     * @return mixed
     */
    protected function beginProcessing(
        EloquentQueryBuilderTask $queryTask
    ): mixed {
        if ($queryTask->isRead()) {
            return $queryTask->getQueryTaskResult();
        }

        $idempotencyKey = $queryTask->getIdempotencyKey();
        $idempotencyScope = $queryTask->getIdempotencyScope();

        /*
         * A write without an idempotency key follows the normal
         * execution path.
         */
        if ($idempotencyKey === null || $idempotencyScope === null) {
            return $queryTask->getQueryTaskResult();
        }

        return $this->processIdempotentWrite($queryTask);
    }

    /**
     * Ensures that the query builder and handler use the same PDO instance.
     *
     * @param EloquentQueryBuilderTask $queryTask
     * @return void
     */
    private function ensurePDOIsset(
        EloquentQueryBuilderTask $queryTask
    ): void {
        if (!is_null($this->pdo)) {
            return;
        }
        
        $connectionName = $queryTask->getQueryBuilderConnectionName();
    
        $queryTaskPdo = DB::connection($connectionName)->getPdo();

        $this->pdo = $queryTaskPdo;

        $this->driver = (string) $this->pdo->getAttribute(
            PDO::ATTR_DRIVER_NAME
        );
    }

    /**
     * Reserves an idempotency key, checks for an existing result,
     * executes a fresh write, and persists its result.
     *
     * IMPORTANT:
     * The caller must already have started a transaction on this
     * exact PDO connection.
     *
     * @param EloquentQueryBuilderTask $queryTask
     * @return mixed
     */
    private function processIdempotentWrite(
        EloquentQueryBuilderTask $queryTask
    ): mixed {
        $this->ensurePDOIsset($queryTask);
        $this->assertTransactionIsActive();

        $idempotencyKey = $queryTask->getIdempotencyKey();
        $scope = $queryTask->getIdempotencyScope();
        $tableName = $queryTask->getIdempotencyTableName();

        if (
            !is_string($idempotencyKey) ||
            $idempotencyKey === '' ||
            !is_string($scope) ||
            $scope === ''
        ) {
            throw new InvalidArgumentException(
                'The idempotency key and scope must both be configured.'
            );
        }

        if (strlen($idempotencyKey) > self::MAX_IDEMPOTENCY_KEY_LENGTH) {
            throw new InvalidArgumentException(
                'The idempotency key cannot exceed 255 characters.'
            );
        }

        if (!is_string($tableName) || trim($tableName) === '') {
            throw new LogicException(
                'The idempotency table has not been configured.'
            );
        }

        /*
         * This hash must be stable for equivalent requests.
         * EloquentQueryBuilderTask provides this based on its query
         * identity and associated arguments.
         *
         * IMPORTANT:
         * This part requires `laravel/framework` helpers.php (+ `illuminate/http`) for `request()` to work
         */
        $requestHash = password_hash(request()->fullUrl() . request()->method()) . $queryTask->getQuerySqlHash();

        if (!is_string($requestHash) || $requestHash === '') {
            throw new LogicException(
                'Unable to generate the idempotency request hash.'
            );
        }

        $table = $this->quoteTableName($tableName);

        /*
         * 
         * Attempt to reserve the key.
         *
         * The composite primary key (idempotency_key, scope)
         * guarantees that only one transaction can create the
         * reservation for a given operation.
         *
         * The database-specific conflict handling makes this
         * operation safe when another request has already inserted
         * the same key.
         */
        $this->reserveIdempotencyKey(
            $table,
            $idempotencyKey,
            $scope,
            $requestHash
        );

        /**
         * Check whether the ressource is newer than expected
         *
         * If it is then if means it has been modified since
         * the GMT datetime recorded by `If-Unmodified-Since`.
         *
         * @TODO: Use $x and compare with lasst `created_at` for
         *        resource. 
         */
        $x = $queryTask->getUnmodifiedSince();

        /*
         *
         * Lock and retrieve the idempotency record.
         */
        $record = $this->findIdempotencyRecord(
            $table,
            $idempotencyKey,
            $scope
        );

        if ($record === null) {
            throw new RuntimeException(
                'Unable to retrieve the idempotency record after reservation.'
            );
        }

        /*
         *
         * Reject reuse of the same key for a different request.
         */
        if (!hash_equals(
            (string) $record['request_hash'],
            $requestHash
        )) {
            throw new RuntimeException(
                'The idempotency key has already been used with a different request payload.'
            );
        }

        /*
         * 
         * If the operation has completed, return the stored result.
         *
         * completed_at is the authoritative completion indicator.
         * The response itself may legitimately be JSON null.
         */
        if ($record['completed_at'] !== null) {
            return $this->decodeStoredResponse(
                $record['response']
            );
        }

        /*
         * 
         * A record that exists but is incomplete is not a fresh
         * operation. Do not execute the write a second time.
         *
         * Under the intended transaction design, an incomplete
         * record should not normally be visible as a committed
         * record: the reservation and completion update are part
         * of the same transaction.
         */
        if (!$this->wasIdempotencyRecordInsertedByCurrentStatement()) {
            throw new RuntimeException(
                'An operation with this idempotency key is already in progress or requires reconciliation.'
            );
        }

        /*
         * 
         * Execute the fresh write.
         */
        $result = $queryTask->getQueryTaskResult();

        /*
         * 
         * Persist the response and mark the operation completed.
         *
         * This update participates in the same externally managed
         * transaction as the original write.
         */
        $this->completeIdempotencyRecord(
            $table,
            $idempotencyKey,
            $scope,
            $requestHash,
            $result
        );

        return $result;
    }

    /**
     * Inserts an incomplete idempotency record if one does not
     * already exist.
     *
     * @param string $table
     * @param string $idempotencyKey
     * @param string $scope
     * @param string $requestHash
     * @return void
     */
    private function reserveIdempotencyKey(
        string $table,
        string $idempotencyKey,
        string $scope,
        string $requestHash
    ): void {
        $this->idempotencyRecordInserted = false;
        
        $reconciliationWaitMilliseconds = (int) QueryConfig::get(
            'groquel.tasks.reconciliationWaitMilliseconds',
            30000
        );

        if ($reconciliationWaitMilliseconds < 0) {
            throw new InvalidArgumentException(
                'The reconciliation wait duration cannot be negative.'
            );
        }

        /*
         * The schema uses CHAR(13), so store a 13-digit Unix
         * timestamp in milliseconds.
         */
        $waitUntil = sprintf(
            '%013d',
            (int) floor(microtime(true) * 1000)
                + $reconciliationWaitMilliseconds
        );

        $columns = '
            idempotency_key,
            request_hash,
            reconcilation_wait_until,
            scope,
            response,
            created_at,
            completed_at
        ';

        $values = '
            :idempotency_key,
            :request_hash,
            :reconcilation_wait_until,
            :scope,
            NULL,
            CURRENT_TIMESTAMP,
            NULL
        ';

        $sql = match ($this->driver) {
            'pgsql' => "
                INSERT INTO {$table} ({$columns})
                VALUES ({$values})
                ON CONFLICT (idempotency_key, scope) DO NOTHING
            ",

            'mysql' => "
                INSERT INTO {$table} ({$columns})
                VALUES ({$values})
                ON DUPLICATE KEY UPDATE
                    idempotency_key = idempotency_key
            ",

            'sqlite' => "
                INSERT INTO {$table} ({$columns})
                VALUES ({$values})
                ON CONFLICT (idempotency_key, scope) DO NOTHING
            ",

            default => throw new RuntimeException(
                "Unsupported database driver for idempotency: {$this->driver}"
            ),
        };

        $statement = $this->pdo->prepare($sql);

        $statement->execute([
            ':idempotency_key' => $idempotencyKey,
            ':request_hash' => $requestHash,
            ':reconcilation_wait_until' => $waitUntil,
            ':scope' => $scope,
        ]);

        /*
         * PostgreSQL and SQLite report zero affected rows when
         * ON CONFLICT DO NOTHING does not insert a new record.
         *
         * MySQL's no-op duplicate-key update normally reports zero
         * affected rows when the existing row is unchanged.
         */
        $this->idempotencyRecordInserted = (
            $statement->rowCount() === 1
        );
    }

    /**
     * Retrieves and locks an idempotency record.
     *
     * @param string $table
     * @param string $idempotencyKey
     * @param string $scope
     * @return array<string, mixed>|null
     */
    private function findIdempotencyRecord(
        string $table,
        string $idempotencyKey,
        string $scope
    ): ?array {
        $sql = "
            SELECT
                idempotency_key,
                request_hash,
                reconcilation_wait_until,
                scope,
                response,
                created_at,
                completed_at
            FROM {$table}
            WHERE idempotency_key = :idempotency_key
              AND scope = :scope
        ";

        /*
         * SQLite does not support SELECT ... FOR UPDATE.
         * The insert reservation and transaction locking semantics
         * are used there instead.
         */
        if ($this->driver !== 'sqlite') {
            $sql .= ' FOR UPDATE';
        }

        $statement = $this->pdo->prepare($sql);

        $statement->execute([
            ':idempotency_key' => $idempotencyKey,
            ':scope' => $scope,
        ]);

        $record = $statement->fetch(PDO::FETCH_ASSOC);

        return $record === false ? null : $record;
    }

    /**
     * Returns whether the latest reservation insert created a row.
     *
     * @return bool
     */
    private function wasIdempotencyRecordInsertedByCurrentStatement(): bool
    {
        return $this->idempotencyRecordInserted;
    }

    /**
     * Stores the result and marks the idempotency record completed.
     *
     * @param string $table
     * @param string $idempotencyKey
     * @param string $scope
     * @param string $requestHash
     * @param mixed $result
     * @return void
     */
    private function completeIdempotencyRecord(
        string $table,
        string $idempotencyKey,
        string $scope,
        string $requestHash,
        mixed $result
    ): void {
        try {
            $response = json_encode(
                $result,
                JSON_THROW_ON_ERROR
            );
        } catch (JsonException $error) {
            throw new RuntimeException(
                'The write result could not be serialized for idempotency storage.',
                0,
                $error
            );
        }

        $sql = "
            UPDATE {$table}
            SET
                response = :response,
                completed_at = CURRENT_TIMESTAMP
            WHERE idempotency_key = :idempotency_key
              AND scope = :scope
              AND request_hash = :request_hash
              AND completed_at IS NULL
        ";

        $statement = $this->pdo->prepare($sql);

        $statement->execute([
            ':response' => $response,
            ':idempotency_key' => $idempotencyKey,
            ':scope' => $scope,
            ':request_hash' => $requestHash,
        ]);

        if ($statement->rowCount() !== 1) {
            throw new RuntimeException(
                'Unable to persist the completed idempotency record.'
            );
        }
    }

    /**
     * Decodes the previously stored JSON response.
     *
     * @param string|null $response
     * @return mixed
     */
    private function decodeStoredResponse(?string $response): mixed
    {
        if ($response === null) {
            return null;
        }

        try {
            /*
             * Decode JSON objects as stdClass objects, preserving
             * the distinction between JSON objects and JSON arrays.
             */
            return json_decode(
                $response,
                false,
                512,
                JSON_THROW_ON_ERROR
            );
        } catch (JsonException $error) {
            throw new RuntimeException(
                'The stored idempotency response contains invalid JSON.',
                0,
                $error
            );
        }
    }

    /**
     * Ensures that the caller has started a transaction on this
     * exact PDO connection.
     *
     * @return void
     */
    private function assertTransactionIsActive(): void
    {
        if (!$this->pdo->inTransaction()) {
            throw new LogicException(
                'Idempotent writes must execute inside an externally managed database transaction.'
            );
        }
    }

    /**
     * Safely quotes a configured SQL table identifier.
     *
     * Table names cannot be bound as PDO parameters, so validate
     * every identifier segment before quoting it.
     *
     * Supports schema-qualified names such as public.idempotency_keys.
     *
     * @param string $tableName
     * @return string
     */
    private function quoteTableName(string $tableName): string
    {
        $segments = explode('.', $tableName);

        foreach ($segments as $segment) {
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $segment)) {
                throw new InvalidArgumentException(
                    'The configured idempotency table name is invalid.'
                );
            }
        }

        $quote = $this->driver === 'mysql' ? '`' : '"';

        return implode(
            '.',
            array_map(
                fn (string $segment): string =>
                    $quote . $segment . $quote,
                $segments
            )
        );
    }

    /**
     * Marks the query task as completely executed.
     *
     * @param EloquentQueryBuilderTask $queryTask
     * @return void
     */
    protected function finalizeProcessing(
        EloquentQueryBuilderTask $queryTask
    ): void {
        $queryTask->setAsCompletelyExecuted();
    }

    /**
     * Handles query-task processing failures.
     *
     * @param EloquentQueryBuilderTask $queryTask
     * @param Throwable $error
     * @return void
     */
    protected function finalizeProcessingWithError(
        EloquentQueryBuilderTask $queryTask,
        Throwable $error
    ): void {
        $previous = $error->getPrevious();

        if ($previous !== null) {
            throw $previous;
        }

        $queryKey = $queryTask->getQueryKey();

        throw new Exception(
            "Database query task='{$queryKey}' failed; reason: ('{$error->getMessage()}')",
            0,
            $error
        );
    }

    /**
     * Handles tasks that cannot be processed by this handler.
     *
     * @param EloquentQueryBuilderTask $queryTask
     * @return mixed
     */
    protected function alternateProcessing(
        EloquentQueryBuilderTask $queryTask
    ): mixed {
        $queryKey = $queryTask->getQueryKey();

        throw new Exception(
            "Database query task='{$queryKey}' failed; reason: unknown"
        );
    }
}

?>
