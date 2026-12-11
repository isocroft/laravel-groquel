<?php

namespace Groquel\Laravel\QueryHandlerTasks;

use Closure;
use BackedEnum;
use DateTimeInterface;
use InvalidArgumentException;
use BadMethodCallException;
use LogicException;
use Stringable;
use UnexpectedValueException;

use Groquel\Laravel\QueryHandlers\Contracts\StorageQueryTask;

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
 * If you change the callback's behavior, change v1 to v2 in the query key.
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
     */
    private const READ_METHODS = [
        "select",
        "first",
        "pluck",
        "get",
        "exists",
        "doesntExist",
        "count"
    ];
    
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
     * Idempotency scope.
     *
     * @var string|null
     */
    private ?string $idempotencyScope = null;
    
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

        $this->queryTaskName = "anonymous.v0";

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
            $tableName = $thi->queryBuilder->getModel()->getTable();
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
     * 1. If the query has bindings or raw SQL expressions,
     *    inspect the generated SQL statement.
     *
     * 2. Otherwise, inspect the requested builder method.
     *
     * SELECT, SHOW and EXPLAIN (without ANALYZE) are reads.
     * Everything else, including WITH statements, is a write.
     *
     * @return bool
     */
    public function isRead(): bool
    {
        if ($this->queryBuilder instanceof Closure) {
            return in_array(
                strtolower($this->trigger),
                self::READ_METHODS,
                true
            );
        }
    
        $queryBuilder = $this->queryBuilder;
    
        $bindings = $queryBuilder->getBindings();
    
        $hasBindings = count($bindings) > 0;
    
        $hasRawExpressions = $this->queryHasRawExpressions();
    
        if ($hasBindings || $hasRawExpressions) {
            $sql = $queryBuilder->toSql();
    
            return preg_match(
                self::RAW_READ_PATTERN,
                $sql
            ) === 1;
        }
    
        return in_array(
            strtolower($this->trigger),
            self::READ_METHODS,
            true
        );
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

        $this->ifUnmodifiedSince = $ifUnmodifiedSince;
    }

    /**
     *
     * @return string
     */
    public function getUnmodifiedSince(): string {
        return $this->ifUnmodifiedSince;
    }
    
    /**
     * Sets the query task identifier.
     *
     * @param string $newQueryTaskName
     * @throws InvalidArgumentException
     * @return void
     */
    public function setQueryKey(
        string $newQueryTaskName
    ): void {
        if (strlen($newQueryTaskName) == 0) {
            throw new InvalidArgumentException("query key cannot be empty");
        }
        
        $tableName = $this->getQueryBuilderTableName();
        $this->queryTaskName = "query:" . $newQueryTaskName . "|" . $tableName;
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
        $this->callbackArguments = $newCallbackArguments;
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
            if (
                $this->queryTaskName === ""
                || $this->queryTaskName === "anonymous.v0"
            ) {
                throw new LogicException(
                    "Cannot generate a consistent cache hash for an anonymous query callback. " .
                    "Assign a query key using setQueryKey()."
                );
            }

            $queryIdentity = [
                "type" => "closure",
                "query_key" => $this->queryTaskName
                "callback_arguments" => $this->normalizeCacheValue(
                    $this->callbackArguments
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

            // @NOTE: `toRawSql()` was added in Laravel v10.15.x+
            $sql = $this->queryBuilder->toRawSql();

            $queryIdentity = [
                "type" => "query",
                "sql" => isset($sql) ? $sql : $queryBuilder->getQuery()->toSql(),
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
     * Generates a stable/ consistent cache key.
     *
     * Example:
     *
     * 'query:7d5e... (64 hexadecimal characters)'
     *
     * @return string
     */
    public function getQueryCacheKey(): string {
        $queryBuilder = $this->queryBuilder;

        if ($queryBuilder instanceof Closure) {
            return $this->getQueryKey();
        }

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
     * @param string $idempotencyScope
     * @throws InvalidArgumentException
     * @throws LogicException
     * @return void
     */
    public function setIdempotencyKey(
        string $idempotencyKey,
        string $idempotencyScope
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
         * Validate the idempotency scope.
         */
        if (trim($idempotencyScope) === "") {
            throw new InvalidArgumentException(
                "Idempotency scope cannot be empty"
            );
        }
    
        /**
         * Retrieve the optional idempotency table name.
         */
        $tableName = QueryConfig::get(
            "groquel.tasks.idempotencyKeysTableName"
        );
    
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
    
        $this->idempotencyScope = $idempotencyScope;
    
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
     * Returns the configured idempotency scope.
     *
     * @return string|null
     */
    public function getIdempotencyScope(): ?string
    {
        return $this->idempotencyScope;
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
            return $queryBuilder(
                ...$this->callbackArguments
            );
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

?>
