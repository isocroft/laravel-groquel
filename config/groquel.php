<?php

return [
  "handler" => [
    "cache" => [
      /* @NOTE: seconds (Laravel's `Cache::put(...)` takes seconds since v5.8). */
      "ttl" => 2300
    ]
  ],
  "tasks" => [
    /* @HINT: must be set before calling `setIdempotencyKey()`; the published migration creates "groquel_idempotency_keys". */
    "idempotencyKeysTableName" => "groquel_idempotency_keys",
    /*
     * @INFO: How long an in-progress idempotency record is protected. After it
     *        passes, a retry with the same payload takes the key over, and
     *        `php artisan groquel:idempotency:reclaim` may delete the record.
     */
    "reconciliationWaitMilliseconds" => 50_000
  ],
  "http" => [
    /* @INFO: settings for the `groquel.idempotency` middleware. */
    "header" => "Idempotency-Key",
    /* @NOTE: null = the default database connection. */
    "connection" => null
  ]
];
