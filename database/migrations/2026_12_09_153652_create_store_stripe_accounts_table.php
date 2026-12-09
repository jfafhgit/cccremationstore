<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A store's Stripe Connect account for each mode, since an account made
     * with test keys doesn't exist in live mode and vice versa. The store
     * takes payments in one mode at a time. Every store connected so far
     * used the test keys, so its account moves over as its test account and
     * the store starts out in test mode.
     */
    public function up(): void
    {
        Schema::create('store_stripe_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('mode');
            $table->string('stripe_account_id')->nullable()->index();
            $table->boolean('stripe_details_submitted')->default(false);
            $table->boolean('stripe_charges_enabled')->default(false);
            $table->boolean('stripe_payouts_enabled')->default(false);
            $table->string('stripe_payment_method_domain')->nullable();
            $table->timestamps();

            $table->unique(['store_id', 'mode']);
        });

        $now = now();

        DB::table('stores')->whereNotNull('stripe_account_id')->orderBy('id')->each(function (object $store) use ($now): void {
            DB::table('store_stripe_accounts')->insert([
                'store_id' => $store->id,
                'mode' => 'test',
                'stripe_account_id' => $store->stripe_account_id,
                'stripe_details_submitted' => $store->stripe_details_submitted,
                'stripe_charges_enabled' => $store->stripe_charges_enabled,
                'stripe_payouts_enabled' => $store->stripe_payouts_enabled,
                'stripe_payment_method_domain' => $store->stripe_payment_method_domain,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });

        Schema::table('stores', function (Blueprint $table): void {
            $table->dropIndex(['stripe_account_id']);
            $table->dropColumn([
                'stripe_account_id',
                'stripe_details_submitted',
                'stripe_charges_enabled',
                'stripe_payouts_enabled',
                'stripe_payment_method_domain',
            ]);
        });

        Schema::table('stores', function (Blueprint $table): void {
            $table->string('stripe_mode')->default('test')->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('stores', function (Blueprint $table): void {
            $table->dropColumn('stripe_mode');
            $table->string('stripe_account_id')->nullable()->index();
            $table->boolean('stripe_details_submitted')->default(false);
            $table->boolean('stripe_charges_enabled')->default(false);
            $table->boolean('stripe_payouts_enabled')->default(false);
            $table->string('stripe_payment_method_domain')->nullable();
        });

        DB::table('store_stripe_accounts')->where('mode', 'test')->orderBy('id')->each(function (object $account): void {
            DB::table('stores')->where('id', $account->store_id)->update([
                'stripe_account_id' => $account->stripe_account_id,
                'stripe_details_submitted' => $account->stripe_details_submitted,
                'stripe_charges_enabled' => $account->stripe_charges_enabled,
                'stripe_payouts_enabled' => $account->stripe_payouts_enabled,
                'stripe_payment_method_domain' => $account->stripe_payment_method_domain,
            ]);
        });

        Schema::dropIfExists('store_stripe_accounts');
    }
};
