<?php

namespace Groquel\Laravel\Tests\Unit;

use RuntimeException;
use stdClass;

use Groquel\Laravel\QueryHandlers\StorageQueryTaskAggregateException;
use Groquel\Laravel\QueryHandlers\StorageQueryTaskHandler;
use Groquel\Laravel\QueryHandlerSupport\StorageQueryTaskHandlersManager;
use Groquel\Laravel\QueryHandlerTasks\EloquentQueryBuilderTask;
use Groquel\Laravel\Tests\Support\RecordingQueryTaskHandler;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @INFO: Chain-of-responsibility behaviour of the manager and the base handler,
 *        observed through RecordingQueryTaskHandler's journal.
 */
#[CoversClass(StorageQueryTaskHandlersManager::class)]
#[CoversClass(StorageQueryTaskHandler::class)]
#[CoversClass(StorageQueryTaskAggregateException::class)]
final class StorageQueryTaskHandlerChainTest extends TestCase
{
    /** @var array<string> */
    private array $journal = [];

    private function task(): EloquentQueryBuilderTask
    {
        return new EloquentQueryBuilderTask(fn () => 'unused');
    }

    private function handler(string $name, mixed $answer = RecordingQueryTaskHandler::SKIP, ...$rest): RecordingQueryTaskHandler
    {
        return new RecordingQueryTaskHandler($name, $this->journal, $answer, ...$rest);
    }

    #[Test]
    public function a_manager_can_be_built_and_terminates_the_chain(): void
    {
        $manager = new StorageQueryTaskHandlersManager([$this->handler('only', 'value')]);

        $this->assertSame('value', $manager->execute($this->task()));
    }

    #[Test]
    public function a_skipped_handler_delegates_and_then_finalizes_with_the_downstream_result(): void
    {
        $manager = new StorageQueryTaskHandlersManager([
            $this->handler('cache'),
            $this->handler('view'),
            $this->handler('database', ['id' => 7]),
        ]);

        $this->assertSame(['id' => 7], $manager->execute($this->task()));
        $this->assertSame([
            'cache:begin',
            'view:begin',
            'database:begin',
            'database:finalize({"id":7})',
            'view:finalize({"id":7})',
            'cache:finalize({"id":7})',
        ], $this->journal);
    }

    #[Test]
    public function null_entries_are_ignored(): void
    {
        $manager = new StorageQueryTaskHandlersManager([null, $this->handler('database', 1), null]);

        $this->assertSame(1, $manager->execute($this->task()));
    }

    #[Test]
    public function the_last_handler_falls_back_to_alternate_processing(): void
    {
        $manager = new StorageQueryTaskHandlersManager([
            $this->handler('cache'),
            $this->handler('database', RecordingQueryTaskHandler::SKIP, fn () => 'fallback'),
        ]);

        $this->assertSame('fallback', $manager->execute($this->task()));
        $this->assertContains('database:alternate', $this->journal);
        $this->assertNotContains('cache:alternate', $this->journal, 'downstream errors must not trigger upstream alternates');
    }

    #[Test]
    public function a_failing_alternate_keeps_both_errors(): void
    {
        $manager = new StorageQueryTaskHandlersManager([$this->handler('database')]);

        try {
            $manager->execute($this->task());
            $this->fail('Expected an aggregate exception');
        } catch (StorageQueryTaskAggregateException $error) {
            $this->assertSame('database: skip', $error->getPrevious()->getMessage());
            $this->assertSame('database has no alternative', $error->getErrors()[0]->getMessage());
            $this->assertCount(2, $error->getErrors());
        }
    }

    #[Test]
    public function a_real_downstream_error_propagates_unchanged(): void
    {
        $boom = new RuntimeException('connection refused');
        $manager = new StorageQueryTaskHandlersManager([
            $this->handler('cache'),
            $this->handler('database', $boom),
        ]);

        try {
            $manager->execute($this->task());
            $this->fail('Expected the database error');
        } catch (RuntimeException $error) {
            $this->assertSame($boom, $error);
        }

        $this->assertContains('cache:error(connection refused)', $this->journal);
    }

    #[Test]
    public function a_handler_that_refuses_migration_is_simply_bypassed(): void
    {
        $manager = new StorageQueryTaskHandlersManager([
            $this->handler('picky', 'never', null, true),
            $this->handler('database', 'ok'),
        ]);

        $this->assertSame('ok', $manager->execute($this->task()));
        $this->assertSame(['picky:refuse', 'database:begin', 'database:finalize("ok")'], $this->journal);
    }

    #[Test]
    public function swap_root_handler_prepends_a_handler(): void
    {
        $manager = new StorageQueryTaskHandlersManager([$this->handler('database', 'db')]);

        $manager->swapRootHandler($this->handler('cache', 'cached'));

        $this->assertSame('cached', $manager->execute($this->task()));
        $this->assertNotContains('database:begin', $this->journal);
    }

    #[Test]
    public function a_handler_already_in_the_chain_cannot_become_the_root(): void
    {
        $database = $this->handler('database', 'db');
        $manager = new StorageQueryTaskHandlersManager([$this->handler('cache'), $database]);

        $this->expectExceptionMessage('already in the chain');

        $manager->swapRootHandler($database);
    }

    #[Test]
    public function invalid_handler_lists_are_rejected(): void
    {
        $database = $this->handler('database', 1);

        foreach ([
            'No storage query task handlers found' => [],
            'is not a handler' => [new stdClass()],
            'given more than once' => [$database, $database],
        ] as $message => $handlers) {
            try {
                new StorageQueryTaskHandlersManager($handlers);
                $this->fail('Expected: ' . $message);
            } catch (RuntimeException $error) {
                $this->assertStringContainsString($message, $error->getMessage());
            }
        }
    }

    #[Test]
    public function a_handler_cannot_be_its_own_next_handler(): void
    {
        $handler = $this->handler('loop');

        $this->expectException(RuntimeException::class);

        $handler->setNextHandler($handler);
    }
}
