<?php

namespace Groquel\Laravel\Http\Middleware;

use Closure;
use Throwable;

use Groquel\Laravel\Idempotency\IdempotencyKeyStore;
use Groquel\Laravel\QueryHandlers\DatabaseQueryTaskHandler;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Config as QueryConfig;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * HTTP-level idempotency: replays the first response to a retried request.
 *
 *   Route::post('/payments', StorePaymentController::class)
 *       ->middleware('groquel.idempotency');              // scope = route name or "METHOD path"
 *   Route::post('/payments', ...)->middleware('groquel.idempotency:payments.create');  // explicit scope
 *
 * @INFO: Flow for a POST/PUT/PATCH/DELETE request with an `Idempotency-Key` header:
 *
 *  1. Reserve (key, "http:" + scope) in `groquel_idempotency_keys`.
 *  2. Key already completed with the same payload → rebuild the stored
 *     response (status code, headers, response class, body) and add
 *     `X-Idempotent-Replay: true`. The controller does not run.
 *  3. Same key, different payload → 422.
 *  4. Key in progress → 409 with `Retry-After`, unless its reconciliation
 *     deadline has passed: then this request takes the key over.
 *  5. Run the request. Store the response, or release the key when the
 *     response is not worth replaying (5xx, 408/409/425/429, streamed or
 *     file responses) or an exception escaped.
 *
 * @NOTE: It is independent of `DatabaseQueryTaskHandler`'s query-level
 *        idempotency: it uses its own scopes ("http:…"), so both can be used
 *        on the same request. When the query level replays a write, this
 *        middleware still adds `X-Idempotent-Replay: true` to the response.
 * @NOTE: Reservation and completion are separate auto-committed statements, so
 *        a crash in between leaves an in-progress record; the reconciliation
 *        deadline (and `php artisan groquel:idempotency:reclaim`) resolves it.
 */
final class EnforceIdempotency
{
    public const REPLAY_HEADER = 'X-Idempotent-Replay';

    private const UNSAFE_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    /**
     * Status codes that describe a temporary situation; a retry must run again.
     */
    private const NOT_REPLAYED_STATUS_CODES = [408, 409, 425, 429];

    /**
     * Headers never stored (per-response or sensitive).
     */
    private const SKIPPED_HEADERS = ['set-cookie', 'date', self::REPLAY_HEADER_LOWER];

    private const REPLAY_HEADER_LOWER = 'x-idempotent-replay';

    /**
     * @param Request $request
     * @param Closure(Request): SymfonyResponse $next
     * @param string|null $scope
     * @return SymfonyResponse
     */
    public function handle(Request $request, Closure $next, ?string $scope = null): SymfonyResponse
    {
        $key = $request->header((string) QueryConfig::get('groquel.http.header', 'Idempotency-Key'));

        if (!in_array($request->getMethod(), self::UNSAFE_METHODS, true) || !is_string($key) || $key === '') {
            return $this->markQueryLevelReplay($request, $next($request));
        }

        if (strlen($key) > IdempotencyKeyStore::MAX_KEY_LENGTH) {
            return new JsonResponse(['message' => 'The idempotency key cannot exceed 255 characters.'], 400);
        }

        $store = $this->store();
        $mscope = 'http:' . ($scope ?? $request->route()?->getName() ?? ($request->getMethod() . ' ' . $request->path()));
        $request->attributes->set('mscope', $mscope);

        /*
         * @HINT: Every store call below uses `$mscope`, the computed "http:…" scope.
         */
        $requestHash = $this->fingerprint($request);

        if (!$store->reserve($key, $mscope, $requestHash)) {
            $record = $store->find($key, $mscope);

            if ($record === null) {
                // @NOTE: released between our insert and our read; one more try is enough.
                if (!$store->reserve($key, $mscope, $requestHash)) {
                    return $this->inProgress(null);
                }
            } elseif (!hash_equals((string) $record['request_hash'], $requestHash)) {
                return new JsonResponse(
                    ['message' => 'The idempotency key has already been used with a different request payload.'],
                    422
                );
            } elseif ($record['completed_at'] !== null) {
                return $this->replay($record);
            } elseif (!$store->reclaim($record, $requestHash)) {
                return $this->inProgress($record);
            }
        }

        try {
            $response = $next($request);
        } catch (Throwable $error) {
            $store->release($key, $mscope, $requestHash);

            throw $error;
        }

        $response = $this->markQueryLevelReplay($request, $response);

        if (!$this->isReplayable($response)) {
            $store->release($key, $mscope, $requestHash);

            return $response;
        }

        $store->completeHttp(
            $key,
            $mscope,
            $requestHash,
            $response->getStatusCode(),
            $this->storableHeaders($response),
            get_class($response),
            (string) $response->getContent()
        );

        return $response;
    }

