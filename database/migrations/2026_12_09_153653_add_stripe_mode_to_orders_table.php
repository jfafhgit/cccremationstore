<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The mode an order is paid in, so its payment, refunds and webhooks
     * keep using that mode's keys even after the store switches. Every
     * order so far was taken with the test keys.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->string('stripe_mode')->default('test')->after('stripe_account_id');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn('stripe_mode');
        });
    }
};
