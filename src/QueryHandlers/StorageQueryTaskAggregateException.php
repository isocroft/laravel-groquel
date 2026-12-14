<?php

namespace Groquel\Laravel\QueryHandlers;

use \RuntimeException;
use \Throwable;

/**
 * Preserves both the alternate-processing failure and the original
 * skip-processing failure.
 */
class StorageQueryTaskAggregateException extends RuntimeException
{
    /**
     * @var array<int, Throwable>
     */
    private array $errors;

    public function __construct(
        Throwable $alternateError,
        Throwable $processingError
    ) {
        $this->errors = [$alternateError, $processingError];

        $alternateMessage = $alternateError->getMessage();

        parent::__construct(
            "alternateProcessing() failed: " . $alternateMessage,
            0,
            $processingError
        );
    }

    /**
     * Returns the errors that were aggregated.
     *
     * @return array<int, Throwable>
     */
    public function getErrors(): array
    {
        return $this->errors;
    }
}
