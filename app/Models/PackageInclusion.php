<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * A product a package includes: how many units it covers (0 covers only a
 * per-unit item's base fee) or, for a choose-one item, which option (none
 * lets the family pick, covering the lowest-priced option, or any option
 * in full when covers_any_option is set).
 *
 * @property int $package_id
 * @property int $product_id
 * @property int $included_quantity
 * @property int|null $included_variant_id
 * @property bool $covers_any_option
 */
class PackageInclusion extends Pivot
{
    protected $table = 'package_included_products';

    protected function casts(): array
    {
        return [
            'included_quantity' => 'integer',
            'included_variant_id' => 'integer',
            'covers_any_option' => 'boolean',
        ];
    }
}
