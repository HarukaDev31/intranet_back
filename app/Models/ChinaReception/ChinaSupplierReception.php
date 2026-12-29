<?php

namespace App\Models\ChinaReception;

use Illuminate\Database\Eloquent\Model;

/**
 * Cajas sueltas y modo de peso de los pallets de un proveedor. Los totales viven en CotizacionProveedor.
 *
 * @property int $id
 * @property int $supplier_id
 * @property float $box_cbm
 * @property float $box_kg
 * @property float|null $pallet_weight_total
 * @property int|null $updated_by
 */
class ChinaSupplierReception extends Model
{
    protected $table = 'china_supplier_receptions';

    protected $fillable = ['supplier_id', 'box_cbm', 'box_kg', 'pallet_weight_total', 'updated_by'];

    protected $casts = ['supplier_id' => 'integer', 'box_cbm' => 'float', 'box_kg' => 'float', 'pallet_weight_total' => 'float'];
}
