<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Whether the "family provided" urn shows 6th, the last of the first
     * page of urns, instead of at the very end of the urn list.
     */
    public function up(): void
    {
        Schema::table('stores', function (Blueprint $table): void {
            $table->boolean('shows_family_provided_urn_sixth')->default(false)->after('family_provided_urn_price_cents');
        });
    }

    public function down(): void
    {
        Schema::table('stores', function (Blueprint $table): void {
            $table->dropColumn('shows_family_provided_urn_sixth');
        });
    }
};
