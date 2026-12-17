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
        $tableName = config('affiliate-network.database.tables.offer_agreements', $tablePrefix . 'offer_agreements');
        Schema::create($tableName, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('offer_id');
            $table->string('affiliate_id');
            $table->unsignedInteger('version');
            $table->string('status', 16)->default('proposed');
            $table->unsignedInteger('rate_base_bp')->nullable();
            $table->unsignedInteger('rate_fixed_minor')->nullable();
            $table->unsignedInteger('network_fee_bp')->nullable();
            $table->string('currency', 3)->nullable();
            $table->jsonb('volume_tiers')->nullable();
            $table->string('settlement_operator', 32)->default('host-manual');
            $table->string('settlement_responsibility', 32)->default('merchant');
            $table->unsignedSmallInteger('payment_terms_days')->default(0);
            $table->timestampTz('starts_at')->nullable();
            $table->timestampTz('ends_at')->nullable();
            $table->timestampTz('proposed_at');
            $table->timestampTz('accepted_at')->nullable();
            $table->timestampTz('terminated_at')->nullable();
            $table->text('termination_reason')->nullable();
            $table->foreignUuid('renewed_from_id')->nullable()->index();
            $table->uuid('superseded_by_id')->nullable()->index();
            $table->text('notes')->nullable();
            $table->string('proposed_by')->nullable();
            $table->string('accepted_by')->nullable();
            $table->string('rejected_by')->nullable();
            $table->string('terminated_by')->nullable();
            $table->timestampsTz();

            $table->unique(['offer_id', 'affiliate_id', 'version']);
            $table->index(['offer_id', 'affiliate_id', 'status']);
        });
    }
};
