<?php

namespace Groquel\Laravel\QueryHandlerTasks;

use Closure;
use BackedEnum;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use JsonSerializable;
use InvalidArgumentException;
use BadMethodCallException;
use LogicException;
use Stringable;
use UnexpectedValueException;

use Groquel\Laravel\QueryHandlers\Contracts\StorageQueryTask;

use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Query\Builder as BaseQueryBuilder;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Facades\Config as QueryConfig;
use Illuminate\Database\Eloquent\Builder as QueryBuilder;

/**
 *
 *
 *
 *
 * @USAGE: For callbacks, always assign an explicit key:
 *
 * $queryTask = new EloquentQueryBuilderTask(
 *   function ($userId) {
 *     return DB::table('users')
 *       ->where('id', $userId)
 *       ->first();
 *   }
 * );
 *
 * $queryTask->setQueryKey('api.find-by-id.v1');
 * $queryTask->setCallbackArguments([10]);
 *
 * If you change the callback's behavior, such 
 * that the query changes in form and bindings 
 * then, change v1 to v2 in the query key.
 *
 */
final class EloquentQueryBuilderTask implements StorageQueryTask
{
    /**
     * Query builder or executable callback.
     *
     * @var QueryBuilder|Closure
     */
    private QueryBuilder|Closure $queryBuilder;

    /**
     * Method to execute on the query builder.
     *
     * @var string
     */
    private string $trigger;

    /**
     * Arguments passed to the trigger.
     *
     * @var array
     */
    private array $methodArguments;

    /**
     * Arguments passed to the callback.
     *
     * @var array
     */
    private array $callbackArguments;

    /**
     * Extra tables this task's result depends on, from setQueryKey(..., tables: [...]).
     *
     * Entries are "table" or "connection:table".
     *
     * @var list<string>
     */
    private array $declaredTables = [];

    /**
     * Whether the result came from a stored idempotent response.
     *
     * @var bool
     */
    private bool $idempotentReplay = false;

    /**
     * Results of the query tasks that ran before this one (keyed by query key).
     *
     * @HINT: Kept apart from `$callbackArguments` so explicit callback
     *        arguments (see @USAGE above) are not overwritten by the executor.
     *
     * @var array|null
     */
    private ?array $previousResults = null;

    /**
     * Explicit query task identifier.
     *
     * @var string
     */
    private string $queryTaskName;

    /**
     * Indicates whether the task has been executed.
     *
     * @var bool
     */
    private bool $executed;

    /**
     * Maximum permitted idempotency key length.
     */
    private const MAX_IDEMPOTENCY_KEY_LENGTH = 255;
    
    /**
     * Supported read operations.
     *
     * @HINT:  Keep every entry lower-case; the lookup lower-cases the trigger.
     */
    private const READ_METHODS = [
        "select",
        "first",
        "firstorfail",
        "find",
        "findmany",
        "findorfail",
        "sole",
        "value",
        "pluck",
        "get",
        "exists",
        "doesntexist",
        "count",
        "sum",
        "avg",
        "average",
        "min",
        "max"
    ];

    /**
     * Supported write (mutation) operations.
     *
     * @HINT: Read/write classification is decided by the trigger FIRST.
     *        A trigger that is in neither list is treated as a write: that
     *        is the safe default (never cached, always invalidates).
     */
    private const WRITE_METHODS = [
        "insert",
        "insertgetid",
        "insertorignore",
        "insertusing",
        "update",
        "updateorinsert",
        "upsert",
        "delete",
        "forcedelete",
        "increment",
        "decrement",
        "incrementeach",
        "decrementeach",
        "truncate"
    ];

    /**
     * Default name of a query task without an explicit key.
     */
    private const ANONYMOUS_QUERY_KEY = "anonymous.v0";
    
    /**
     * SQL statements considered read-only.
     */
    private const RAW_READ_PATTERN =
        '/^\s*(select|show|explain(?!\s+(\(\s*)?analy[sz]e))\b/i';
    
    /**
     * Idempotency key.
     *
     * @var string|null
     */
    private ?string $idempotencyKey = null;
    
