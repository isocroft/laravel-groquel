<?php

namespace Groquel\Laravel\QueryHandlers\Contracts;

interface StorageQueryTask {
  public function getQueryKey (): string;
  public function setQueryKey (string $newQueryTaskName): void;
  public function getIdempotencyKey(): string|null;
  public function getIdempotencyScope(): string|null;
  public function getIdempotencyTableName(): string|null;
  public function setIdempotencyKey(string $idempotencyKey, string $idempotencyScope): void;
  public function isExecuted (): bool;
  public function isRead(): bool;
  public function isWrite(): bool;
  public function getQueryCacheKey(): string; 
  public function setAsCompletelyExecuted (): void;
  public function getQueryTaskResult (): mixed;
}

?>
