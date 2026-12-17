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
        $tableName = config('affiliate-network.database.tables.conversion_legs', $tablePrefix . 'conversion_legs');
        Schema::create($tableName, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('link_id')->nullable()->index();
            $table->uuid('canonical_tracking_link_id')->nullable()->index();
            $table->uuid('verified_click_id')->nullable()->index();
            $table->uuid('local_order_id')->nullable()->unique();
            $table->string('source_event_key', 64)->nullable()->unique();
            $table->string('external_service_evidence_key', 64)->nullable()->unique();
            $table->timestampTz('verified_clicked_at')->nullable();
            $table->uuid('canonical_promotion_code_id')->nullable()->index();
            $table->string('redemption_evidence_key', 64)->nullable()->unique();
            $table->string('redemption_reference', 120)->nullable();
            $table->foreignUuid('offer_id')->index();
            $table->string('payout_operator', 32)->default('host-manual');
            $table->foreignUuid('agreement_id')->nullable()->index();
            $table->unsignedInteger('agreement_version')->nullable();
            $table->string('settlement_responsibility', 32)->nullable();
            $table->unsignedSmallInteger('payment_terms_days')->default(0);
            $table->uuid('managed_program_id')->nullable()->index();
            $table->uuid('participation_grant_id')->nullable()->index();
            $table->timestampTz('participation_accepted_at')->nullable();
            $table->foreignUuid('site_id')->nullable()->index();
            $table->string('affiliate_id')->index();
            $table->string('link_code', 64)->nullable();
            $table->string('idempotency_key', 191)->unique();
            $table->foreignUuid('parent_leg_id')->nullable()->index();
            $table->unsignedInteger('adjustment_sequence')->nullable();
            $table->unique(['parent_leg_id', 'adjustment_sequence'], 'network_leg_adjustment_sequence_unique');

            $table->bigInteger('revenue_minor')->default(0);
            $table->string('revenue_currency', 3)->nullable();
            $table->bigInteger('commission_minor')->default(0);
            $table->string('commission_currency', 3);
            $table->bigInteger('fee_minor')->default(0);
            $table->unsignedInteger('fee_bp')->default(0);
            $table->bigInteger('payout_minor')->default(0);

            $table->unsignedInteger('tier_rate_bp')->nullable();
            $table->bigInteger('tier_min_volume_minor')->nullable();

            $table->string('external_reference', 120);
            $table->string('event_type', 64)->default('purchase');
            $table->string('status', 16)->default('posted')->index();
            $table->string('coupon_code', 64)->nullable()->index();
            $table->string('sub_id')->nullable()->index();
            $table->string('sub_id_2')->nullable();
            $table->string('sub_id_3')->nullable();
            $table->foreignUuid('statement_id')->nullable()->index();
            $table->boolean('statement_recognized')->default(false);
            $table->bigInteger('statement_credit_revenue_minor')->nullable();
            $table->bigInteger('statement_credit_commission_minor')->nullable();
            $table->bigInteger('statement_credit_fee_minor')->nullable();
            $table->bigInteger('statement_credit_payout_minor')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->timestampTz('locks_at')->nullable()->index();
            $table->timestampTz('locked_at')->nullable();
            $table->timestampTz('fulfilled_at')->nullable()->index();
            $table->timestampTz('occurred_at')->index();
            $table->timestampsTz();

            $table->index(['link_id', 'external_reference']);
            $table->index(['affiliate_id', 'status']);
            $table->index(['offer_id', 'status', 'occurred_at']);
            $table->index(['site_id', 'status', 'statement_id', 'occurred_at', 'commission_currency'], 'network_legs_statement_lookup');
        });
    }
};
