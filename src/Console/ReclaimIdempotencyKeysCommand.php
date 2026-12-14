<?php

namespace Groquel\Laravel\Console;

use DateTimeImmutable;

use Groquel\Laravel\Idempotency\IdempotencyKeyStore;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config as QueryConfig;
use Illuminate\Support\Facades\DB;

/**
 * Resolves idempotency records nobody came back for.
 *
 *   php artisan groquel:idempotency:reclaim
 *   php artisan groquel:idempotency:reclaim --grace=60000 --completed-older-than=48
 *
 * @INFO: Deletes in-progress records whose reconciliation deadline passed
 *        (plus an optional grace period). With --completed-older-than=<hours>,
 *        it also deletes completed records older than that.
 *        Schedule it, e.g. `Schedule::command('groquel:idempotency:reclaim')->hourly();`
 */
final class ReclaimIdempotencyKeysCommand extends Command {
    /**
     * @var string
     */
    protected $signature = 'groquel:idempotency:reclaim
        {--connection= : Database connection that holds the idempotency table}
        {--grace=0 : Extra milliseconds to wait after a record\'s deadline}
        {--completed-older-than= : Also delete completed records older than this many hours}';

    /**
     * @var string
     */
    protected $description = 'Delete abandoned (and optionally old completed) Groquel idempotency records';

    public function handle(): int
    {
        $store = new IdempotencyKeyStore(
            DB::connection($this->option('connection') ?: QueryConfig::get('groquel.http.connection'))->getPdo(),
            (string) QueryConfig::get('groquel.tasks.idempotencyKeysTableName', 'groquel_idempotency_keys')
        );

        $abandoned = $store->purgeAbandoned((int) $this->option('grace'));
        $this->info("Deleted {$abandoned} abandoned idempotency record(s).");

        $hours = $this->option('completed-older-than');

        if ($hours !== null && $hours !== '') {
            $before = new DateTimeImmutable('-' . max(0, (int) $hours) . ' hours');
            $completed = $store->purgeCompletedBefore($before);
            $this->info("Deleted {$completed} completed idempotency record(s) older than {$hours} hour(s).");
        }

        return self::SUCCESS;
    }
}