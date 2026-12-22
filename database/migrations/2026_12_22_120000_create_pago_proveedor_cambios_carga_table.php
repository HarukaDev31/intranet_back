<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CFG-26-0071: registro de cada cambio de valor de carga antes del pago 2 o de la cuota 2.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pago_proveedor_cambios_carga')) {
            return;
        }
        Schema::create('pago_proveedor_cambios_carga', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('request_id');
            $table->unsignedBigInteger('request_provider_id');
            $table->string('kind', 16);
            $table->unsignedSmallInteger('version')->default(2);
            $table->decimal('valor_antes', 14, 2);
            $table->decimal('valor_nuevo', 14, 2);
            $table->string('moneda', 8);
            $table->decimal('tipo_cambio', 12, 4)->nullable();
            $table->decimal('tipo_cambio_confirmado', 12, 4)->nullable();
            $table->string('motivo', 40);
            $table->string('motivo_texto', 150)->nullable();
            $table->string('proforma_anterior_path')->nullable();
            $table->string('proforma_anterior_nombre')->nullable();
            $table->string('proforma_nueva_path')->nullable();
            $table->string('proforma_nueva_nombre')->nullable();
            $table->string('proforma_subida_nombre')->nullable();
            $table->string('resultado', 24);
            $table->decimal('monto', 12, 2)->default(0);
            $table->decimal('reembolso_exacto', 12, 2)->nullable();
            $table->json('detalle_json')->nullable();
            $table->boolean('aviso_pendiente')->default(true);
            $table->boolean('aviso_enviado')->default(false);
            $table->string('aviso_plantilla', 8)->nullable();
            $table->boolean('aviso_exacto_pendiente')->default(false);
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('user_name', 120)->nullable();
            $table->timestamps();
            $table->index(['request_provider_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pago_proveedor_cambios_carga');
    }
};
