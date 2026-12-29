<?php

namespace App\Models\ChinaReception;

use Illuminate\Database\Eloquent\Model;

/**
 * Medidas (cm) y peso de un pallet recibido en China.
 *
 * @property int $id
 * @property int $supplier_id
 * @property int $position
 * @property float $length_cm
 * @property float $width_cm
 * @property float $height_cm
 * @property float|null $weight_kg
 */
class ChinaSupplierPallet extends Model
{
    protected $table = 'china_supplier_pallets';

    protected $fillable = ['supplier_id', 'position', 'length_cm', 'width_cm', 'height_cm', 'weight_kg'];

    protected $casts = ['supplier_id' => 'integer', 'position' => 'integer', 'length_cm' => 'float', 'width_cm' => 'float', 'height_cm' => 'float', 'weight_kg' => 'float'];
}
