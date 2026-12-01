<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PRY-26-0005: la reserva de contenedor se puede abrir antes de llegar a 60 CBM (p. ej. un 20 GP con 27 CBM).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('china_container_stages', 'reservation_open')) {
            Schema::table('china_container_stages', function (Blueprint $table) {
                $table->boolean('reservation_open')->default(false)->after('container_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('china_container_stages', 'reservation_open')) {
            Schema::table('china_container_stages', function (Blueprint $table) {
                $table->dropColumn('reservation_open');
            });
        }
    }
};
