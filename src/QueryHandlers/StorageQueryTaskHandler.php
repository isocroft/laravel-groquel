<?php

/*
 * @SMELL: This file used to start with a blank line before `<?php`.
 *         PHP sends that newline as output and then dies with
 *         "Namespace declaration statement has to be the very first statement".
 * @HINT:  Nothing (not even whitespace) may come before `<?php`.
 */

namespace Groquel\Laravel\QueryHandlers;

use \ErrorException;
use \RuntimeException;
use \Throwable;

use Groquel\Laravel\QueryHandlers\Contracts\StorageQueryTask;

/**
 * @NOTE: This base class brings together all common query-handler logic.
 *
 * @INFO:
 * Implements the Chain of Responsibility design pattern
 * for storage query tasks.
 */
abstract class StorageQueryTaskHandler
{
    /**
     * Default skip-handler signal.
     *
     * @var string
     */
    private const DEFAULT_SKIP_HANDLER_MESSAGE =
        "StorageQueryTaskHandler: skip handler processing";

    /**
     * Skip-handler error message.
     *
     * @var string
     */
    private string $message;

    /**
     * Next handler in the chain.
     *
     * @var StorageQueryTaskHandler|null
     */
    private ?StorageQueryTaskHandler $nextHandler = null;

    /**
     * Controls whether a successful result is retained
     * when finalizeProcessing() throws.
     *
     * false: Discard the result and propagate the error.
     * true:  Preserve the result and record the error.
     *
     * @var bool
     */
    protected bool $keepResultOnFinalizeError = false;

    /**
     * @param string $skipHandlerErrorMessage
     */
    public function __construct(
        string $skipHandlerErrorMessage = ""
    ) {
        $this->message = $skipHandlerErrorMessage
            ?: self::DEFAULT_SKIP_HANDLER_MESSAGE;

        $this->nextHandler = null;
    }

    /**
     * Detaches the remaining handler chain.
     *
     * @return void
     */
    final public function unsetNextHandler(): void
    {
        $visited = new \SplObjectStorage();

        $this->detachNextHandlers($visited);
    }

    /**
     * Returns the next handler in the chain.
     *
     * @internal only for use within the Groquel\Laravel\ root namespace.
     * @return StorageQueryTaskHandler|null
     */
    final public function getNextHandler(): ?StorageQueryTaskHandler {
        return $this->nextHandler;
    }

    /**
     * Safely detaches handlers without recursively visiting
     * the same handler more than once.
     *
     * @param \SplObjectStorage $visited
     * @return void
     */
    private function detachNextHandlers(
        \SplObjectStorage $visited
    ): void {
        if ($visited->contains($this)) {
            return;
        }

        $visited->attach($this);

        $nextHandler = $this->nextHandler;

        $this->nextHandler = null;

        if ($nextHandler !== null) {
            $nextHandler->detachNextHandlers($visited);
        }
    }

    /**
     * Destructor.
     *
     * @return void
     */
    public function __destruct()
    {
        $this->unsetNextHandler();
        $this->message = "";
    }

    /**
     * Registers the next handler.
     *
     * @param StorageQueryTaskHandler $handler
     * @return void
     */
    final public function setNextHandler(
        ?StorageQueryTaskHandler $handler
    ): void {
      if ($handler === $this) {
        throw new RuntimeException(
            "Cannot set next handler as a handler cannot be its own next handler"
        );
      }

      /**
       *
       * @HINT:  The parameter is already typed `?StorageQueryTaskHandler`, so PHP has
       *         validated the type for us: `null` means "end of chain".
       */
      $this->nextHandler = $handler;
    }

    /**
     * Processes the query task.
     *
     * @throws Throwable
     *
     * @param StorageQueryTask $queryTask
     * @return mixed
     */
    abstract protected function beginProcessing(
        StorageQueryTask $queryTask
    ): mixed;

    /**
     * Finalizes a successful processing operation.
     *
     * @throws Throwable
     *
     * @param StorageQueryTask $queryTask
     * @param mixed $result
     * @return void
     */
    abstract protected function finalizeProcessing(
        StorageQueryTask $queryTask,
        mixed $result
    ): void;