    /**
     * Configured idempotency table name.
     *
     * @var string|null
     */
    private ?string $idempotencyTableName = null;

    /**
     * Unmodified Since.
     *
     * @var string|null
     */
    private ?string $ifUnmodifiedSince = null;

    /**
     * @param QueryBuilder|Closure $queryBuilder
     * @param string $nameOfMethodToCall
     * @param array $methodArguments
     */
    public function __construct(
        QueryBuilder|Closure $queryBuilder,
        string $nameOfMethodToCall = "",
        array $methodArguments = []
    ) {
        $this->queryBuilder = $queryBuilder;

        $this->trigger = $nameOfMethodToCall;

        $this->methodArguments = $methodArguments;

        $this->callbackArguments = [];

        $this->queryTaskName = self::ANONYMOUS_QUERY_KEY;

        $this->executed = false;
    }

    /**
     * Determines whether the query builder contains raw SQL expressions.
     *
     * @return bool
     */
    private function queryHasRawExpressions(): bool
    {
        if ($this->queryBuilder instanceof Closure) {
            return false;
        }
    
        $queryBuilder = $this->queryBuilder->getQuery();
    
        /**
         * Inspect the query components that can contain SQL expressions.
         */
        $components = [
            $queryBuilder->columns,
            $queryBuilder->from,
            $queryBuilder->joins,
            $queryBuilder->wheres,
            $queryBuilder->groups,
            $queryBuilder->havings,
            $queryBuilder->orders,
            $queryBuilder->unions,
            $queryBuilder->unionOrders
        ];
    
        foreach ($components as $component) {
            if ($this->containsRawExpression($component)) {
                return true;
            }
        }
    
        return false;
    }
    
    /**
     * Recursively checks a query component for Laravel raw SQL expressions.
     *
     * @param mixed $value
     * @param \SplObjectStorage|null $visited
     * @return bool
     */
    private function containsRawExpression(
        mixed $value,
        ?\SplObjectStorage $visited = null
    ): bool {
        if ($value instanceof Expression) {
            return true;
        }
    
        if (is_array($value)) {
            foreach ($value as $item) {
                if ($this->containsRawExpression($item, $visited)) {
                    return true;
                }
            }
    
            return false;
        }
    
        if (!is_object($value)) {
            return false;
        }
    
        $visited ??= new \SplObjectStorage();
    
        if ($visited->contains($value)) {
            return false;
        }
    
        $visited->attach($value);
    
        foreach (get_object_vars($value) as $property) {
            if ($this->containsRawExpression($property, $visited)) {
                return true;
            }
        }
    
        return false;
    }

    /**
     * Returns the query builder table name.
     *
     * Illuminate\Database\Query\Builder does not
     * implement getModel().
     *
     * @return string
     */
    public function getQueryBuilderTableName(): string
    {
        if ($this->queryBuilder instanceof Closure) {
            return "";
        }

        $tableName = $this->queryBuilder->getQuery()->from;

        if (!is_string($tableName)) {
            $tableName = $this->queryBuilder->getModel()->getTable();
        }

        if (is_string($tableName)) {
            return $tableName;
        }

        if ($tableName instanceof Stringable) {
            return (string) $tableName;
        }

        return "";
    }

    /**
     * Returns the query builder connection name.
     *
     * @return string
     */
    public function getQueryBuilderConnectionName(): string
    {
        if ($this->queryBuilder instanceof Closure) {
            return "";
        }

        return $this->queryBuilder
            ->getQuery()
            ->getConnection()
            ->getName() ?? "";
    }

    /**
     * Returns the query builder SQL string.
     *
     * IMPORTANT:
     * This returns parameterized SQL, not interpolated SQL.
     *
     * @return string
     */
    public function getQueryBuilderSqlString(): string
    {
        if ($this->queryBuilder instanceof Closure) {
            return "";
        }

        return $this->queryBuilder->toSql();
    }

