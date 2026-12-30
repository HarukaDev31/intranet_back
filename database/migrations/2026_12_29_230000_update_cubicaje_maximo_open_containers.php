<?php

use App\Services\CargaConsolidada\CargaConsolidadaCacheService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * CFG-26-0074: el 20 GP pasó de 28 a 27 CBM y el 40 ST de 67 a 57. El máximo se guarda en cada
 * consolidado, así que los abiertos que ya tenían tipo seguían con el valor anterior en el portal.
 */
return new class extends Migration
{
    /** @var array<string, array{0: float, 1: float}> tipo => [anterior, vigente] */
    private const CAMBIOS = [
        '20 GP' => [28.0, 27.0],
        '40 ST' => [67.0, 57.0],
    ];

    public function up(): void
    {
        if (!Schema::hasColumn('carga_consolidada_contenedor', 'cubicaje_maximo')) {
            return;
        }

        $actualizados = 0;
        foreach (self::CAMBIOS as $tipo => [$anterior, $vigente]) {
            $actualizados += DB::table('carga_consolidada_contenedor')
                ->where('tipo_contenedor', $tipo)
                ->where('cubicaje_maximo', $anterior)
                ->where('estado_china', '!=', 'COMPLETADO')
                ->update(['cubicaje_maximo' => $vigente]);
        }

        if ($actualizados > 0) {
            app(CargaConsolidadaCacheService::class)->invalidateModule();
        }
        echo "  Cubicaje actualizado en {$actualizados} consolidados abiertos.".PHP_EOL;
    }

    public function down(): void
    {
        // Sin reversa: no se distingue un valor corregido de uno guardado con el máximo vigente.
    }
};
