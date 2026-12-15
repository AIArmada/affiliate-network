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
        $tableName = config('affiliate-network.database.tables.merchant_credit_allocations', $prefix . 'merchant_credit_allocations');

        Schema::create($tableName, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('credit_statement_id')->index();
            $table->uuid('statement_id')->index();
            $table->uuid('site_id')->index();
            $table->string('currency', 3);
            $table->bigInteger('amount_minor');
            $table->string('reference')->unique();
            $table->timestampTz('authorized_at');
            $table->timestampsTz();
        });
    }
};
