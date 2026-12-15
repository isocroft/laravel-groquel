<?php

namespace Groquel\Laravel\Tests\Support;

use Closure;
use RuntimeException;
use Throwable;

use Groquel\Laravel\QueryHandlers\Contracts\StorageQueryTask;
use Groquel\Laravel\QueryHandlers\StorageQueryTaskHandler;

/**
 * @INFO: Configurable handler used to observe the chain-of-responsibility flow.
 *
 * Every hook call is appended to the shared `$journal`, e.g. "cache:begin".
 */
final class RecordingQueryTaskHandler extends StorageQueryTaskHandler
{
    public const SKIP = '__skip__';

    /**
     * @param string $name                 label used in the journal
     * @param array<string> $journal       shared, by reference
     * @param mixed $answer                value to return, self::SKIP, or a Throwable to throw
     * @param Closure|null $alternate      result of alternateProcessing() (throws when null)
     * @param bool $refuseMigration        skip in migrateQueryTask()
     */
    public function __construct(
        private readonly string $name,
        private array &$journal,
        private readonly mixed $answer = self::SKIP,
        private readonly ?Closure $alternate = null,
        private readonly bool $refuseMigration = false
    ) {
        parent::__construct($name . ': skip');
    }

    protected function migrateQueryTask(StorageQueryTask $queryTask): StorageQueryTask
    {
        if ($this->refuseMigration) {
            $this->journal[] = $this->name . ':refuse';
            $this->skipHandlerProcessing();
        }

        return $queryTask;
    }

    protected function beginProcessing(StorageQueryTask $queryTask): mixed
    {
        $this->journal[] = $this->name . ':begin';

        if ($this->answer === self::SKIP) {
            $this->skipHandlerProcessing();
        }

        if ($this->answer instanceof Throwable) {
            throw $this->answer;
        }

        return $this->answer;
    }

    protected function finalizeProcessing(StorageQueryTask $queryTask, mixed $result): void
    {
        $this->journal[] = $this->name . ':finalize(' . json_encode($result) . ')';
    }

    protected function finalizeProcessingWithError(StorageQueryTask $queryTask, Throwable $error): void
    {
        $this->journal[] = $this->name . ':error(' . $error->getMessage() . ')';
    }

    protected function alternateProcessing(StorageQueryTask $queryTask): mixed
    {
        $this->journal[] = $this->name . ':alternate';

        if ($this->alternate === null) {
            throw new RuntimeException($this->name . ' has no alternative');
        }

        return ($this->alternate)();
    }
}
