<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Pre-need stores can offer Away from Home Protection at a set price.
     * It's sold as an add-on the store keeps in sync from these settings.
     */
    public function up(): void
    {
        Schema::table('stores', function (Blueprint $table): void {
            $table->boolean('offers_away_from_home_protection')->default(false)->after('family_provided_urn_price_cents');
            $table->unsignedInteger('away_from_home_protection_price_cents')->default(0)->after('offers_away_from_home_protection');
        });

        Schema::table('products', function (Blueprint $table): void {
            $table->boolean('is_away_from_home_protection')->default(false)->after('is_family_provided');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->dropColumn('is_away_from_home_protection');
        });

        Schema::table('stores', function (Blueprint $table): void {
            $table->dropColumn(['offers_away_from_home_protection', 'away_from_home_protection_price_cents']);
        });
    }
};