    /**
     * Determines whether this query task performs a read operation.
     *
     * Classification rules:
     *
     * 1. A trigger listed in READ_METHODS is a read.
     * 2. A trigger listed in WRITE_METHODS is a write.
     * 3. Anything else (including an empty trigger) is a write.
     *
     * @HINT:  Raw SQL expressions are still inspected, but only to decide whether
     *         a READ is safe to cache (see isCacheable()).
     *
     * @return bool
     */
    public function isRead(): bool
    {
        $trigger = strtolower($this->trigger);

        if (in_array($trigger, self::WRITE_METHODS, true)) {
            return false;
        }

        return in_array(
            $trigger,
            self::READ_METHODS,
            true
        );
    }

    /**
     * Determines whether the result of this task may be stored in a cache.
     *
     * - Writes are never cacheable.
     * - Locking reads (`lockForUpdate()`, `sharedLock()`) are never cacheable:
     *   the lock only means something when the database is actually hit.
     * - Reads whose raw SQL expressions don't compile to SELECT/SHOW/EXPLAIN
     *   are not cacheable.
     * - Closure tasks are only cacheable with an explicit query key.
     *
     * @return bool
     */
    public function isCacheable(): bool
    {
        if (!$this->isRead()) {
            return false;
        }

        if ($this->queryBuilder instanceof Closure) {
            return $this->hasExplicitQueryKey();
        }

        if ($this->queryBuilder->getQuery()->lock !== null) {
            return false;
        }

        if ($this->queryHasRawExpressions()) {
            return preg_match(
                self::RAW_READ_PATTERN,
                $this->queryBuilder->toSql()
            ) === 1;
        }

        return true;
    }

    /**
     * Determines whether this query task performs a write operation.
     *
     * A write is any operation that is not classified as a read.
     *
     * Includes INSERT, UPDATE, DELETE, REPLACE, DDL and WITH queries.
     *
     * @return bool
     */
    public function isWrite(): bool
    {
        return !$this->isRead();
    }

    /**
     * Stores the GMT datetime value for `If-Unmodified-Since`
     *
     * @param string $ifUnmodifiedSince
     * @return void
     */
    public function storeUnmodifiedSince(
        string $ifUnmodifiedSince
    ): void {
        if (strlen($ifUnmodifiedSince) == 0) {
            throw new InvalidArgumentException("unmodified since cannot be empty");
        }

        /* @HINT: Reject garbage early instead of failing deep inside the write. */
        if ($this->parseHttpDate($ifUnmodifiedSince) === null) {
            throw new InvalidArgumentException(
                "unmodified since must be an HTTP-date, e.g. 'Sun, 13 Dec 2026 10:00:00 GMT'"
            );
        }

        $this->ifUnmodifiedSince = $ifUnmodifiedSince;
    }

    /**
     * Get the HTTP-date since last modified as
     * a string
     * 
     * @return string|null
     */
    public function getUnmodifiedSince(): ?string {
        return $this->ifUnmodifiedSince;
    }

    /**
     * Returns the `If-Unmodified-Since` value as a UTC date, if one was stored.
     *
     * @return DateTimeImmutable|null
     */
    public function getUnmodifiedSinceDate(): ?DateTimeImmutable {
        return $this->ifUnmodifiedSince === null
            ? null
            : $this->parseHttpDate($this->ifUnmodifiedSince);
    }

    /**
     * Returns the newest `updated_at` among the rows this task targets.
     *
     * Used to enforce `If-Unmodified-Since` (HTTP 412 Precondition Failed).
     *
     * @return DateTimeImmutable|null  null when unknown (closure, no timestamps, no rows)
     */
    public function getLatestUpdatedAt(): ?DateTimeImmutable {
        if ($this->queryBuilder instanceof Closure) {
            return null;
        }

        $model = $this->queryBuilder->getModel();

        if (!$model->usesTimestamps() || $model->getUpdatedAtColumn() === null) {
            return null;
        }

        $latest = (clone $this->queryBuilder)->max(
            $model->qualifyColumn($model->getUpdatedAtColumn())
        );

        if ($latest === null) {
            return null;
        }

        return $latest instanceof DateTimeInterface
            ? DateTimeImmutable::createFromInterface($latest)
            : new DateTimeImmutable((string) $latest, new DateTimeZone("UTC"));
    }

