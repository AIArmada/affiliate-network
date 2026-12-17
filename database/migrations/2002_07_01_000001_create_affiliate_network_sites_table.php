<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tablePrefix = config('affiliate-network.database.table_prefix', 'affiliate_network_');
        $tableName = config('affiliate-network.database.tables.sites', $tablePrefix . 'sites');
        Schema::create($tableName, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->nullableMorphs('owner');

            $table->string('name');
            $table->string('domain')->unique();
            $table->text('description')->nullable();
            $table->string('status')->default('pending');
            $table->string('verification_method')->nullable();
            $table->string('verification_token')->nullable();
            $table->timestampTz('verified_at')->nullable();

            $table->string('catalog_url')->nullable();
            $table->text('catalog_token_encrypted')->nullable();
            $table->timestampTz('catalog_token_issued_at')->nullable();
            $table->string('sync_status', 32)->default('never');
            $table->timestampTz('last_synced_at')->nullable();
            $table->timestampTz('last_successful_sync_at')->nullable();

            $table->unsignedSmallInteger('default_locking_days')->default(0);
            $table->bigInteger('prepaid_balance_minor')->nullable();
            $table->string('budget_currency', 3)->nullable();
            $table->bigInteger('monthly_spend_cap_minor')->nullable();
            $table->boolean('require_settled_for_payout')->default(false);
            $table->bigInteger('exposure_limit_minor')->nullable();
            $table->bigInteger('sync_generation')->default(0);
            $table->timestampTz('new_commitments_blocked_at')->nullable();

            $table->jsonb('settings')->nullable();
            $table->jsonb('metadata')->nullable();

            $table->timestampsTz();

            $table->index(['owner_type', 'owner_id', 'status']);
            $table->index('status');
        });
    }
};
