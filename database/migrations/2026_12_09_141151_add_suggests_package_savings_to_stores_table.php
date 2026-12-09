<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Whether the storefront tells the family when a higher package would
     * cost the same as, or less than, the add-ons they've chosen.
     */
    public function up(): void
    {
        Schema::table('stores', function (Blueprint $table): void {
            $table->boolean('suggests_package_savings')->default(false)->after('preselect_away_from_home_protection');
        });
    }

    public function down(): void
    {
        Schema::table('stores', function (Blueprint $table): void {
            $table->dropColumn('suggests_package_savings');
        });
    }
};
