<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Schema;

/*
 * @INFO: Columns for the HTTP response the `groquel.idempotency` middleware replays.
 *        The `response` column keeps the typed query result (see ResultCodec).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table($this->tableName(), function (Blueprint $table) {
            $table->unsignedSmallInteger('response_status_code')->nullable();
            $table->text('response_headers')->nullable();
            $table->string('response_class', 255)->nullable();
            $table->longText('response_body')->nullable();

            /* @HINT: lets the reclaim command find abandoned records without a full sequential scan. */
            $table->index(['completed_at', 'reconcilation_wait_until'], 'groquel_idempotency_keys_state_index');
        });
    }

    public function down(): void
    {
        Schema::table($this->tableName(), function (Blueprint $table) {
            $table->dropIndex('groquel_idempotency_keys_state_index');
            $table->dropColumn(['response_status_code', 'response_headers', 'response_class', 'response_body']);
        });
    }

    private function tableName(): string
    {
        return Config::get('groquel.tasks.idempotencyKeysTableName') ?: 'groquel_idempotency_keys';
    }
};