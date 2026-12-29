<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Documentos del consolidado en China. Packing China y Packing Real siguen en carga_consolidada_contenedor:
 * aquí solo se guarda su nombre original y tamaño. BL draft y BL final están en china_container_stages.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('china_container_documents', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('container_id')->index()->comment('carga_consolidada_contenedor.id');
            $table->string('kind', 20)->comment('packing_china, packing_real u other');
            $table->string('label', 60)->comment('Nombre del documento');
            $table->string('name')->comment('Nombre original del archivo');
            $table->string('path', 500);
            $table->unsignedBigInteger('size')->default(0)->comment('Bytes');
            $table->unsignedBigInteger('uploaded_by')->nullable()->comment('Usuario que lo subió');
            $table->timestamps();
        });

        // La descripción del BL lleva un producto por línea («NOMBRE | HS CODE»): 255 no alcanza.
        Schema::table('china_container_stages', function (Blueprint $table) {
            $table->text('bl_description')->nullable()->comment('Mercadería del BL: un producto por línea, NOMBRE | HS CODE')->change();
        });
    }

    public function down(): void
    {
        // bl_description se queda en text: volver a 255 cortaría datos.
        Schema::dropIfExists('china_container_documents');
    }
};
