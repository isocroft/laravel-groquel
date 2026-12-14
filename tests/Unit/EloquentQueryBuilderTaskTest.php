<?php

namespace Groquel\Laravel\Tests\Unit;

use BadMethodCallException;
use InvalidArgumentException;
use LogicException;

use Groquel\Laravel\QueryHandlerTasks\EloquentQueryBuilderTask;
use Groquel\Laravel\Tests\Support\InteractsWithLaravelServices;
use Groquel\Laravel\Tests\Support\Post;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @INFO: Covers every read/write classification and query-key bugs fixed so far.
 */
#[CoversClass(EloquentQueryBuilderTask::class)]
final class EloquentQueryBuilderTaskTest extends TestCase
{
    use InteractsWithLaravelServices;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bootLaravelServices();
        $this->createPostsTable();

        Post::query()->insert([
            ['title' => 'First', 'status' => 'published'],
            ['title' => 'Second', 'status' => 'draft'],
            ['title' => 'Third', 'status' => 'published'],
        ]);
    }

    protected function tearDown(): void
    {
        $this->releaseLaravelServices();

        parent::tearDown();
    }

    #[Test]
    public function query_builder_with_get_trigger_returns_query_results(): void
    {
        $task = new EloquentQueryBuilderTask(Post::query()->where('status', 'published'), 'get');

        $titles = $task->getQueryTaskResult()->pluck('title')->all();

        $this->assertSame(['First', 'Third'], $titles);
    }

    #[Test]
    public function query_builder_with_first_trigger_returns_one_record(): void
    {
        $task = new EloquentQueryBuilderTask(Post::query()->orderBy('id'), 'first');

        $post = $task->getQueryTaskResult();

        $this->assertInstanceOf(Post::class, $post);
        $this->assertSame('First', $post->title);
    }

    #[Test]
    public function query_builder_with_count_trigger_returns_count(): void
    {
        $task = new EloquentQueryBuilderTask(Post::query(), 'count');

        $this->assertSame(3, $task->getQueryTaskResult());
    }

    #[Test]
    public function closure_returning_an_array_returns_that_array(): void
    {
        $task = new EloquentQueryBuilderTask(fn () => ['a' => 1]);

        $this->assertSame(['a' => 1], $task->getQueryTaskResult());
    }

    #[Test]
    public function closure_returning_null_returns_null(): void
    {
        $task = new EloquentQueryBuilderTask(fn () => null);

        $this->assertNull($task->getQueryTaskResult());
    }

    #[Test]
    public function closure_receives_the_callback_arguments(): void
    {
        $task = new EloquentQueryBuilderTask(fn (int $a, string $b) => [$a, $b]);
        $task->setCallbackArguments([10, 'ten']);

        $this->assertSame([10, 'ten'], $task->getQueryTaskResult());
    }

    #[Test]
    public function invalid_trigger_throws_bad_method_call_exception(): void
    {
        $task = new EloquentQueryBuilderTask(Post::query(), 'definitelyNotABuilderMethod');

        $this->expectException(BadMethodCallException::class);

        $task->getQueryTaskResult();
    }

    #[Test]
    public function identical_query_and_bindings_give_an_identical_cache_hash(): void
    {
        $first = new EloquentQueryBuilderTask(Post::query()->where('id', 1), 'get');
        $second = new EloquentQueryBuilderTask(Post::query()->where('id', 1), 'get');

        $this->assertSame($first->getQuerySqlHash(), $second->getQuerySqlHash());
        $this->assertSame($first->getQueryCacheKey(), $second->getQueryCacheKey());
    }

    #[Test]
    public function different_query_bindings_give_a_different_cache_hash(): void
    {
        $first = new EloquentQueryBuilderTask(Post::query()->where('id', 1), 'get');
        $second = new EloquentQueryBuilderTask(Post::query()->where('id', 2), 'get');

        $this->assertNotSame($first->getQuerySqlHash(), $second->getQuerySqlHash());
    }

    #[Test]
    public function anonymous_closure_without_a_key_cannot_be_hashed(): void
    {
        $task = new EloquentQueryBuilderTask(fn () => []);

        $this->expectException(LogicException::class);

        $task->getQuerySqlHash();
    }

    #[Test]
    public function closure_with_an_explicit_key_uses_the_key_instead_of_sql(): void
    {
        $task = new EloquentQueryBuilderTask(fn () => [], 'get');
        $task->setQueryKey('api.find-by-id.v1');

        /* @NOTE: the key is returned verbatim now (it used to come back as "query:<key>|"). */
        $this->assertSame('api.find-by-id.v1', $task->getQueryKey());
        $this->assertSame('api.find-by-id.v1', $task->getQuerySqlString());
        $this->assertTrue($task->hasExplicitQueryKey());
        $this->assertStringStartsWith('query:', $task->getQueryCacheKey());
    }

    #[Test]
    public function closure_cache_key_changes_with_its_callback_arguments(): void
    {
        $one = new EloquentQueryBuilderTask(fn ($id) => $id, 'get');
        $one->setQueryKey('api.find-by-id.v1');
        $one->setCallbackArguments([1]);

        $two = new EloquentQueryBuilderTask(fn ($id) => $id, 'get');
        /* 
            @INFO:
            
            It's important to update `v1` to `v2` so that the query key 
            reflects the change in cache key. This is just the same for
            testing purposes.
        */
        $two->setQueryKey('api.find-by-id.v1');
        $two->setCallbackArguments([2]);

        $this->assertNotSame($one->getQueryCacheKey(), $two->getQueryCacheKey());
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function triggers(): array
    {
        return [
            'get' => ['get', true],
            'first' => ['first', true],
            'count' => ['count', true],
            'exists' => ['exists', true],
            'doesntExist (camelCase used to be missed)' => ['doesntExist', true],
            'update' => ['update', false],
            'delete' => ['delete', false],
            'insert' => ['insert', false],
            'increment' => ['increment', false],
            'unknown trigger defaults to write' => ['somethingElse', false],
            'empty trigger defaults to write' => ['', false],
        ];
    }

    #[Test]
    #[DataProvider('triggers')]
    public function classifies_by_trigger_even_when_the_builder_has_bindings(string $trigger, bool $isRead): void
    {
        /* @HINT: `where('id', 1)` adds a binding; that used to force a `toSql()` (always SELECT) check. */
        $task = new EloquentQueryBuilderTask(Post::query()->where('id', 1), $trigger);

        $this->assertSame($isRead, $task->isRead());
        $this->assertSame(!$isRead, $task->isWrite());
    }

    #[Test]
    public function locking_reads_are_reads_but_never_cacheable(): void
    {
        $plain = new EloquentQueryBuilderTask(Post::query()->where('id', 1), 'get');
        $locked = new EloquentQueryBuilderTask(Post::query()->where('id', 1)->sharedLock(), 'get');

        $this->assertTrue($plain->isCacheable());
        $this->assertTrue($locked->isRead());
        $this->assertFalse($locked->isCacheable());
    }

    #[Test]
    public function string_keyed_callback_arguments_are_passed_positionally(): void
    {
        $task = new EloquentQueryBuilderTask(fn (array $rows) => count($rows));

        $task->setCallbackArguments(['query:abc|posts' => [1, 2, 3]]);

        $this->assertSame(3, $task->getQueryTaskResult());
    }

    #[Test]
    public function a_builder_returned_by_a_closure_is_executed_with_the_trigger(): void
    {
        $task = new EloquentQueryBuilderTask(fn () => Post::query()->where('status', 'draft'), 'count');

        $this->assertSame(1, $task->getQueryTaskResult());
    }

    #[Test]
    public function unmodified_since_is_null_until_stored(): void
    {
        $task = new EloquentQueryBuilderTask(Post::query(), 'update');

        $this->assertNull($task->getUnmodifiedSince());
        $this->assertNull($task->getUnmodifiedSinceDate());
    }

    #[Test]
    public function unmodified_since_must_be_an_http_date(): void
    {
        $task = new EloquentQueryBuilderTask(Post::query(), 'update');

        $task->storeUnmodifiedSince('Sun, 13 Dec 2026 10:00:00 GMT');
        $this->assertSame('2026-12-13T10:00:00+00:00', $task->getUnmodifiedSinceDate()->format(DATE_ATOM));

        $this->expectException(InvalidArgumentException::class);
        $task->storeUnmodifiedSince('yesterday-ish');
    }
}
