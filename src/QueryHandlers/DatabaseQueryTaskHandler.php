<?php

namespace Groquel\Laravel\QueryHandlers;

use Exception;
use Throwable;
use PDO;
use RuntimeException;
use LogicException;
use InvalidArgumentException;

use Groquel\Laravel\QueryHandlers\Contracts\StorageQueryTask;
use Groquel\Laravel\Idempotency\IdempotencyKeyStore;
use Groquel\Laravel\Idempotency\ResultCodec;
use Groquel\Laravel\QueryHandlerTasks\EloquentQueryBuilderTask;

use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class DatabaseQueryTaskHandler extends StorageQueryTaskHandler
{
    /**
     * The maximum length of the idempotency key.
     */
    private const MAX_IDEMPOTENCY_KEY_LENGTH = 255;

    /**
     * @HINT: Public so callers can map them to HTTP 409 / 412 without
     *        copy-pasting message strings (the README compared raw strings,
     *        one of them misspelt "Idempoteency").
     */
    public const IN_PROGRESS_MESSAGE =
        'An operation with this idempotency key is already in progress or requires reconciliation.';

    public const PRECONDITION_FAILED_MESSAGE =
        'Idempotency check has entered failure state as resource is newer than expected.';

    /**
     * Request attribute set when a write was answered from a stored response.
     */
    public const REPLAY_REQUEST_ATTRIBUTE = 'groquel.idempotent_replay';

    /**
     * PDO injected through the constructor (optional).
     *
     * @var PDO|null
     */
    private ?PDO $injectedPdo;

    /**
     * PDO used for the task currently being processed.
     *
     * @HINT:  Resolve it per task unless one was injected.
     *
     * @var PDO|null
     */
    private ?PDO $pdo = null;

    /**
     * @param string $skipHandlerErrorMessage
     * @param PDO|null $pdoInstance
     */
    public function __construct(
        string $skipHandlerErrorMessage = "",
        ?PDO $pdoInstance = null
    ) {
        parent::__construct($skipHandlerErrorMessage);

        $this->injectedPdo = $pdoInstance;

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
        $this->pdo = null;
        $this->injectedPdo = null;
    }

    /**
     * @param StorageQueryTask $queryTask
     * @throws Throwable
     * @return StorageQueryTask
     */
    /** @phpstan-ignore return.missing */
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
     * @throws Throwable
     * @return mixed
     */
    protected function beginProcessing(
        StorageQueryTask $queryTask
    ): mixed {
        assert($queryTask instanceof EloquentQueryBuilderTask);

        /** @var EloquentQueryBuilderTask $queryTask */
        if ($queryTask->isRead()) {
            return $queryTask->getQueryTaskResult();
        }

        $canRequestBeHandy = $this->canUseHandyRequestObject();

        $idempotencyKey = $queryTask->getIdempotencyKey();
        $idempotencyScope = $canRequestBeHandy ? $this->getIdempotencyScope() : null;

        /*
         * A write without an idempotency key follows the normal
         * execution path.
         */
        if ($idempotencyKey === null || $idempotencyScope === null) {
            /* @HINT: `If-Unmodified-Since` is a precondition on the write itself, idempotency key or not. */
            $this->assertResourceUnmodifiedSince($queryTask);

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
        $connectionName = $queryTask->getQueryBuilderConnectionName();

        $this->pdo = $this->injectedPdo
            ?? DB::connection($connectionName !== "" ? $connectionName : null)->getPdo();
    }

    /**
     * Enforces `If-Unmodified-Since` (RFC 9110 §13.1.4) for a write.
     *
     * @param EloquentQueryBuilderTask $queryTask
     * @throws RuntimeException  with PRECONDITION_FAILED_MESSAGE (→ HTTP 412)
     * @return void
     */
    private function assertResourceUnmodifiedSince(
        EloquentQueryBuilderTask $queryTask
    ): void {
        $unmodifiedSince = $queryTask->getUnmodifiedSinceDate();

        if ($unmodifiedSince === null) {
            return;
        }

        $latestUpdate = $queryTask->getLatestUpdatedAt();

        /*
         * @NOTE: HTTP dates have one-second precision, so compare whole seconds.
         */
        if (
            $latestUpdate !== null
            && $latestUpdate->getTimestamp() > $unmodifiedSince->getTimestamp()
        ) {
            throw new RuntimeException(self::PRECONDITION_FAILED_MESSAGE);
        }
    }

    /**
     * Get the idempotency scope
     * 
     * @return string
     */
    private function getIdempotencyScope (): string {
        $request = request();
        assert($request instanceof Request);
        $scope = $request->attributes->get('mscope');

        /*
         * @HINT: Query-level records live in their own "query:" namespace. The
         *        middleware reserves (key, "http:…") for the same request and only
         *        completes it after the controller returns, so sharing its scope
         *        makes every idempotent write behind the middleware see that
         *        in-progress row and fail. Same base scope, separate rows.
         * @NOTE: `mscope` is set by EnforceIdempotency with an "http:" prefix;
         *        it is stripped so the base reads e.g. "query:payments.create".
         */
        if (is_string($scope) && str_starts_with($scope, 'http:')) {
            $scope = substr($scope, strlen('http:'));
        }

        return 'query:' . ($scope ?? $request->route()?->getName() ?? ($request->getMethod() . ' ' . $request->path()));
    }

    /**
     * Check that `request()` function can be used
     * 
     * @return bool
     */
    private function canUseHandyRequestObject (): bool {
        $app = function_exists('app') ? app() ?? new class {
            /** @phpstan-ignore-next-line parameter.unused */
            public function bound(string $abstract): bool
            {
                return false; //@INFO: Safe default behavior
            } 
        } : null;

        return !is_null($app) && $app->bound('request') && $app instanceof Container;
    }

    /**
     * Method + full URL + body: a retry must send exactly the same request.
     *
     * @return string
     */
    private function fingerprint(): string {
        $request = request();
        assert($request instanceof Request);

        return hash(
            'sha256',
            $request->getMethod() . ' ' . $request->fullUrl() . "\n" . hash('sha256', (string) $request->getContent())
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
     * @throws Throwable
     * @return mixed
     */
    private function processIdempotentWrite(
        EloquentQueryBuilderTask $queryTask
    ): mixed {
        $this->ensurePDOIsset($queryTask);
        $this->assertTransactionIsActive();

        assert($this->pdo instanceof PDO);

        $canRequestBeHandy = $this->canUseHandyRequestObject();

        $idempotencyKey = $queryTask->getIdempotencyKey();
        $scope = $canRequestBeHandy ? $this->getIdempotencyScope() : null;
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
        /**
         *
         * @NOTE:  Use a deterministic digest. `request()` is not optional so the handler
         *         cannot be allowed to run in queues/CLI or outside a full Laravel app.
         */
        /*
         * @HINT: The request fingerprint alone (method + URL + body) is the same for
         *        every write made while handling one request. Adding the task's own
         *        query hash keeps two different writes under one key apart: the
         *        second is rejected as "a different request payload" instead of
         *        silently getting the first write's stored result.
         */
        $requestHash = $canRequestBeHandy
            ? hash('sha256', $this->fingerprint() . '|' . $queryTask->getQuerySqlHash())
            : '';

        if (!is_string($requestHash) || $requestHash === '') {
            throw new LogicException(
                'Unable to generate the idempotency request hash.'
            );
        }

        /*
         * @INFO: All SQL for the idempotency table lives in IdempotencyKeyStore,
         *        which the EnforceIdempotency middleware shares.
         */
        $store = new IdempotencyKeyStore($this->pdo, $tableName);
 

        /*
         * Attempt to reserve the key.
         *
         * The composite primary key (idempotency_key, scope)
         * guarantees that only one transaction can create the
         * reservation for a given operation.
         *
         * The database-specific conflict handling makes this
         * operation safe when another request has already inserted
         * the same key.
         * 
         * The composite primary key (idempotency_key, scope) guarantees that
         * only one transaction can create the reservation for a given operation.
         */
        $reservedByThisCall = $store->reserve(
            $idempotencyKey,
            $scope,
            $requestHash
        );

        /**
         * Lock and retrieve the idempotency record.
         */
        $record = $store->find($idempotencyKey, $scope, true);

        if ($record === null) {
            throw new RuntimeException(
                'Unable to retrieve the idempotency record after reservation.'
            );
        }

        $storedHash = $record['request_hash'] ?? null;

        /*
         *
         * Reject reuse of the same key for a different request.
         */
        if (!is_string($storedHash) || !hash_equals(
            $storedHash,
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
         *
         * @HINT: ResultCodec rebuilds the original PHP type (Model, Eloquent
         *        Collection, Support Collection, stdClass rows, int …), so a
         *        retry sees the same type as the first call.
         */
        if ($record['completed_at'] !== null) {
            $queryTask->markAsIdempotentReplay();

            if ($canRequestBeHandy) {
                $request = request();
                assert($request instanceof Request);

                /* @INFO: EnforceIdempotency adds `X-Idempotent-Replay: true` when it sees this attribute. */
                $request->attributes->set(self::REPLAY_REQUEST_ATTRIBUTE, true);
            }

            $encodedResponse = $record['response'] ?? null;
            assert(is_string($encodedResponse) || $encodedResponse === null);
            
            return ResultCodec::decode($encodedResponse);
        }

        /**
         * A record that exists but is incomplete belongs to another attempt.
         *
         * @HINT: Once its reconciliation deadline (`reconcilation_wait_until`)
         *        has passed, the attempt is treated as abandoned and a retry
         *        with the same payload takes it over. Before that, it is
         *        "in progress" (HTTP 409).
         */
        if (!$reservedByThisCall && !$store->reclaim($record, $requestHash)) {
            throw new RuntimeException(self::IN_PROGRESS_MESSAGE);
        }

        /**
         * Check whether the resource is newer than expected.
         *
         * If it is, it has been modified since the GMT datetime
         * recorded by `If-Unmodified-Since`. Runs after the replay check, so
         * a retried request still gets its stored response instead of a 412.
         */
        $this->assertResourceUnmodifiedSince($queryTask);

        /**
         * Execute the fresh write.
         */
        $result = $queryTask->getQueryTaskResult();

        /** 
         * Persist the response and mark the operation completed.
         *
         * This update participates in the same externally managed
         * transaction as the original write.
         */
        $store->complete(
            $idempotencyKey,
            $scope,
            $requestHash,
            $result
        );

        return $result;
    }

    /**
     * Ensures that the caller has started a transaction on this
     * exact PDO connection.
     *
     * @return void
     */
    private function assertTransactionIsActive(): void
    {
        assert($this->pdo instanceof PDO);

        if (!$this->pdo->inTransaction()) {
            throw new LogicException(
                'Idempotent writes must execute inside an externally managed database transaction.'
            );
        }
    }

    /**
     * Marks the query task as completely executed.
     *
     * @return void
     */
    protected function finalizeProcessing(
        StorageQueryTask $queryTask,
        mixed $result
    ): void {
        $queryTask->setAsCompletelyExecuted();
    }

    /**
     * Handles query-task processing failures.
     *
     * @param Throwable $error
     * @return void
     */
    protected function finalizeProcessingWithError(
        StorageQueryTask $queryTask,
        Throwable $error
    ): void {
        
        if (
            $error->getMessage() === self::IN_PROGRESS_MESSAGE
            || $error->getMessage() === self::PRECONDITION_FAILED_MESSAGE
        ) {
            throw $error;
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
     * @return mixed
     */
    protected function alternateProcessing(
        StorageQueryTask $queryTask
    ): mixed {
        $queryKey = $queryTask->getQueryKey();

        throw new Exception(
            "Database query task='{$queryKey}' failed; reason: unknown"
        );
    }
}