    /**
     * @param string $value
     * @return DateTimeImmutable|null
     */
    private function parseHttpDate(string $value): ?DateTimeImmutable {
        $date = DateTimeImmutable::createFromFormat(
            "D, d M Y H:i:s \\G\\M\\T",
            trim($value),
            new DateTimeZone("UTC")
        );

        return $date === false ? null : $date;
    }

    /**
     * Gives access to the wrapped builder or callback.
     *
     * @return QueryBuilder|Closure
     */
    public function getQueryBuilder(): QueryBuilder|Closure {
        return $this->queryBuilder;
    }
    
    /**
     * Sets the query task identifier and, optionally, the tables its result depends on.
     *
     * @INFO: Writes bump a per-table version that is part of every cached read's key.
     *        A builder task already depends on its own table (and on tables it
     *        joins). A callback task has no table, so without `tables` it can
     *        only expire by TTL:
     *
     *        $task->setQueryKey('reports.monthly.v1', tables: ['orders', 'users']);
     *        $task->setQueryKey('audit.recent.v1', tables: ['audit:events']);   // "connection:table"
     *
     * @NOTE: The second argument is optional, so existing calls keep working.
     *        `StorageQueryTask::setQueryKey()` keeps its one-argument signature.
     *
     * @param string $newQueryTaskName
     * @param list<string> $tables  "table" or "connection:table"
     * @throws InvalidArgumentException
     * @return void
     */
    public function setQueryKey(
        string $newQueryTaskName,
        array $tables = []
    ): void {
        if (strlen($newQueryTaskName) === 0) {
            throw new InvalidArgumentException("query key cannot be empty");
        }

        foreach ($tables as $table) {
            if (!is_string($table) || !preg_match('/^(?:[A-Za-z0-9_\-]+:)?[A-Za-z_][A-Za-z0-9_.]*$/', $table)) {
                throw new InvalidArgumentException(
                    "tables must be names like 'posts', 'public.posts' or 'connection:posts'"
                );
            }
        }

        $this->queryTaskName = $newQueryTaskName;
        $this->declaredTables = array_values(array_unique($tables));
    }

    /**
     * Tables whose writes must invalidate this task's cached result.
     *
     * - the builder's own table (builder tasks),
     * - tables it joins (builder tasks, reads only; see `$includeJoins`),
     * - tables declared with setQueryKey(..., tables: [...]).
     *
     * An empty connection means "the default connection" and is resolved by
     * the cache handler.
     *
     * @param bool $includeJoins
     * @return list<array{ connection: string, table: string}>  sorted, unique
     */
    public function getDependentTables(bool $includeJoins = true): array
    {
        $ownConnection = $this->getQueryBuilderConnectionName();
        $dependencies = [];

        $ownTable = $this->getQueryBuilderTableName();
        if ($ownTable !== "") {
            $dependencies[] = ["connection" => $ownConnection, "table" => $this->stripTableAlias($ownTable)];
        }

        if ($includeJoins && !($this->queryBuilder instanceof Closure)) {
            foreach ($this->queryBuilder->getQuery()->joins ?? [] as $join) {
                if (is_string($join->table)) {
                    $dependencies[] = ["connection" => $ownConnection, "table" => $this->stripTableAlias($join->table)];
                }
            }
        }

        foreach ($this->declaredTables as $declared) {
            [$connection, $table] = str_contains($declared, ":")
                ? explode(":", $declared, 2)
                : [$ownConnection, $declared];

            $dependencies[] = ["connection" => $connection, "table" => $table];
        }

        $unique = [];
        foreach ($dependencies as $dependency) {
            $unique[$dependency["connection"] . ":" . $dependency["table"]] = $dependency;
        }
        ksort($unique);

        return array_values($unique);
    }

    /**
     * "posts as p" → "posts"
     *
     * @param string $table
     * @return string
     */
    private function stripTableAlias(string $table): string
    {
        return preg_split('/\s+as\s+/i', trim($table))[0];
    }

