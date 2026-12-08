<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * For a choose-one item a package includes as the family's choice:
     * whether the package covers any option in full, rather than only the
     * lowest-priced one.
     */
    public function up(): void
    {
        Schema::table('package_included_products', function (Blueprint $table): void {
            $table->boolean('covers_any_option')->default(false)->after('included_variant_id');
        });
    }

    public function down(): void
    {
        Schema::table('package_included_products', function (Blueprint $table): void {
            $table->dropColumn('covers_any_option');
        });
    }
};
