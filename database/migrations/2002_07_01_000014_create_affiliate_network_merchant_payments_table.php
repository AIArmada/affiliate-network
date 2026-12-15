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
        $tableName = config('affiliate-network.database.tables.merchant_payments', $tablePrefix . 'merchant_payments');
        Schema::create($tableName, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('statement_id')->index();
            $table->uuid('site_id')->index();
            $table->string('currency', 3);
            $table->bigInteger('amount_minor');
            $table->string('reference');
            $table->string('provider');
            $table->string('transaction_id');
            $table->string('confirmation_key', 64)->unique();
            $table->timestampTz('confirmed_at');
            $table->timestampsTz();

            $table->unique(['statement_id', 'reference'], 'network_payment_statement_reference_unique');
        });
    }
};
