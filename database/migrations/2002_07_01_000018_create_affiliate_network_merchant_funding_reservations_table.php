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
        $tableName = config('affiliate-network.database.tables.merchant_funding_reservations', $prefix . 'merchant_funding_reservations');

        Schema::create($tableName, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('site_id')->index();
            $table->uuid('leg_id')->nullable()->unique();
            $table->string('currency', 3);
            $table->bigInteger('amount_minor');
            $table->bigInteger('funded_minor')->default(0);
            $table->string('status', 16)->default('reserved');
            $table->string('reference')->nullable();
            $table->timestampTz('reserved_at');
            $table->timestampTz('consumed_at')->nullable();
            $table->timestampTz('released_at')->nullable();
            $table->timestampsTz();
            $table->index(['site_id', 'status', 'currency']);
        });
    }
};
