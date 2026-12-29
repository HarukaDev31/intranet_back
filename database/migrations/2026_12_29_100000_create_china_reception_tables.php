<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Detalle de lo que mide China por proveedor: cajas sueltas y pallets.
 * Los totales (cajas + pallets) siguen en contenedor_consolidado_cotizacion_proveedores
 * (qty_box_china, qty_pallet_china, cbm_total_china, peso_china), que es lo que lee el resto del sistema.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('china_supplier_receptions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('supplier_id')->unique()->comment('contenedor_consolidado_cotizacion_proveedores.id');
            $table->decimal('box_cbm', 12, 3)->default(0)->comment('CBM de las cajas sueltas');
            $table->decimal('box_kg', 12, 2)->default(0)->comment('KG de las cajas sueltas');
            $table->decimal('pallet_weight_total', 12, 2)->nullable()->comment('Peso de todos los pallets; NULL = peso por pallet');
            $table->unsignedBigInteger('updated_by')->nullable()->comment('Último usuario que midió');
            $table->timestamps();
        });

        Schema::create('china_supplier_pallets', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('supplier_id')->comment('contenedor_consolidado_cotizacion_proveedores.id');
            $table->unsignedSmallInteger('position')->comment('Orden del pallet, desde 1');
            $table->decimal('length_cm', 8, 2);
            $table->decimal('width_cm', 8, 2);
            $table->decimal('height_cm', 8, 2);
            $table->decimal('weight_kg', 12, 2)->nullable()->comment('NULL si se registró solo el peso total');
            $table->timestamps();
            $table->unique(['supplier_id', 'position'], 'china_supplier_pallets_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('china_supplier_pallets');
        Schema::dropIfExists('china_supplier_receptions');
    }
};
