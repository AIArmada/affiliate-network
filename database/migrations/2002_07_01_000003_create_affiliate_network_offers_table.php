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
        $tableName = config('affiliate-network.database.tables.offers', $tablePrefix . 'offers');
        $jsonType = commerce_json_column_type('affiliate-network', 'jsonb');

        Schema::create($tableName, function (Blueprint $table) use ($jsonType): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('site_id');
            $table->foreignUuid('category_id')->nullable();

            $table->string('name');
            $table->string('slug');
            $table->text('description')->nullable();
            $table->text('terms')->nullable();
            $table->string('status')->default('draft');
            $table->string('visibility', 32)->default('public');

            $table->unsignedInteger('rate_base_bp')->nullable();
            $table->unsignedInteger('rate_fixed_minor')->nullable();
            $table->string('currency', 3)->nullable();
            $table->unsignedSmallInteger('cookie_days')->nullable();
            $table->{$jsonType}('volume_tiers')->nullable();
            $table->{$jsonType}('active_promotions')->nullable();

            $table->boolean('is_featured')->default(false);
            $table->boolean('requires_approval')->default(true);

            $table->string('landing_url')->nullable();
            $table->{$jsonType}('restrictions')->nullable();
            $table->{$jsonType}('metadata')->nullable();

            $table->string('external_program_id')->nullable()->index();
            $table->string('subject_type', 64)->nullable();
            $table->string('subject_key')->nullable();
            $table->string('source_url')->nullable();
            $table->string('source_checksum', 64)->nullable();
            $table->string('creatives_checksum', 64)->nullable();
            $table->timestampTz('last_synced_at')->nullable();
            // manual: hand-written offer. mirrored: imported from a merchant
            // catalog; sync refreshes the rate block wholesale, and an
            // operator rate edit flips the offer back to manual.
            $table->string('source', 16)->default('manual')->index();
            $table->unsignedInteger('network_fee_bp')->nullable();

            $table->unsignedSmallInteger('locking_days')->default(0);
            $table->unsignedInteger('daily_conversion_cap')->nullable();
            $table->unsignedInteger('monthly_conversion_cap')->nullable();
            $table->unsignedInteger('total_conversion_cap')->nullable();
            $table->unsignedInteger('per_affiliate_conversion_cap')->nullable();
            $table->bigInteger('monthly_payout_cap_minor')->nullable();
            $table->bigInteger('total_payout_cap_minor')->nullable();
            $table->string('fallback_url', 2048)->nullable();
            $table->foreignUuid('fallback_offer_id')->nullable()->index();
            $table->boolean('allow_deep_linking')->default(true);
            $table->{$jsonType}('event_rates')->nullable();

            $table->timestampTz('starts_at')->nullable();
            $table->timestampTz('ends_at')->nullable();
            $table->timestampTz('published_at')->nullable();
            $table->timestampTz('archived_at')->nullable();
            $table->timestampsTz();

            $table->unique(['site_id', 'slug']);
            $table->index('status');
            $table->index('is_featured');
            $table->index('category_id');
            $table->index('ends_at');
            $table->index(['site_id', 'external_program_id', 'subject_key']);
            $table->index(['status', 'visibility']);
        });
    }
};
