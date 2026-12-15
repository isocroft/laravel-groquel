<?php

namespace Groquel\Laravel\QueryHandlers\Contracts;

interface StorageQueryTask
{
    public function getQueryKey(): string;

    public function setQueryKey(string $newQueryTaskName): void;

    // @HINT: Lets the executor tell a user-chosen key apart from the "anonymous.v0" default.
    public function hasExplicitQueryKey(): bool;

    public function getIdempotencyKey(): ?string;

    public function getIdempotencyTableName(): ?string;

    public function setIdempotencyKey(string $idempotencyKey): void;

    public function isExecuted(): bool;

    public function isRead(): bool;

    public function isWrite(): bool;

    // @HINT: "is a read" and "may be cached" are different questions (locking reads, raw SQL, anonymous closures).
    public function isCacheable(): bool;

    public function getQueryCacheKey(): string;

    public function setAsCompletelyExecuted(): void;

    public function getQueryTaskResult(): mixed;
}
