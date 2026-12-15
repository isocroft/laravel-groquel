<?php

namespace Groquel\Laravel\Tests\Functional;

use RuntimeException;

use Groquel\Laravel\Http\Middleware\EnforceIdempotency;
use Groquel\Laravel\Idempotency\IdempotencyKeyStore;
use Groquel\Laravel\QueryHandlers\CacheQueryTaskHandler;
use Groquel\Laravel\QueryHandlerSupport\StorageQueryTaskHandlersManager;
use Groquel\Laravel\QueryHandlerTasks\EloquentQueryBuilderTask;
use Groquel\Laravel\Tests\Support\Post;
use Groquel\Laravel\QueryHandlers\DatabaseQueryTaskHandler;
use Groquel\Laravel\Tests\Support\InteractsWithLaravelServices;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @INFO: HTTP-level idempotency: stored responses are replayed with `X-Idempotent-Replay: true`.
 */
#[CoversClass(EnforceIdempotency::class)]
#[CoversClass(IdempotencyKeyStore::class)]
final class EnforceIdempotencyMiddlewareTest extends TestCase
{
    use InteractsWithLaravelServices;

    private EnforceIdempotency $middleware;

    private int $controllerRuns = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bootLaravelServices();
        $this->runIdempotencyMigration();

        $this->middleware = new EnforceIdempotency();
    }

    protected function tearDown(): void
    {
        $this->releaseLaravelServices();

        parent::tearDown();
    }

    private function request(string $body = '{"amount":100}', ?string $key = 'pay-123', string $method = 'POST'): Request
    {
        $request = Request::create('/payments', $method, [], [], [], ['CONTENT_TYPE' => 'application/json'], $body);

        if ($key !== null) {
            $request->headers->set('Idempotency-Key', $key);
        }

        return $request;
    }

    private function send(Request $request, ?callable $controller = null): \Symfony\Component\HttpFoundation\Response
    {
        $controller ??= function () {
            $this->controllerRuns++;

            return new JsonResponse(['id' => 7, 'run' => $this->controllerRuns], 201, ['Location' => '/payments/7']);
        };

        return $this->middleware->handle($request, fn (Request $request) => $controller($request));
    }

    #[Test]
    public function a_retry_gets_the_stored_response_and_the_replay_header(): void
    {
        $first = $this->send($this->request());
        $retry = $this->send($this->request());

        $this->assertSame(1, $this->controllerRuns);
        $this->assertNull($first->headers->get(EnforceIdempotency::REPLAY_HEADER));

        $this->assertInstanceOf(JsonResponse::class, $retry);
        $this->assertSame(201, $retry->getStatusCode());
        $this->assertSame($first->getContent(), $retry->getContent());
        $this->assertSame('/payments/7', $retry->headers->get('Location'));
        $this->assertSame('true', $retry->headers->get('X-Idempotent-Replay'));
    }

    #[Test]
    public function the_response_metadata_is_stored(): void
    {
        $this->send($this->request());

        $record = (array) DB::table('groquel_idempotency_keys')->first();

        $this->assertSame('http:POST payments', $record['scope']);
        $this->assertSame(201, (int) $record['response_status_code']);
        $this->assertSame(JsonResponse::class, $record['response_class']);
        $this->assertSame('{"id":7,"run":1}', $record['response_body']);
        $this->assertSame(['/payments/7'], json_decode($record['response_headers'], true)['Location']);
        $this->assertNotNull($record['completed_at']);
    }

    #[Test]
    public function a_plain_response_is_replayed_as_a_plain_response(): void
    {
        $controller = fn () => new Response('created', 200, ['Content-Type' => 'text/plain']);

        $this->send($this->request(), $controller);
        $retry = $this->send($this->request(), fn () => $this->fail('controller must not run'));

        $this->assertInstanceOf(Response::class, $retry);
        $this->assertSame('created', $retry->getContent());
        $this->assertStringStartsWith('text/plain', $retry->headers->get('Content-Type'));
    }

    #[Test]
    public function the_same_key_with_a_different_body_is_rejected(): void
    {
        $this->send($this->request('{"amount":100}'));

        $response = $this->send($this->request('{"amount":999}'));

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(1, $this->controllerRuns);
    }

    #[Test]
    public function a_request_in_progress_gets_409_with_retry_after(): void
    {
        $response = $this->send($this->request(), function () {
            $this->controllerRuns++;

            return $this->send($this->request());   // the "concurrent" retry
        });

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame(DatabaseQueryTaskHandler::IN_PROGRESS_MESSAGE, $response->getData(true)['message']);
        $this->assertGreaterThanOrEqual(1, (int) $response->headers->get('Retry-After'));
    }

    #[Test]
    public function an_abandoned_request_is_taken_over_after_its_deadline(): void
    {
        $this->app['config']->set('groquel.tasks.reconciliationWaitMilliseconds', 0);

        $store = new IdempotencyKeyStore(DB::connection()->getPdo(), 'groquel_idempotency_keys');
        $request = $this->request();
        $hash = hash('sha256', 'POST ' . $request->fullUrl() . "\n" . hash('sha256', $request->getContent()));
        $store->reserve('pay-123', 'http:POST payments', $hash, -1);   // a crashed attempt

        $response = $this->send($request);

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame(1, $this->controllerRuns);
    }

    #[Test]
    public function server_errors_and_exceptions_release_the_key(): void
    {
        $this->send($this->request(), fn () => new JsonResponse(['message' => 'down'], 503));

        try {
            $this->send($this->request(), fn () => throw new RuntimeException('boom'));
        } catch (RuntimeException $expected) {
        }

        $response = $this->send($this->request());

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame(1, $this->controllerRuns);
    }

    #[Test]
    public function safe_methods_and_requests_without_a_key_pass_through(): void
    {
        $this->send($this->request(key: null));
        $this->send($this->request(key: null));
        $this->send($this->request(method: 'GET'));

        $this->assertSame(3, $this->controllerRuns);
        $this->assertSame(0, DB::table('groquel_idempotency_keys')->count());
    }

    #[Test]
    public function a_query_level_replay_also_sets_the_header(): void
    {
        $response = $this->send($this->request(key: null), function (Request $request) {
            $request->attributes->set(DatabaseQueryTaskHandler::REPLAY_REQUEST_ATTRIBUTE, true);

            return new JsonResponse(['id' => 7]);
        });

        $this->assertSame('true', $response->headers->get('X-Idempotent-Replay'));
    }

    #[Test]
    public function an_explicit_scope_is_used(): void
    {
        $this->middleware->handle($this->request(), fn () => new JsonResponse([]), 'payments.create');

        $this->assertSame('http:payments.create', DB::table('groquel_idempotency_keys')->value('scope'));
    }

    #[Test]
    public function the_middleware_and_a_query_level_idempotent_write_work_together(): void
    {
        $this->createPostsTable();

        $chain = new StorageQueryTaskHandlersManager([
            new CacheQueryTaskHandler('cache: skip'),
            new DatabaseQueryTaskHandler('database: skip'),
        ]);

        /* @INFO: a controller whose write is also idempotent at the query level, as the docs show. */
        $controller = function (Request $request) use ($chain) {
            $this->controllerRuns++;
            $this->app->instance('request', $request);

            $task = new EloquentQueryBuilderTask(Post::query(), 'create', [['title' => 'Paid']]);
            $task->setIdempotencyKey((string) $request->header('Idempotency-Key'));
            $post = DB::transaction(fn () => $chain->execute($task));

            return new JsonResponse(['id' => $post->getKey()], 201);
        };

        $first = $this->send($this->request(), $controller);
        $retry = $this->send($this->request(), $controller);

        $this->assertSame(201, $first->getStatusCode(), (string) $first->getContent());
        $this->assertSame('true', $retry->headers->get('X-Idempotent-Replay'));
        $this->assertSame(1, $this->controllerRuns);
        $this->assertSame(1, Post::query()->count());

        /* @HINT: one record per layer; they must never share an (idempotency_key, scope) row. */
        $scopes = DB::table('groquel_idempotency_keys')->orderBy('scope')->pluck('scope')->all();
        $this->assertCount(2, $scopes);
        $this->assertCount(2, array_unique($scopes));
    }
}
