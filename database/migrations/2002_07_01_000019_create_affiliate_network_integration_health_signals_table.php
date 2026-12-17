<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('affiliate-network.database.table_prefix', 'affiliate_network_');
        $tableName = config('affiliate-network.database.tables.integration_health_signals', $prefix . 'integration_health_signals');

        Schema::create($tableName, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('site_id')->index();
            $table->string('kind', 24);
            $table->string('status', 32);
            $table->string('reference')->nullable();
            $table->string('summary')->nullable();
            $table->jsonb('details')->nullable();
            $table->string('idempotency_key', 191)->nullable()->unique();
            $table->timestampTz('occurred_at');
            $table->timestampsTz();
            $table->index(['site_id', 'kind', 'occurred_at']);
        });
    }
};
