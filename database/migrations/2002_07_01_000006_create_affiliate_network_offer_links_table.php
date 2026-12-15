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
        $tableName = config('affiliate-network.database.tables.offer_links', $tablePrefix . 'offer_links');
        Schema::create($tableName, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('link_id')->nullable();
            $table->uuid('canonical_tracking_link_id')->nullable()->unique();
            $table->foreignUuid('offer_id');
            $table->string('affiliate_id');
            $table->foreignUuid('site_id')->nullable();

            $table->string('sub_id')->nullable();
            $table->string('sub_id_2')->nullable();
            $table->string('sub_id_3')->nullable();

            $table->unsignedBigInteger('clicks')->default(0);
            $table->unsignedBigInteger('conversions')->default(0);
            $table->unsignedBigInteger('revenue')->default(0);
            $table->string('currency', 3)->nullable();

            $table->boolean('is_active')->default(true);
            $table->jsonb('metadata')->nullable();

            $table->timestampsTz();

            $table->index('link_id');
            $table->index(['affiliate_id', 'is_active']);
            $table->index(['offer_id', 'affiliate_id']);
            $table->index('site_id');
        });
    }
};
