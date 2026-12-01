<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Products a package keeps off the storefront while it's the selected package.
     */
    public function up(): void
    {
        Schema::create('package_hidden_products', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('package_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['package_id', 'product_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('package_hidden_products');
    }
};
