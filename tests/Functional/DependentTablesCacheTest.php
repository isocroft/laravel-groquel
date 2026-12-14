<?php

namespace Groquel\Laravel\Tests\Functional;

use InvalidArgumentException;

use Groquel\Laravel\QueryHandlers\CacheQueryTaskHandler;
use Groquel\Laravel\QueryHandlers\DatabaseQueryTaskHandler;
use Groquel\Laravel\QueryHandlerSupport\StorageQueryTaskHandlersManager;
use Groquel\Laravel\QueryHandlerTasks\EloquentQueryBuilderTask;
use Groquel\Laravel\Tests\Support\Comment;
use Groquel\Laravel\Tests\Support\InteractsWithLaravelServices;
use Groquel\Laravel\Tests\Support\Post;

use Illuminate\Support\Facades\DB;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @INFO: `setQueryKey($key, tables: [...])` and joined tables reach the cache's
 *        table-version invalidation.
 */
#[CoversClass(EloquentQueryBuilderTask::class)]
#[CoversClass(CacheQueryTaskHandler::class)]
final class DependentTablesCacheTest extends TestCase
{
    use InteractsWithLaravelServices;

    private StorageQueryTaskHandlersManager $chain;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bootLaravelServices();
        $this->createPostsTable();
        $this->createCommentsTable();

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

    private function countPostsWithCallback(array $tables = []): int
    {
        /* @NOTE: the trigger makes it a read; a callback returning a builder gets the trigger run on it. */
        $task = new EloquentQueryBuilderTask(fn () => Post::query(), 'count');
        $task->setQueryKey('posts.count.v1', $tables);

        return $this->chain->execute($task);
    }

    private function insertPostThroughGroquel(string $title): void
    {
        $this->chain->execute(new EloquentQueryBuilderTask(Post::query(), 'insert', [['title' => $title]]));
    }

    #[Test]
    public function a_callback_without_tables_only_expires_by_ttl(): void
    {
        $this->assertSame(1, $this->countPostsWithCallback());

        $this->insertPostThroughGroquel('Second');

        $this->assertSame(1, $this->countPostsWithCallback(), 'still the cached value');
    }

    #[Test]
    public function a_callback_with_tables_is_invalidated_by_writes_to_them(): void
    {
        $this->assertSame(1, $this->countPostsWithCallback(['posts']));

        $this->insertPostThroughGroquel('Second');

        $this->assertSame(2, $this->countPostsWithCallback(['posts']));
    }

    #[Test]
    public function the_connection_can_be_named_explicitly(): void
    {
        $connection = DB::getDefaultConnection();

        $this->assertSame(1, $this->countPostsWithCallback([$connection . ':posts']));
        $this->insertPostThroughGroquel('Second');
        $this->assertSame(2, $this->countPostsWithCallback([$connection . ':posts']));
    }

    #[Test]
    public function a_write_task_bumps_its_declared_tables_too(): void
    {
        $this->assertSame(1, $this->countPostsWithCallback(['posts']));

        /* @NOTE: a raw write through a callback: Groquel can't see its table unless told. */
        $rawWrite = new EloquentQueryBuilderTask(fn () => DB::table('posts')->insert(['title' => 'Raw']), 'insert');
        $rawWrite->setQueryKey('posts.raw-insert.v1', tables: ['posts']);
        $this->chain->execute($rawWrite);

        $this->assertSame(2, $this->countPostsWithCallback(['posts']));
    }

    #[Test]
    public function reads_with_a_join_are_invalidated_by_writes_to_the_joined_table(): void
    {
        $read = fn () => new EloquentQueryBuilderTask(
            Post::query()->join('comments', 'comments.post_id', '=', 'posts.id')->select('posts.*'),
            'count'
        );

        $this->assertSame(0, $this->chain->execute($read()));

        $this->chain->execute(new EloquentQueryBuilderTask(Comment::query(), 'insert', [['post_id' => 1, 'body' => 'Hi']]));

        $this->assertSame(1, $this->chain->execute($read()));
    }

    #[Test]
    public function dependent_tables_are_resolved_sorted_and_unique(): void
    {
        $task = new EloquentQueryBuilderTask(Post::query()->join('comments as c', 'c.post_id', '=', 'posts.id'), 'get');
        $task->setQueryKey('posts.with-comments.v1', ['users', 'posts']);

        $connection = DB::getDefaultConnection();

        $this->assertSame([
            ['connection' => $connection, 'table' => 'comments'],
            ['connection' => $connection, 'table' => 'posts'],
            ['connection' => $connection, 'table' => 'users'],
        ], $task->getDependentTables());
        $this->assertSame([
            ['connection' => $connection, 'table' => 'posts'],
            ['connection' => $connection, 'table' => 'users'],
        ], $task->getDependentTables(false));
    }

    #[Test]
    public function table_names_are_validated(): void
    {
        $task = new EloquentQueryBuilderTask(fn () => 1);

        $this->expectException(InvalidArgumentException::class);

        $task->setQueryKey('bad.v1', ['posts; drop table posts']);
    }
}
