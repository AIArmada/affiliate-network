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
        $tableName = config('affiliate-network.database.tables.merchant_funding_movements', $prefix . 'merchant_funding_movements');

        Schema::create($tableName, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('site_id')->index();
            $table->string('currency', 3);
            $table->string('type', 32);
            $table->bigInteger('amount_minor');
            $table->bigInteger('balance_after_minor')->nullable();
            $table->uuid('leg_id')->nullable()->index();
            $table->string('reference')->nullable();
            $table->string('evidence_key', 64)->nullable()->unique();
            $table->jsonb('metadata')->nullable();
            $table->timestampTz('occurred_at');
            $table->timestampsTz();
            $table->index(['site_id', 'currency', 'type']);
        });
    }
};
