<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Schema;

/*
 * @INFO: Schema expected by DatabaseQueryTaskHandler
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create($this->tableName(), function (Blueprint $table) {
            $table->string('idempotency_key', 255);
            $table->string('scope', 255);
            $table->char('request_hash', 64);
            $table->char('reconcilation_wait_until', 13);
            $table->longText('response')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('completed_at')->nullable();

            /* @HINT: the composite key is what makes the reservation INSERT race-safe. */
            $table->primary(['idempotency_key', 'scope']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->tableName());
    }

    private function tableName(): string
    {
        return Config::get('groquel.tasks.idempotencyKeysTableName') ?: 'groquel_idempotency_keys';
    }
};
