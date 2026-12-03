<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Whether Away from Home Protection is already selected when the family
     * reaches the add-ons step.
     */
    public function up(): void
    {
        Schema::table('stores', function (Blueprint $table): void {
            $table->boolean('preselect_away_from_home_protection')->default(false)->after('away_from_home_protection_price_cents');
        });
    }

    public function down(): void
    {
        Schema::table('stores', function (Blueprint $table): void {
            $table->dropColumn('preselect_away_from_home_protection');
        });
    }
};
