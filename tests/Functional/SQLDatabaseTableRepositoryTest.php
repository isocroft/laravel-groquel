<?php

namespace Groquel\Laravel\Tests\Functional;

use Exception;

use Groquel\Laravel\QueryHandlers\CacheQueryTaskHandler;
use Groquel\Laravel\QueryHandlers\DatabaseQueryTaskHandler;
use Groquel\Laravel\QueryRepository\FluentSQLQueryBuilderExecutor;
use Groquel\Laravel\QueryRepository\SQLDatabaseTableRepository;
use Groquel\Laravel\Tests\Support\InteractsWithLaravelServices;
use Groquel\Laravel\Tests\Support\Post;
use Groquel\Laravel\Tests\Support\PostRepository;

use Illuminate\Database\Eloquent\Model;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @INFO: A concrete repository (shaped like the README's UserManagement) end-to-end.
 */
#[CoversClass(SQLDatabaseTableRepository::class)]
#[CoversClass(FluentSQLQueryBuilderExecutor::class)]
final class SQLDatabaseTableRepositoryTest extends TestCase
{
    use InteractsWithLaravelServices;

    private PostRepository $posts;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bootLaravelServices();
        $this->createPostsTable();

        Post::query()->insert([
            ['title' => 'A', 'status' => 'published'],
            ['title' => 'B', 'status' => 'draft'],
            ['title' => 'C', 'status' => 'published'],
        ]);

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

    #[Test]
    public function results_are_keyed_by_query_key_and_callbacks_see_earlier_results(): void
    {
        $results = $this->posts->publishedThenOthers();

        $this->assertSame(['posts.published.v1', 'posts.others.v1'], array_keys($results));
        $this->assertSame(['A', 'C'], $results['posts.published.v1']->pluck('title')->all());
        $this->assertSame(['B'], $results['posts.others.v1']->pluck('title')->all());
    }

    #[Test]
    public function modify_updates_rows_matched_by_the_where_callback(): void
    {
        $this->posts->modify(['status' => 'archived'], fn ($query) => $query->where('status', 'draft'));
        $this->posts->runAll();

        $this->assertSame(['B'], Post::query()->where('status', 'archived')->pluck('title')->all());
    }

    #[Test]
    public function modify_refuses_an_empty_update(): void
    {
        $this->expectException(Exception::class);

        $this->posts->modify([]);
    }

    #[Test]
    public function cached_counts_are_invalidated_by_repository_writes(): void
    {
        $this->posts->countWhere(fn ($query) => $query->where('status', 'published'))->setQueryKey('published.count');
        $this->assertSame(2, $this->posts->runAll()['published.count']);

        $this->posts->modify(['status' => 'published'], fn ($query) => $query->where('title', 'B'));
        $this->posts->runAll();

        $this->posts->countWhere(fn ($query) => $query->where('status', 'published'))->setQueryKey('published.count');
        $this->assertSame(3, $this->posts->runAll()['published.count']);
    }

    #[Test]
    public function the_last_executed_sql_is_available(): void
    {
        $this->posts->fetchFirst();
        $this->posts->runAll();

        $this->assertStringContainsString('select * from "posts"', $this->posts->lastSql());
    }

    #[Test]
    public function the_root_model_must_match_the_declared_class(): void
    {
        $this->expectExceptionMessage('RootModel object is not an instance of class');

        new PostRepository([new DatabaseQueryTaskHandler()], new class extends Model {});
    }
}