    /**
     * Marks the result as replayed from a stored idempotent response.
     *
     * @return void
     */
    public function markAsIdempotentReplay(): void
    {
        $this->idempotentReplay = true;
    }

    /**
     * Whether the result came from a stored idempotent response (the write did not run again).
     *
     * @return bool
     */
    public function isIdempotentReplay(): bool
    {
        return $this->idempotentReplay;
    }

    /**
     * Whether setQueryKey() was called with a real (non-anonymous) key.
     *
     * @return bool
     */
    public function hasExplicitQueryKey(): bool
    {
        return $this->queryTaskName !== ""
            && $this->queryTaskName !== self::ANONYMOUS_QUERY_KEY;
    }

    /**
     * Returns the query task identifier.
     *
     * @return string
     */
    public function getQueryKey(): string
    {
        return $this->queryTaskName;
    }

    /**
     * Sets callback arguments.
     *
     * @param array $newCallbackArguments
     * @return void
     */
    public function setCallbackArguments(
        array $newCallbackArguments
    ): void {
        /*
         * @HINT: `$callback(...$args)` treats string keys as NAMED arguments
         *        (PHP 8.1+), so an associative array blows up with
         *        "Unknown named parameter". Keep positional arguments only.
         */
        $this->callbackArguments = array_values($newCallbackArguments);
    }

    /**
     * Hands the results of earlier tasks (keyed by query key) to a callback task.
     *
     * The callback receives them as its LAST argument:
     * `function (...$callbackArguments, array $previousResults)`.
     *
     * @param array $previousResults
     * @return void
     */
    public function setPreviousResults(array $previousResults): void
    {
        $this->previousResults = $previousResults;
    }

    /**
     * Returns a query signature.
     *
     * This is useful for identifying a query, but does
     * not include its bindings.
     *
     * Use getQueryCacheKey() for cache identity.
     *
     * @throws LogicException
     * @return string
     */
    public function getQuerySqlString(): string
    {
        if ($this->queryBuilder instanceof Closure) {
            return $this->getQueryKey();
        }

        $sqlQueryString = $this->getQueryBuilderSqlString();

        $tableName = $this->getQueryBuilderTableName();

        if ($sqlQueryString !== "") {
            return $sqlQueryString . "|" . $tableName;
        }

        throw new LogicException("No sql string for this query task");
    }

    /**
     * Generates a SHA-256 hash of the query identity.
     *
     * The hash includes:
     *
     * - SQL statement.
     * - Prepared SQL bindings.
     * - Database connection name.
     * - Database name.
     *
     * For Closure-based tasks, an explicitly assigned
     * query key is required.
     *
     * @return string
     */
    public function getQuerySqlHash(): string
    {
        $queryBuilder = $this->queryBuilder;

        if ($queryBuilder instanceof Closure) {
            if (!$this->hasExplicitQueryKey()) {
                throw new LogicException(
                    "Cannot generate a consistent cache hash for an anonymous query callback. " .
                    "Assign a query key using setQueryKey()."
                );
            }

            $queryIdentity = [
                "type" => "closure",
                "query_key" => $this->queryTaskName,
                "trigger" => $this->trigger,
                "callback_arguments" => $this->normalizeCacheValue(
                    $this->callbackArguments
                ),
                /* @HINT: earlier results change the callback's output, so they are part of its identity. */
                "previous_results" => $this->normalizeCacheValue(
                    $this->previousResults ?? []
                )
            ];
        } else {
            $connection = $queryBuilder->getQuery()->getConnection();

            /**
             * Prepare bindings using Laravel's connection.
             *
             * This applies Laravel's normal conversions,
             * including DateTimeInterface and boolean values.
             */
            $preparedBindings = $connection->prepareBindings(
                $queryBuilder->getBindings()
            );

            $normalizedBindings = $this->normalizeCacheValue(
                $preparedBindings
            );

            /*
             * @NOTE: 
             * 
             * `toRawSql()` was added in Laravel v10.15.x+
             * but we will use `toSql()` here so that 
             * hashed keys don't diverge.
             */
            $sql = $queryBuilder->toSql();

            $queryIdentity = [
                "type" => "query",
                "sql" => $sql,
                "bindings" => $normalizedBindings,
                "trigger" => $this->trigger,
                "method_arguments" => $this->normalizeCacheValue(
                    $this->methodArguments
                ),
                "connection" => $connection->getName() ?? "",
                "database" => $connection->getDatabaseName(),
                "driver" => $connection->getDriverName()
            ];
        }

        /**
         * JSON encoding provides a deterministic representation
         * of the query identity.
         */
        $serializedIdentity = json_encode(
            $queryIdentity,
            JSON_THROW_ON_ERROR
                | JSON_UNESCAPED_SLASHES
                | JSON_PRESERVE_ZERO_FRACTION
        );

        return hash("sha256", $serializedIdentity);
    }

