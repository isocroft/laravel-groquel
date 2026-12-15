<?php

namespace Groquel\Laravel\Tests\Functional;

use RuntimeException;

use Groquel\Laravel\Idempotency\IdempotencyKeyStore;
use Groquel\Laravel\QueryHandlers\CacheQueryTaskHandler;
use Groquel\Laravel\QueryHandlers\DatabaseQueryTaskHandler;
use Groquel\Laravel\QueryHandlerSupport\StorageQueryTaskHandlersManager;
use Groquel\Laravel\QueryHandlerTasks\EloquentQueryBuilderTask;
use Groquel\Laravel\Tests\Support\InteractsWithLaravelServices;
use Groquel\Laravel\Tests\Support\Post;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @INFO: Query-level idempotency: typed replays, reclaiming abandoned keys, cleanup.
 */
#[CoversClass(DatabaseQueryTaskHandler::class)]
#[CoversClass(IdempotencyKeyStore::class)]
final class IdempotencyRecoveryTest extends TestCase
{
    use InteractsWithLaravelServices;

    private StorageQueryTaskHandlersManager $chain;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bootLaravelServices();
        $this->createPostsTable();
        $this->runIdempotencyMigration();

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

    private function createTask(string $title = 'Hello'): EloquentQueryBuilderTask
    {
        $request = Request::create(
            uri: 'https://example.com/api/v1/posts/create', // Sets fullUrl()
            method: 'POST',             // Sets method() / getMethod()
            parameters: [],             // Query or form params (optional)
            cookies: [],
            files: [],
            server: ['CONTENT_TYPE' => 'application/json'],  // Recommended if passing JSON content
            content: json_encode(['title' => $title])             // Sets getContent()
        );
        
        $request->attributes->set('mscope', 'api.posts');
        
        $this->app->instance('request', $request);

        $task = new EloquentQueryBuilderTask(Post::query(), 'create', [['title' => $title]]);
        $task->setIdempotencyKey('create-post-1');

        return $task;
    }

    /**
     * The hash DatabaseQueryTaskHandler computes for the bound request and this task.
     *
     * @NOTE: Mirrors DatabaseQueryTaskHandler::fingerprint() + the task's query hash.
     */
    private function expectedRequestHash(EloquentQueryBuilderTask $task): string
    {
        $request = $this->app->make('request');
        $fingerprint = hash(
            'sha256',
            $request->getMethod() . ' ' . $request->fullUrl() . "\n" . hash('sha256', (string) $request->getContent())
        );

        return hash('sha256', $fingerprint . '|' . $task->getQuerySqlHash());
    }

    private function store(): IdempotencyKeyStore
    {
        return new IdempotencyKeyStore(DB::connection()->getPdo(), 'groquel_idempotency_keys');
    }

    /**
     * Writes an in-progress record as a crashed attempt would have left it.
     */
    private function leaveInProgressRecord(EloquentQueryBuilderTask $task, int $waitUntilOffsetMs): void
    {
        DB::table('groquel_idempotency_keys')->insert([
            'idempotency_key' => 'create-post-1',
            'scope' => 'query:api.posts',
            'request_hash' => $this->expectedRequestHash($task),
            'reconcilation_wait_until' => sprintf('%013d', IdempotencyKeyStore::nowInMilliseconds() + $waitUntilOffsetMs),
            'created_at' => '2026-12-14 09:00:00',
        ]);
    }

    #[Test]
    public function a_replayed_write_returns_the_same_model_type_and_is_flagged(): void
    {
        $first = DB::transaction(fn () => $this->chain->execute($this->createTask()));

        $retry = $this->createTask();
        $replayed = DB::transaction(fn () => $this->chain->execute($retry));

        $this->assertInstanceOf(Post::class, $first);
        $this->assertInstanceOf(Post::class, $replayed, 'used to come back as stdClass');
        $this->assertTrue($replayed->exists);
        $this->assertSame($first->getKey(), $replayed->getKey());
        $this->assertTrue($retry->isIdempotentReplay());
        $this->assertSame(1, Post::query()->count(), 'the write ran once');
    }

    #[Test]
    public function an_in_progress_key_is_refused_until_its_deadline(): void
    {
        $task = $this->createTask();
        $this->leaveInProgressRecord($task, 60_000);

        try {
            DB::transaction(fn () => $this->chain->execute($task));
            $this->fail('Expected the in-progress error');
        } catch (RuntimeException $error) {
            $this->assertSame(DatabaseQueryTaskHandler::IN_PROGRESS_MESSAGE, $error->getMessage());
        }

        $this->assertSame(0, Post::query()->count());
    }

    #[Test]
    public function an_abandoned_key_is_reclaimed_by_a_retry_with_the_same_payload(): void
    {
        $task = $this->createTask();
        $this->leaveInProgressRecord($task, -1_000);

        $post = DB::transaction(fn () => $this->chain->execute($task));

        $this->assertInstanceOf(Post::class, $post);
        $this->assertSame(1, Post::query()->count());
        $this->assertNotNull(DB::table('groquel_idempotency_keys')->value('completed_at'));
    }

    #[Test]
    public function only_one_of_two_racing_retries_reclaims_an_abandoned_key(): void
    {
        $task = $this->createTask();
        $this->leaveInProgressRecord($task, -1_000);

        $store = $this->store();
        $record = $store->find('create-post-1', 'query:api.posts');
        $hash = (string) $record['request_hash'];

        $this->assertTrue($store->reclaim($record, $hash));
        $this->assertFalse($store->reclaim($record, $hash), 'the second one sees a stale deadline');
    }

    #[Test]
    public function an_abandoned_key_is_not_reclaimed_with_a_different_payload(): void
    {
        $this->leaveInProgressRecord($this->createTask(), -1_000);

        $this->expectExceptionMessage('different request payload');

        DB::transaction(fn () => $this->chain->execute($this->createTask('Something else')));
    }

    #[Test]
    public function the_reclaim_command_logic_purges_abandoned_and_old_completed_records(): void
    {
        DB::table('groquel_idempotency_keys')->insert([
            ['idempotency_key' => 'abandoned', 'scope' => 's', 'request_hash' => str_repeat('a', 64),
             'reconcilation_wait_until' => sprintf('%013d', IdempotencyKeyStore::nowInMilliseconds() - 5_000),
             'created_at' => '2026-12-14 09:00:00', 'completed_at' => null],
            ['idempotency_key' => 'running', 'scope' => 's', 'request_hash' => str_repeat('b', 64),
             'reconcilation_wait_until' => sprintf('%013d', IdempotencyKeyStore::nowInMilliseconds() + 60_000),
             'created_at' => '2026-12-14 09:00:00', 'completed_at' => null],
            ['idempotency_key' => 'old', 'scope' => 's', 'request_hash' => str_repeat('c', 64),
             'reconcilation_wait_until' => '0000000000000',
             'created_at' => '2026-12-01 09:00:00', 'completed_at' => '2026-12-01 09:00:01'],
        ]);

        $store = $this->store();

        $this->assertSame(0, $store->purgeAbandoned(60_000), 'still inside the grace period');
        $this->assertSame(1, $store->purgeAbandoned());
        $this->assertSame(1, $store->purgeCompletedBefore(new \DateTimeImmutable('2026-12-10 00:00:00')));
        $this->assertSame(['running'], DB::table('groquel_idempotency_keys')->pluck('idempotency_key')->all());
    }
}
