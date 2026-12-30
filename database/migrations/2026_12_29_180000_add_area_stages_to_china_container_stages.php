<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** CFG-26-0074: solicitud de Ventas, RUC del BL (Importaciones) e informe de llenado (Ventas). */
return new class extends Migration
{
    private const COLUMNS = ['requested_type', 'requested_at', 'requested_by', 'bl_tax_id', 'filling_report_path', 'filling_report_name', 'filling_report_at'];

    public function up(): void
    {
        if (Schema::hasColumn('china_container_stages', 'requested_type')) {
            return;
        }
        Schema::table('china_container_stages', function (Blueprint $table) {
            $table->string('requested_type', 20)->nullable()->comment('Contenedor que solicita Ventas');
            $table->timestamp('requested_at')->nullable()->comment('Cuándo lo solicitó Ventas');
            $table->unsignedBigInteger('requested_by')->nullable()->comment('Usuario de Ventas que lo solicitó');
            $table->string('bl_tax_id', 11)->nullable()->comment('RUC del importador del BL');
            $table->string('filling_report_path')->nullable()->comment('Informe de llenado');
            $table->string('filling_report_name')->nullable()->comment('Nombre original del informe de llenado');
            $table->timestamp('filling_report_at')->nullable()->comment('Cuándo se subió el informe de llenado');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('china_container_stages', 'requested_type')) {
            Schema::table('china_container_stages', fn (Blueprint $table) => $table->dropColumn(self::COLUMNS));
        }
    }
};