    /**
     * Generates a stable/consistent cache key.
     *
     * Example:
     *
     * 'query:7d5e... (64 hexadecimal characters)'
     *
     * @return string
     */
    public function getQueryCacheKey(): string {
        /*
         * @TODO:  Closure tasks have no table name, so table-level invalidation
         *         can't reach them; they expire by TTL only.
         */
        $hash = $this->getQuerySqlHash();
        $tableName = $this->getQueryBuilderTableName();
        $prefix = "query";

        return $prefix . ":" . $hash . "|" . $tableName;
    }

    /**
     * Normalizes query binding values before hashing.
     *
     * This ensures that supported binding types have
     * deterministic representations.
     *
     * @param mixed $value
     * @throws InvalidArgumentException
     * @return mixed
     */
    private function normalizeCacheValue(
        mixed $value
    ): mixed {

        if ($value instanceof BackedEnum) {
            return [
                "__type" => "enum",
                "class" => get_class($value),
                "value" => $value->value
            ];
        }

        if ($value instanceof DateTimeInterface) {
            return [
                "__type" => "datetime",
                "class" => get_class($value),
                "value" => $value->format("Y-m-d H:i:s.uP")
            ];
        }

        if (is_string($value)) {
            /**
             * Base64 prevents invalid UTF-8 or binary
             * strings from causing JSON encoding problems.
             */
            return [
                "__type" => "string",
                "value" => base64_encode($value)
            ];
        }

        if (is_float($value)) {
            if (is_nan($value)) {
                return ["__type" => "float", "value" => "NAN"];
            }

            if ($value === INF) {
                return ["__type" => "float", "value" => "INF"];
            }

            if ($value === -INF) {
                return ["__type" => "float", "value" => "-INF"];
            }

            return $value;
        }

        if (is_array($value)) {
            $normalized = [];

            foreach ($value as $key => $item) {
                $normalized[$key] = $this->normalizeCacheValue($item);
            }

            return $normalized;
        }

        /*
         * @HINT: Previous results passed to callback tasks are usually Eloquent
         *        collections/models; hash them by their array form.
         */
        if ($value instanceof Arrayable) {
            return [
                "__type" => "arrayable",
                "class" => get_class($value),
                "value" => $this->normalizeCacheValue($value->toArray())
            ];
        }

        if ($value instanceof JsonSerializable) {
            return [
                "__type" => "json",
                "class" => get_class($value),
                "value" => $this->normalizeCacheValue($value->jsonSerialize())
            ];
        }

        if ($value instanceof Stringable) {
            return [
                "__type" => "stringable",
                "class" => get_class($value),
                "value" => (string) $value
            ];
        }

        if (is_object($value)) {
            throw new InvalidArgumentException(
                "Unsupported query binding object: " . get_class($value)
            );
        }

        if (is_resource($value)) {
            throw new InvalidArgumentException(
                "Resource values cannot be used as a database column entry or in a query cache hash"
            );
        }

        return $value;
    }

    /**
     * Marks the query task as completely executed.
     *
     * @return void
     */
    public function setAsCompletelyExecuted(): void
    {
        $this->executed = true;
    }

