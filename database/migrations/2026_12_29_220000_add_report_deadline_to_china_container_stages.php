<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** CFG-26-0074: inicio del plazo del informe de llenado y tipo reservado por China que Ventas ya vio. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('china_container_stages', 'filling_report_active_at')) {
            return;
        }
        Schema::table('china_container_stages', function (Blueprint $table) {
            $table->timestamp('filling_report_active_at')->nullable()->comment('Cuándo llegó la carga al 80% en Loaded');
            $table->string('seen_type', 20)->nullable()->comment('Tipo reservado por China que Ventas ya vio');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('china_container_stages', 'filling_report_active_at')) {
            Schema::table('china_container_stages', fn (Blueprint $table) => $table->dropColumn(['filling_report_active_at', 'seen_type']));
        }
    }
};