    /**
     * @return IdempotencyKeyStore
     */
    private function store(): IdempotencyKeyStore
    {
        $connection = DB::connection(QueryConfig::get('groquel.http.connection'));

        return new IdempotencyKeyStore(
            $connection->getPdo(),
            (string) QueryConfig::get('groquel.tasks.idempotencyKeysTableName', 'groquel_idempotency_keys')
        );
    }

    /**
     * Method + full URL + body: a retry must send exactly the same request.
     *
     * @param Request $request
     * @return string
     */
    private function fingerprint(Request $request): string
    {
        return hash(
            'sha256',
            $request->getMethod() . ' ' . $request->fullUrl() . "\n" . hash('sha256', (string) $request->getContent())
        );
    }

    /**
     * @param SymfonyResponse $response
     * @return bool
     */
    private function isReplayable(SymfonyResponse $response): bool
    {
        return $response->getStatusCode() < 500
            && !in_array($response->getStatusCode(), self::NOT_REPLAYED_STATUS_CODES, true)
            && !($response instanceof StreamedResponse)
            && !($response instanceof BinaryFileResponse);
    }

    /**
     * @param SymfonyResponse $response
     * @return array<string, list<string|null>>
     */
    private function storableHeaders(SymfonyResponse $response): array
    {
        return array_filter(
            $response->headers->allPreserveCaseWithoutCookies(),
            fn (string $name): bool => !in_array(strtolower($name), self::SKIPPED_HEADERS, true),
            ARRAY_FILTER_USE_KEY
        );
    }

    /**
     * Rebuilds the stored response.
     *
     * @HINT: JSON responses are rebuilt with their own class (e.g. a custom
     *        JsonResponse subclass) from the raw JSON, so the body is
     *        byte-for-byte what the client got the first time. Anything else
     *        is rebuilt as `Illuminate\Http\Response` with the same status,
     *        headers and body.
     *
     * @param array<string, mixed> $record
     * @return SymfonyResponse
     */
    private function replay(array $record): SymfonyResponse
    {
        if ($record['response_status_code'] === null) {
            // @NOTE: completed by the query level only, so there is no HTTP response to replay.
            return $this->inProgress(null);
        }

        $status = (int) $record['response_status_code'];
        $headers = json_decode((string) $record['response_headers'], true) ?: [];
        $body = (string) $record['response_body'];
        $class = (string) $record['response_class'];

        if (is_a($class, JsonResponse::class, true)) {
            try {
                $response = $class::fromJsonString($body, $status, $headers);
            } catch (Throwable $customConstructor) {
                $response = JsonResponse::fromJsonString($body, $status, $headers);
            }
        } else {
            $response = new Response($body, $status, $headers);
        }

        $response->headers->set(self::REPLAY_HEADER, 'true');

        return $response;
    }

    /**
     * @param array<string, mixed>|null $record
     * @return JsonResponse
     */
    private function inProgress(?array $record): JsonResponse
    {
        $response = new JsonResponse(['message' => DatabaseQueryTaskHandler::IN_PROGRESS_MESSAGE], 409);

        if ($record !== null) {
            $seconds = (int) ceil(IdempotencyKeyStore::millisecondsUntilReclaimable($record) / 1000);
            $response->headers->set('Retry-After', (string) max(1, $seconds));
        }

        return $response;
    }

    /**
     * Adds the replay header when DatabaseQueryTaskHandler answered a write
     * from a stored result during this request.
     *
     * @param Request $request
     * @param SymfonyResponse $response
     * @return SymfonyResponse
     */
    private function markQueryLevelReplay(Request $request, SymfonyResponse $response): SymfonyResponse
    {
        if ($request->attributes->get(DatabaseQueryTaskHandler::REPLAY_REQUEST_ATTRIBUTE) === true) {
            $response->headers->set(self::REPLAY_HEADER, 'true');
        }

        return $response;
    }
}
