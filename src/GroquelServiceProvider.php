<?php

namespace Groquel\Laravel;

use Groquel\Laravel\Console\ReclaimIdempotencyKeysCommand;
use Groquel\Laravel\Http\Middleware\EnforceIdempotency;
use Groquel\Laravel\QueryHandlers\CacheQueryTaskHandler;
use Groquel\Laravel\QueryHandlers\DatabaseQueryTaskHandler;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

class GroquelServiceProvider extends ServiceProvider {
    /**
     * Perform post-registration booting of services.
     *
     * @return void
     */
    public function boot(): void {
      /* @HINT: tags let apps run `php artisan vendor:publish --tag=groquel-config` */
      $this->publishes([
        __DIR__.'/../config/groquel.php' => config_path('groquel.php'),
      ], 'groquel-config');

      /* @HINT: the idempotency table had no schema anywhere in the package. */
      $this->publishesMigrations([
        __DIR__.'/../database/migrations' => database_path('migrations'),
      ], 'groquel-migrations');

      /* @INFO: `->middleware('groquel.idempotency')` or `->middleware('groquel.idempotency:<scope>')` */
      if ($this->app->bound('router')) {
        $this->app['router']->aliasMiddleware('groquel.idempotency', EnforceIdempotency::class);
      }

      if ($this->app->runningInConsole()) {
        $this->commands([ReclaimIdempotencyKeysCommand::class]);
      }
    }

    /**
     * Register groquel application services.
     *
     * @return void
     */
    public function register(): void {
        $this->mergeConfigFrom(
          __DIR__.'/../config/groquel.php', 'groquel'
        );

        $this->app->bind(DatabaseQueryTaskHandler::class, function () {
          return new DatabaseQueryTaskHandler(
            "database: error message to skip processing"
          );
        });
        $this->app->bind(CacheQueryTaskHandler::class, function () {
          return new CacheQueryTaskHandler(
            "cache: error message to skip processing"
          );
        });

        $this->app->bind('QueryHandlersList', function (Application $app) {
          return [
            $app->make(CacheQueryTaskHandler::class),
            $app->make(DatabaseQueryTaskHandler::class)
          ];
        });
    }
}