    /**
     * Finalizes a failed processing operation.
     *
     * Handler contract:
     *
     * - This hook observes a failure: log it, record metrics, clean up.
     *   `handle()` re-throws the original error (or runs alternateProcessing())
     *   after it returns.
     * - `$error` is one of: this handler's own error from beginProcessing(),
     *   the skip signal when this handler skipped and no handler after it
     *   could answer, an error from a handler further down the chain, or a
     *   RuntimeException("finalizeProcessing() failed …") wrapping a failed
     *   `finalizeProcessing()` when `$keepResultOnFinalizeError` is true.
     *
     * @NOTE: Throwing from this hook REPLACES the original error and SKIPS
     *        `alternateProcessing()` for this handler: the exception leaves
     *        `handle()` immediately. Only throw here when you mean to stop the
     *        fallback, and pass `$error` as the new exception's `$previous` so
     *        the cause is not lost.
     *
     * @param StorageQueryTask $queryTask
     * @param Throwable $error
     * @return void
     */
    abstract protected function finalizeProcessingWithError(
        StorageQueryTask $queryTask,
        Throwable $error
    ): void;

    /**
     * Performs an alternative processing operation.
     *
     * @throws Throwable
     *
     * @param StorageQueryTask $queryTask
     * @return mixed
     */
    abstract protected function alternateProcessing(
        StorageQueryTask $queryTask
    ): mixed;

    /**
     * Signals that this handler should be skipped.
     *
     * If there is no next handler, the supplied error is
     * propagated. Otherwise, a skip signal is thrown.
     *
     * @param Throwable|null $error
     * @throws Throwable
     * @return never
     */
    final protected function skipHandlerProcessing(
        ?Throwable $error = null
    ): never {
        /* @HINT: `never` (PHP 8.1+) tells PHP & PHPStan that callers such as
                  `migrateQueryTask()` don't need a `return` after this call. */
        if ($this->nextHandler === null) {
            throw $error ?? new RuntimeException($this->message);
        }

        throw new RuntimeException($this->message);
    }

    /**
     * Signals that this handler should be skipped using
     * a custom message.
     *
     * @param string $message
     * @throws RuntimeException
     * @return void
     */
    protected function skipHandlerProcessingWithCustomMessage(
        string $message
    ): never {
        throw new RuntimeException($message);
    }

    /**
     * Migrates or transforms a query task before processing.
     *
     * Subclasses can override this method.
     *
     * @param StorageQueryTask $queryTask
     * @return StorageQueryTask
     */
    protected function migrateQueryTask(
        StorageQueryTask $queryTask
    ): StorageQueryTask {
        return $queryTask;
    }

