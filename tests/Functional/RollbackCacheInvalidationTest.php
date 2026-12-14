<?php

namespace Groquel\Laravel\Tests\Functional;

use RuntimeException;

use Groquel\Laravel\Events\QueryTransactionRolledBack;
use Groquel\Laravel\QueryHandlers\CacheQueryTaskHandler;
use Groquel\Laravel\QueryHandlers\DatabaseQueryTaskHandler;
use Groquel\Laravel\QueryHandlerSupport\StorageQueryTaskHandlersManager;
use Groquel\Laravel\QueryHandlerSupport\TransactionCacheJournal;
use Groquel\Laravel\QueryHandlerTasks\EloquentQueryBuilderTask;
use Groquel\Laravel\QueryRepository\FluentSQLQueryBuilderExecutor;
use Groquel\Laravel\Tests\Support\InteractsWithLaravelServices;
use Groquel\Laravel\Tests\Support\Post;
use Groquel\Laravel\Tests\Support\PostRepository;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @INFO: Reads cached from uncommitted data are forgotten when the transaction rolls back.
 */
#[CoversClass(TransactionCacheJournal::class)]
#[CoversClass(FluentSQLQueryBuilderExecutor::class)]
#[CoversClass(QueryTransactionRolledBack::class)]
final class RollbackCacheInvalidationTest extends TestCase
{
    use InteractsWithLaravelServices;

    private PostRepository $posts;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bootLaravelServices();
        $this->createPostsTable();

        Post::query()->create(['title' => 'A', 'status' => 'published']);

        $this->posts = new PostRepository(
            [new CacheQueryTaskHandler('cache: skip'), new DatabaseQueryTaskHandler('database: skip')],
            new Post()
        );
    }

    protected function tearDown(): void
    {
        $this->releaseLaravelServices();

        parent::tearDown();
    }

    /**
     * Batch: publish every draft, count published posts (cached inside the
     * transaction), then fail.
     */
    private function runFailingBatch(): void
    {
        Post::query()->create(['title' => 'B', 'status' => 'draft']);

        $this->posts->modify(['status' => 'published'], fn ($query) => $query->where('status', 'draft'));
        $this->posts->countWhere(fn ($query) => $query->where('status', 'published'))->setQueryKey('published.count');
        $this->posts->modify(['title' => null], fn ($query) => $query->whereKey(1));   // NOT NULL → fails

        $this->posts->runAll();
    }

    private function publishedCount(): int
    {
        $this->posts->countWhere(fn ($query) => $query->where('status', 'published'))->setQueryKey('published.count');

        return $this->posts->runAll()['published.count'];
    }

    #[Test]
    public function a_rolled_back_batch_forgets_its_cached_reads_and_still_throws(): void
    {
        $events = [];
        $this->posts->onTransactionRollback(function (QueryTransactionRolledBack $event) use (&$events) {
            $events[] = $event;
        });

        try {
            $this->runFailingBatch();
            $this->fail('The batch should have failed');
        } catch (\Throwable $error) {
            $this->assertStringContainsString('NOT NULL', $error->getMessage(), 'the caller gets the original error');
        }

        $this->assertSame(1, $this->publishedCount(), 'not the rolled-back 2');

        $this->assertCount(1, $events);
        $this->assertCount(1, $events[0]->invalidatedCacheKeys);
        $this->assertContains('published.count', $events[0]->queryKeys);
        $this->assertSame($error, $events[0]->reason);
    }

    #[Test]
    public function it_works_without_a_connection_event_dispatcher(): void
    {
        DB::connection()->unsetEventDispatcher();

        try {
            $this->runFailingBatch();
        } catch (\Throwable $expected) {
        }

        $this->assertSame(1, $this->publishedCount());
    }

    #[Test]
    public function the_laravel_event_is_dispatched(): void
    {
        $dispatched = [];
        $this->app['events']->listen(QueryTransactionRolledBack::class, function ($event) use (&$dispatched) {
            $dispatched[] = $event;
        });

        try {
            $this->runFailingBatch();
        } catch (\Throwable $expected) {
        }

        $this->assertCount(1, $dispatched);
    }

    #[Test]
    public function rollbacks_of_any_db_transaction_are_detected_through_connection_events(): void
    {
        $chain = new StorageQueryTaskHandlersManager([new CacheQueryTaskHandler('c'), new DatabaseQueryTaskHandler('d')]);
        $count = fn () => $chain->execute(new EloquentQueryBuilderTask(Post::query(), 'count'));

        try {
            DB::transaction(function () use ($chain, $count) {
                $chain->execute(new EloquentQueryBuilderTask(Post::query(), 'insert', [['title' => 'Uncommitted']]));
                $this->assertSame(2, $count());
                $this->assertCount(1, TransactionCacheJournal::pendingKeys(DB::getDefaultConnection()));

                throw new RuntimeException('roll back');
            });
        } catch (RuntimeException $expected) {
        }

        $this->assertSame([], TransactionCacheJournal::pendingKeys(DB::getDefaultConnection()));
        $this->assertSame(1, $count());
    }

    #[Test]
    public function committed_transactions_keep_their_cached_reads(): void
    {
        $chain = new StorageQueryTaskHandlersManager([new CacheQueryTaskHandler('c'), new DatabaseQueryTaskHandler('d')]);
        $task = fn () => new EloquentQueryBuilderTask(Post::query(), 'count');

        DB::transaction(fn () => $chain->execute($task()));

        $this->assertSame([], TransactionCacheJournal::pendingKeys(DB::getDefaultConnection()));

        DB::table('posts')->insert(['title' => 'Behind Groquel\'s back']);
        $this->assertSame(1, $chain->execute($task()), 'still served from cache');
    }

    #[Test]
    public function a_rolled_back_savepoint_only_forgets_its_own_reads(): void
    {
        $chain = new StorageQueryTaskHandlersManager([new CacheQueryTaskHandler('c'), new DatabaseQueryTaskHandler('d')]);

        DB::transaction(function () use ($chain) {
            $chain->execute(new EloquentQueryBuilderTask(Post::query(), 'count'));

            try {
                DB::transaction(function () use ($chain) {
                    $chain->execute(new EloquentQueryBuilderTask(Post::query()->where('id', 1), 'get'));
                    throw new RuntimeException('inner');
                });
            } catch (RuntimeException $expected) {
            }

            $this->assertCount(1, TransactionCacheJournal::pendingKeys(DB::getDefaultConnection()));
        });

        $this->assertSame([], TransactionCacheJournal::pendingKeys(DB::getDefaultConnection()));
        $this->assertNotSame([], array_filter(
            array_keys((fn () => $this->storage)->call(Cache::store()->getStore())),
            fn (string $key) => str_contains($key, '|posts@v')
        ), 'the outer read stays cached');
    }
}
