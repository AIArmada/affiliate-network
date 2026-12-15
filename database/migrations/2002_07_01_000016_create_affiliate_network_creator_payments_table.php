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
        $tableName = config('affiliate-network.database.tables.creator_payments', $prefix . 'creator_payments');

        Schema::create($tableName, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('leg_id')->index();
            $table->uuid('site_id')->index();
            $table->string('affiliate_id')->index();
            $table->string('currency', 3);
            $table->bigInteger('amount_minor');
            $table->string('payer_reference');
            $table->string('reference');
            $table->string('provider');
            $table->string('transaction_id');
            $table->string('confirmation_key', 64)->unique();
            $table->timestampTz('confirmed_at');
            $table->timestampsTz();

            $table->unique(['leg_id', 'reference']);
        });
    }
};