    /**
     * Executes the query task handler.
     *
     * @param StorageQueryTask $queryTask
     * @throws Throwable
     * @return mixed
     */
    final public function handle(
        StorageQueryTask $queryTask
    ): mixed {
        $result = null;

        $processingError = null;

        $hasError = false;

        /**
         * True when the error originated from a downstream
         * handler rather than this handler.
         *
         * @var bool
         */
        $isNextHandlerError = false;

        /**
         * Migrate exactly once for this handler.
         *
         * Each handler receives the original query task
         * and independently performs its migration.
         */
        /**
         *
         * @HINT:  A handler that cannot even migrate the task is bypassed entirely:
         *         no begin/finalize/alternate hooks run for it.
         */
        try {
            $migratedQueryTask = $this->migrateQueryTask(
                $queryTask
            );
        } catch (Throwable $migrationError) {
            if (
                $migrationError->getMessage() === $this->message
                && $this->nextHandler !== null
            ) {
                return $this->nextHandler->handle($queryTask);
            }

            throw $migrationError;
        }

        /**
         * BEGIN PROCESSING
         */
        try {
            $result = $this->beginProcessing(
                $migratedQueryTask
            );
        } catch (Throwable $error) {
            $hasError = true;

            $processingError = $error;

            /**
             * Determine whether this is a skip-handler signal.
             */
            $isSkipSignal =
                $error->getMessage() === $this->message;

            /**
             * Delegate processing to the next handler.
             */
            if (
                $isSkipSignal
                && $this->nextHandler !== null
            ) {
                try {
                    /**
                     * IMPORTANT:
                     *
                     * Pass the original, unmigrated query task.
                     * The next handler performs its own migration.
                     */
                    $result = $this->nextHandler->handle(
                        $queryTask
                    );

                    $hasError = false;

                    $processingError = null;

                } catch (Throwable $nextHandlerError) {
                    $processingError = $nextHandlerError;

                    $isNextHandlerError = true;
                }
            }
        }

        /**
         * SUCCESSFUL PROCESSING
         *
         * This also executes when a downstream handler
         * successfully produces the result.
         */
        if (!$hasError) {
            try {
                $this->finalizeProcessing(
                    $migratedQueryTask,
                    $result
                );
            } catch (Throwable $finalizeError) {

                /**
                 * Default behavior:
                 * The finalize error fails the operation.
                 */
                if (
                    $this->keepResultOnFinalizeError !== true
                ) {
                    throw $finalizeError;
                }

                /**
                 * Preserve the result and record the
                 * finalization failure.
                 */
                $this->recordFinalizeError(
                    $queryTask,
                    $finalizeError
                );
            }

            return $result;
        }

        /**
         * PROCESSING ERROR
         *
         * Notify the subclass about the processing failure.
         */
        $this->finalizeProcessingWithError(
            $queryTask,
            $processingError
        );

        /**
         * ALTERNATE PROCESSING
         *
         * Only attempt alternate processing when:
         *
         * 1. The error did not originate from a downstream handler.
         * 2. The error is a skip-handler signal.
         */
        if (
            !$isNextHandlerError
            && $processingError instanceof Throwable
            && $processingError->getMessage() === $this->message
        ) {
            try {
                return $this->alternateProcessing(
                    $migratedQueryTask
                );
            } catch (Throwable $alternateError) {

                /**
                 * Preserve the original skip-processing
                 * error as the cause of the alternate error.
                 */
                throw $this->withProcessingErrorAsCause(
                    $alternateError,
                    $processingError
                );
            }
        }

        /**
         * Propagate the original processing error.
         */
        throw $processingError;
    }

    /**
     * Records a finalizeProcessing() failure without
     * discarding an already-produced result.
     *
     * If finalizeProcessingWithError() also fails,
     * the recording failure is reported as a warning.
     *
     * @param StorageQueryTask $queryTask
     * @param Throwable $finalizeError
     * @return void
     */
    private function recordFinalizeError(
        StorageQueryTask $queryTask,
        Throwable $finalizeError
    ): void {
        $finalizeFailure = new RuntimeException(
            "finalizeProcessing() failed; the result was still returned",
            0,
            $finalizeError
        );

        try {
            $this->finalizeProcessingWithError(
                $queryTask,
                $finalizeFailure
            );
        } catch (Throwable $recordingError) {

            /**
             * PHP equivalent of NodeJS `process.emitWarning()`.
             *
             * error_log() is used because it does not turn
             * the warning into a thrown application exception.
             */
            error_log(
                "Warning: finalizeProcessingWithError() failed " .
                "while recording a finalizeProcessing() error. " .
                "Cause: " . $recordingError->getMessage()
            );
        }
    }

    /**
     * Preserves the original processing error when
     * alternateProcessing() fails.
     *
     * PHP Throwable::getPrevious() cannot be modified after
     * construction. Therefore, a wrapper is necessary.
     *
     * @param Throwable $alternateError
     * @param Throwable $processingError
     * @return Throwable
     */
    private function withProcessingErrorAsCause(
        Throwable $alternateError,
        Throwable $processingError
    ): Throwable {
        return new StorageQueryTaskAggregateException(
            $alternateError,
            $processingError
        );
    }
}
