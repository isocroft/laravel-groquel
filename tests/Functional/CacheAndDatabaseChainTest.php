<?php

namespace Groquel\Laravel\Tests\Functional;

use Exception;
use RuntimeException;

use Groquel\Laravel\QueryHandlers\CacheQueryTaskHandler;
use Groquel\Laravel\QueryHandlers\DatabaseQueryTaskHandler;
use Groquel\Laravel\QueryHandlerSupport\StorageQueryTaskHandlersManager;
use Groquel\Laravel\QueryHandlerTasks\EloquentQueryBuilderTask;
use Groquel\Laravel\Tests\Support\InteractsWithLaravelServices;
use Groquel\Laravel\Tests\Support\Post;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @INFO: The default [cache → database] chain against a real SQLite database and
 *        Laravel's array cache store.
 */
#[CoversClass(CacheQueryTaskHandler::class)]
#[CoversClass(DatabaseQueryTaskHandler::class)]
final class CacheAndDatabaseChainTest extends TestCase
{
    use InteractsWithLaravelServices;

    private StorageQueryTaskHandlersManager $chain;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bootLaravelServices();

        $this->createPostsTable();
        $this->runIdempotencyMigration();

        Post::query()->create(['title' => 'Hello', 'status' => 'published']);

        $this->chain = new StorageQueryTaskHandlersManager([
            new CacheQueryTaskHandler('cache: skip'),
            new DatabaseQueryTaskHandler('database: skip'),
        ]);
    }

    protected function tearDown(): void
    {
        $this->releaseLaravelServices();

        parent::tearDown();
    }

    private function readTitles(): array
    {
        $task = new EloquentQueryBuilderTask(Post::query()->where('status', 'published'), 'pluck', ['title']);

        return $this->chain->execute($task)->all();
    }

    #[Test]
    public function a_read_is_cached_and_then_served_from_the_cache(): void
    {
        $this->assertSame(['Hello'], $this->readTitles());

        /* @HINT: bypass Groquel; a cache hit must not see this row. */
        DB::table('posts')->insert(['title' => 'Sneaky', 'status' => 'published']);

        $this->assertSame(['Hello'], $this->readTitles());
    }

    #[Test]
    public function a_write_through_the_chain_invalidates_cached_reads_of_that_table(): void
    {
        $this->readTitles();

        $update = new EloquentQueryBuilderTask(
            Post::query()->where('title', 'Hello'),
            'update',
            [['title' => 'Hello, again']]
        );

        $this->assertSame(1, $this->chain->execute($update));
        $this->assertSame(['Hello, again'], $this->readTitles());
    }

    #[Test]
    public function locking_reads_always_hit_the_database(): void
    {
        $locked = fn () => new EloquentQueryBuilderTask(Post::query()->lockForUpdate(), 'count');

        $this->assertSame(1, $this->chain->execute($locked()));
        DB::table('posts')->insert(['title' => 'Another']);
        $this->assertSame(2, $this->chain->execute($locked()));
    }

    #[Test]
    public function a_failed_cache_write_does_not_lose_the_database_result(): void
    {
        $task = new EloquentQueryBuilderTask(Post::query(), 'get');

        /* @HINT: objects with closures can't be serialized → `Cache::put()` throws inside finalizeProcessing(). */
        Post::retrieved(function (Post $post): void {
            $post->setAttribute('unserializable', fn () => null);
        });

        /* @HINT: the handler reports the failure with error_log(); keep the test output clean. */
        $previousLog = ini_set('error_log', '/dev/null');

        try {
            $result = $this->chain->execute($task);
        } finally {
            ini_set('error_log', $previousLog === false ? '' : $previousLog);
        }

        $this->assertCount(1, $result);
    }

    #[Test]
    public function an_idempotent_write_is_applied_once_and_replayed_afterwards(): void
    {
        $request = Request::create(
            uri: 'https://example.com/api/v1/posts/increment/read', // Sets fullUrl()
            method: 'POST',             // Sets method() / getMethod()
            parameters: [],             // Query or form params (optional)
            cookies: [],
            files: [],
            server: ['CONTENT_TYPE' => 'application/json'],  // Recommended if passing JSON content
            content: json_encode(['count' => 1])             // Sets getContent()
        );
        
        $request->attributes->set('mscope', 'api.posts');
        
        $this->app->instance('request', $request);

        $runIncrement = function (): mixed {
            $task = new EloquentQueryBuilderTask(Post::query()->where('id', 1), 'increment', ['reads_count']);
            $task->setIdempotencyKey('4b1c6c0e-retry-me');

            return DB::transaction(fn () => $this->chain->execute($task));
        };

        $first = $runIncrement();
        $replay = $runIncrement();

        $this->assertSame(1, $first);
        $this->assertSame(1, $replay, 'the stored response is replayed');
        $this->assertSame(1, (int) Post::query()->find(1)->reads_count, 'the write ran exactly once');
    }

    #[Test]
    public function an_idempotency_key_cannot_be_reused_for_a_different_payload(): void
    {
        $request = Request::create(
            uri: 'https://example.com/api/v1/posts/1/update', // Sets fullUrl()
            method: 'PUT',             // Sets method() / getMethod()
            parameters: [],             // Query or form params (optional)
            cookies: [],
            files: [],
            server: ['CONTENT_TYPE' => 'application/json'],  // Recommended if passing JSON content
            content: json_encode(['title' => '*'])             // Sets getContent()
        );
        
        $request->attributes->set('mscope', 'api.posts.update');
        
        $this->app->instance('request', $request);

        $update = function (string $title): mixed {
            $task = new EloquentQueryBuilderTask(Post::query()->where('id', 1), 'update', [['title' => $title]]);
            $task->setIdempotencyKey('same-key');

            return DB::transaction(fn () => $this->chain->execute($task));
        };

        $update('One');

        try {
            $update('Two');
            $this->fail('Expected the key reuse to be rejected');
        } catch (Exception $error) {
            /* @NOTE: the database handler wraps its errors as "Database query task='…' failed" with the cause attached. */
            $this->assertInstanceOf(RuntimeException::class, $error->getPrevious());
            $this->assertStringContainsString('different request payload', $error->getPrevious()->getMessage());
        }

        $this->assertSame('One', Post::query()->find(1)->title);
    }

    #[Test]
    public function idempotent_writes_require_a_transaction(): void
    {
        $request = Request::create(
            uri: 'https://example.com/api/v1/posts/delete', // Sets fullUrl()
            method: 'DELETE',             // Sets method() / getMethod()
            parameters: [],             // Query or form params (optional)
            cookies: [],
            files: [],
            server: ['CONTENT_TYPE' => 'application/json'],  // Recommended if passing JSON content
            content: json_encode(['id' => 1])             // Sets getContent()
        );
        
        $request->attributes->set('mscope', 'api.posts.delete');
        
        $this->app->instance('request', $request);

        $task = new EloquentQueryBuilderTask(Post::query()->where('id', 1), 'delete');
        $task->setIdempotencyKey('no-transaction');

        $this->expectExceptionMessage('externally managed database transaction');

        $this->chain->execute($task);
    }

    #[Test]
    public function if_unmodified_since_rejects_a_stale_write_with_the_412_message(): void
    {
        Post::query()->whereKey(1)->update(['updated_at' => '2026-12-13 12:00:00']);

        $task = new EloquentQueryBuilderTask(Post::query()->where('id', 1), 'update', [['title' => 'Late']]);
        $task->storeUnmodifiedSince('Sun, 13 Dec 2026 11:00:00 GMT');

        try {
            $this->chain->execute($task);
            $this->fail('Expected a precondition failure');
        } catch (RuntimeException $error) {
            $this->assertSame(DatabaseQueryTaskHandler::PRECONDITION_FAILED_MESSAGE, $error->getMessage());
        }

        $this->assertSame('Hello', Post::query()->find(1)->title);
    }

    #[Test]
    public function if_unmodified_since_allows_a_fresh_write(): void
    {
        Post::query()->whereKey(1)->update(['updated_at' => '2026-12-13 10:00:00']);

        $task = new EloquentQueryBuilderTask(Post::query()->where('id', 1), 'update', [['title' => 'On time']]);
        $task->storeUnmodifiedSince('Sun, 13 Dec 2026 11:00:00 GMT');

        $this->assertSame(1, $this->chain->execute($task));
    }

    #[Test]
    public function the_table_version_counter_lives_in_the_cache(): void
    {
        $this->readTitles();

        $this->chain->execute(new EloquentQueryBuilderTask(Post::query(), 'insert', [['title' => 'New']]));

        $this->assertSame(1, (int) Cache::get('groquel:table-version:default:posts'));
    }
}
