<?php

namespace Groquel\Laravel\QueryHandlerSupport;

use \RuntimeException;
use \SplObjectStorage;

use Groquel\Laravel\QueryHandlers\StorageQueryTaskHandler;
use Groquel\Laravel\QueryHandlers\Contracts\StorageQueryTask;

/**
 * @HINT:
 * This is a storage query task manager for all data access
 * and storage needs of a data repository.
 *
 * @INFO:
 * Implements the Chain of Responsibility orchestration
 * for StorageQueryTaskHandler instances.
 */
final class StorageQueryTaskHandlersManager {
    /**
     * Root handler in the chain.
     *
     * @var StorageQueryTaskHandler
     */
    private StorageQueryTaskHandler $rootTaskHandler;

    /**
     * Constructs the storage query handler chain.
     *
     * Handlers are chained in the order supplied.
     *
     * Null entries are intentionally skipped.
     *
     * @param array $storageQueryHandlers
     * @throws RuntimeException
     */
    public function __construct(
        $storageQueryHandlers = []
    ) {
        if (!is_array($storageQueryHandlers)) {
            throw new RuntimeException(
                "Cannot proceed: storage query task handlers must be given as an array"
            );
        }
        /**
         * Filter out null handlers.
         *
         * PHP does not have JavaScript's undefined value,
         * so null is the equivalent omission marker.
         */
        $queryTaskHandlers = array_values(
            array_filter(
                $storageQueryHandlers,
                static fn ($handler): bool => $handler !== null
            )
        );

        $totalCount = count($queryTaskHandlers);

        /**
         * At least one handler is required.
         */
        if ($totalCount === 0) {
            throw new RuntimeException(
                "Cannot proceed: No storage query task handlers found"
            );
        }

        /**
         * Validate handler instances and detect duplicates.
         *
         * SplObjectStorage compares object identity rather
         * than comparing object properties.
         */
        $registeredHandlers = new SplObjectStorage();

        foreach ($queryTaskHandlers as $index => $handler) {

            if (!($handler instanceof StorageQueryTaskHandler)) {
                throw new RuntimeException(
                    "Cannot proceed: storage query task handler at position " .
                    $index .
                    " is not a handler"
                );
            }

            if ($registeredHandlers->contains($handler)) {
                throw new RuntimeException(
                    "Cannot proceed: the same storage query task handler was given more than once"
                );
            }

            $registeredHandlers->attach($handler);
        }

        /**
         * Link handlers in the exact order supplied.
         *
         * Example:
         *
         * [Cache, View, Database]
         *
         * Cache -> View -> Database
         */
        for (
            $count = 0;
            $count + 1 < $totalCount;
            $count++
        ) {
            $previousQueryTaskHandler = $queryTaskHandlers[$count];

            $nextQueryTaskHandler = $queryTaskHandlers[$count + 1];

            $previousQueryTaskHandler->setNextHandler(
                $nextQueryTaskHandler
            );
        }

        /**
         * Ensure the final handler terminates this chain.
         *
         * This prevents a handler that previously belonged
         * to another chain from retaining a stale next handler.
         */
        $queryTaskHandlers[$totalCount - 1]->setNextHandler(null);

        /**
         * Set the root handler.
         */
        $this->rootTaskHandler = $queryTaskHandlers[0];
    }

    /**
     * Executes a storage query task.
     *
     * Delegates execution to the root handler.
     *
     * @param StorageQueryTask $queryTask
     * @return mixed
     */
    public function execute(
        StorageQueryTask $queryTask
    ): mixed {
        return $this->rootTaskHandler->handle(
            $queryTask
        );
    }

    /**
     * Places a new handler in front of the existing chain.
     *
     * The former root becomes the next handler of the
     * newly supplied root handler.
     *
     * @param mixed $newRootTaskHandler
     * @throws RuntimeException
     * @return void
     */
    public function swapRootHandler(
        $newRootTaskHandler
    ): void {

        /**
         * Validate the supplied handler.
         */
        if (
            !($newRootTaskHandler instanceof StorageQueryTaskHandler)
        ) {
            throw new RuntimeException(
                "Cannot proceed: root handler not swappable as object provided isn't a handler"
            );
        }

        /**
         * Prevent circular references.
         *
         * A handler already in the current chain cannot
         * become the new root.
         */
        if ($this->hasHandler($newRootTaskHandler)) {
            throw new RuntimeException(
                "Cannot proceed: root handler not swappable as the handler provided is already in the chain"
            );
        }

        /**
         * Preserve the former root.
         */
        $formerRootTaskHandler = $this->rootTaskHandler;

        /**
         * Prepend the new handler.
         *
         * NewRoot -> FormerRoot -> ExistingChain
         */
        $newRootTaskHandler->setNextHandler(
            $formerRootTaskHandler
        );

        /**
         * Update the root reference.
         */
        $this->rootTaskHandler = $newRootTaskHandler;
    }

    /**
     * Determines whether a handler exists anywhere
     * in the current chain.
     *
     *
     * @param StorageQueryTaskHandler $handler
     * @return bool
     */
    private function hasHandler(
        StorageQueryTaskHandler $handler
    ): bool {

        $current = $this->rootTaskHandler;

        /**
         * Protect traversal against accidental circular
         * references introduced outside this manager.
         */
        $visited = new SplObjectStorage();

        while ($current !== null) {

            if ($current === $handler) {
                return true;
            }

            if ($visited->contains($current)) {
                break;
            }

            $visited->attach($current);

            $current = $current->getNextHandler();
        }

        return false;
    }
}

?>
