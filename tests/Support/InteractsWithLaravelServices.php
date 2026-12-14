<?php

namespace Groquel\Laravel\Tests\Support;

use Illuminate\Cache\CacheManager;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Facade;

use Groquel\Laravel\QueryHandlerSupport\TransactionCacheJournal;

/**
 * @INFO: Boots only the Laravel services Groquel touches — config, an in-memory
 *        SQLite database, an array cache and the facades over them — without a
 *        full application (no orchestra/testbench needed).
 *
 * @NOTE: Replaces the `LaravelFaked\Core\Foundation\InteractsWithFakeLaravel`
 *        trait used by the old tests/Functional/CoreTest.php: that package is
 *        not declared in composer.json, so the old suite could not run.
 */
trait InteractsWithLaravelServices
{
    protected Container $app;

    protected Capsule $capsule;

    /**
     * @param array $groquelConfig  overrides merged over config/groquel.php
     */
    protected function bootLaravelServices(array $groquelConfig = []): void
    {
        $app = new Container();
        Container::setInstance($app);

        $app->instance('config', new ConfigRepository([
            'cache' => [
                'default' => 'array',
                'prefix' => 'groquel_test',
                'stores' => [
                    'array' => ['driver' => 'array', 'serialize' => true],
                ],
            ],
            'groquel' => array_replace_recursive(
                require __DIR__ . '/../../config/groquel.php',
                ['tasks' => ['idempotencyKeysTableName' => 'groquel_idempotency_keys']],
                $groquelConfig
            ),
        ]));

        $capsule = new Capsule($app);
        $capsule->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        $events = new Dispatcher($app);
        $capsule->setEventDispatcher($events);
        $app->instance('events', $events);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();

        /* @HINT: a full Laravel app registers this; `afterCommit()` callbacks need it. */
        $capsule->getConnection()->setTransactionManager(new DatabaseTransactionsManager());

        $app->instance('db', $capsule->getDatabaseManager());
        $app->bind('db.schema', fn () => $capsule->getConnection()->getSchemaBuilder());
        $app->singleton('cache', fn ($app) => new CacheManager($app));
        $app->singleton('cache.store', fn ($app) => $app['cache']->driver());

        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);

        $this->app = $app;
        $this->capsule = $capsule;

        TransactionCacheJournal::reset();
    }

    protected function releaseLaravelServices(): void
    {
        TransactionCacheJournal::reset();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Container::setInstance(null);
    }

    /**
     * Creates the `posts` table used by the Post fixture model.
     */
    protected function createPostsTable(): void
    {
        $this->capsule->schema()->create('posts', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->string('status')->default('draft');
            $table->unsignedInteger('reads_count')->default(0);
            $table->timestamps();
        });
    }

    /**
     * Runs the package's own idempotency-table migration.
     */
    protected function runIdempotencyMigration(): void
    {
        $migration = require __DIR__
            . '/../../database/migrations/2026_01_01_000000_create_groquel_idempotency_keys_table.php';

        $migration->up();

        $metadataMigration = require __DIR__
            . '/../../database/migrations/2026_01_02_000000_add_response_metadata_to_groquel_idempotency_keys_table.php';

        $metadataMigration->up();
    }

    /**
     * Creates a `comments` table (joined to posts in the dependency tests).
     */
    protected function createCommentsTable(): void
    {
        $this->capsule->schema()->create('comments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('post_id');
            $table->string('body');
            $table->timestamps();
        });
    }
}
