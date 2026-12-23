<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cubicaje máximo pronosticado cerca del cierre. El portal de clientes lo usa para el % de llenado.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('carga_consolidada_contenedor', 'cubicaje_maximo')) {
            Schema::table('carga_consolidada_contenedor', function (Blueprint $table) {
                $table->decimal('cubicaje_maximo', 8, 2)->nullable()->after('tipo_contenedor');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('carga_consolidada_contenedor', 'cubicaje_maximo')) {
            Schema::table('carga_consolidada_contenedor', function (Blueprint $table) {
                $table->dropColumn('cubicaje_maximo');
            });
        }
    }
};