    /**
     * Indicates whether the query task has executed.
     *
     * @return bool
     */
    public function isExecuted(): bool
    {
        return $this->executed;
    }

    /**
     * Configures an idempotency key and its scope.
     *
     * The idempotency table is optional and is obtained
     * from Laravel configuration.
     *
     * @param string $idempotencyKey
     * @throws InvalidArgumentException
     * @throws LogicException
     * @return void
     */
    public function setIdempotencyKey(
        string $idempotencyKey
    ): void {
    
        /**
         * Validate the idempotency key.
         */
        if (trim($idempotencyKey) === "") {
            throw new InvalidArgumentException(
                "Idempotency key cannot be empty"
            );
        }
    
        $keyLength = function_exists("mb_strlen")
            ? mb_strlen($idempotencyKey, "UTF-8")
            : strlen($idempotencyKey);
    
        if ($keyLength > self::MAX_IDEMPOTENCY_KEY_LENGTH) {
            throw new InvalidArgumentException(
                "Idempotency key cannot exceed " .
                self::MAX_IDEMPOTENCY_KEY_LENGTH .
                " characters"
            );
        }
    
        /**
         * Retrieve the optional idempotency table name.
         */
        $tableName = QueryConfig::get(
            "groquel.tasks.idempotencyKeysTableName",
        ) ?: 'groquel_idempotency_keys';
    
        if (
            !is_string($tableName)
            || trim($tableName) === ""
        ) {
            throw new LogicException(
                "Cannot configure idempotency: " .
                "the idempotency keys table is not configured. " .
                "Set 'groquel.tasks.idempotencyKeysTableName' in Laravel configuration."
            );
        }
    
        /**
         * Store the idempotency configuration.
         */
        $this->idempotencyKey = $idempotencyKey;
    
        $this->idempotencyTableName = $tableName;
    }

    /**
     * Returns the configured idempotency key.
     *
     * @return string|null
     */
    public function getIdempotencyKey(): ?string
    {
        return $this->idempotencyKey;
    }
    
    /**
     * Returns the configured idempotency table name.
     *
     * @return string|null
     */
    public function getIdempotencyTableName(): ?string
    {
        return $this->idempotencyTableName;
    }

    /**
     * Executes the query task and returns its result.
     *
     * @throws BadMethodCallException
     * @return mixed
     */
    public function getQueryTaskResult(): mixed
    {
        $queryBuilder = $this->queryBuilder;

        /**
         * CASE 1:
         *
         * The query task is a Closure.
         *
         * Execute it directly and return its result.
         */
        if ($queryBuilder instanceof Closure) {
            $arguments = $this->callbackArguments;

            if ($this->previousResults !== null) {
                $arguments[] = $this->previousResults;
            }

            $returned = $queryBuilder(...$arguments);

            /*
             * @HINT: The README returns a *builder* from the callback and expects
             *        it to run. If a trigger is set, run it on the returned builder;
             *        otherwise the un-executed builder object would be returned.
             */
            if (
                $this->trigger !== ""
                && ($returned instanceof QueryBuilder || $returned instanceof BaseQueryBuilder)
            ) {
                return $returned->{$this->trigger}(...$this->methodArguments);
            }

            return $returned;
        }

        /**
         * CASE 2:
         *
         * The query task is a Laravel Query Builder.
         */
        if ($this->trigger === "") {
            return null;
        }

        /**
         * Verify that the requested operation is callable.
         *
         * @NOTE: Eloquent's Builder has `__call()`, so is_callable() is always
         *        true for it. Unknown methods still end up as a
         *        BadMethodCallException thrown by Laravel's ForwardsCalls.
         */
        if (!is_callable([$queryBuilder, $this->trigger])) {
            throw new BadMethodCallException(
                "Cannot execute query task: method '" .
                $this->trigger .
                "' is not callable on Illuminate Database Query Builder"
            );
        }

        /**
         * Execute the requested query builder operation.
         */
        return $queryBuilder->{$this->trigger}(
            ...$this->methodArguments
        );
    }
}
