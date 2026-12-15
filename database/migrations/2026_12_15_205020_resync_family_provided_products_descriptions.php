<?php

use App\Models\Store;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Refresh every store's "family provided" products so existing stores pick
     * up the reworded family provided urn charge description.
     */
    public function up(): void
    {
        Store::query()->each(fn (Store $store) => $store->syncFamilyProvidedProducts());
    }

    public function down(): void
    {
        //
    }
};
