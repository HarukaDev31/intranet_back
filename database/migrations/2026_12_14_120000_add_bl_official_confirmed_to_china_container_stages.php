<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PRY-26-0005 (obs. Armando): el BL oficial se puede confirmar sin subir el PDF, como el flete pagado.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('china_container_stages', 'bl_official_confirmed')) {
            Schema::table('china_container_stages', function (Blueprint $table) {
                $table->boolean('bl_official_confirmed')->default(false)->after('bl_official_name');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('china_container_stages', 'bl_official_confirmed')) {
            Schema::table('china_container_stages', function (Blueprint $table) {
                $table->dropColumn('bl_official_confirmed');
            });
        }
    }
};
