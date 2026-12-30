<?php

namespace Tests\Unit;

use App\Models\CargaConsolidada\Contenedor;
use App\Services\CargaConsolidada\ConsolidadoFiltrosService;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Embarcados: los anteriores al control de etapas (#20-2026) se ven como CERRADO. */
class EstadoMostradoConsolidadoTest extends TestCase
{
    #[DataProvider('casos')]
    public function test_la_tabla_y_el_filtro_usan_la_misma_regla(string $desde, string $estado, ?string $cierre, ?string $cerradoAt, string $esperado): void
    {
        config([
            'china_billing.pendientes_desde' => $desde,
            'database.default' => 'estado_mostrado',
            'database.connections.estado_mostrado' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        ]);
        $datos = ['estado_china' => $estado, 'f_cierre' => $cierre, 'china_cerrado_at' => $cerradoAt];
        $fila = DB::selectOne(
            'SELECT ' . ConsolidadoFiltrosService::estadoMostradoSql() . ' AS valor FROM (SELECT ? AS estado_china, ? AS f_cierre, ? AS china_cerrado_at) t',
            array_values($datos)
        );

        $this->assertSame($esperado, ConsolidadoFiltrosService::estadoMostrado((new Contenedor())->forceFill($datos)));
        $this->assertSame($esperado, $fila->valor);
    }

    /** @return array<string, array{string, string, string|null, string|null, string}> */
    public static function casos(): array
    {
        return [
            '19B: antes del corte' => ['2026-10-01', 'COMPLETADO', '2026-09-25', null, 'CERRADO'],
            '20: desde el corte, faltan etapas' => ['2026-10-01', 'COMPLETADO', '2026-10-16', null, 'COMPLETADO'],
            '20: con las 3 etapas' => ['2026-10-01', 'COMPLETADO', '2026-10-16', '2026-11-28 10:00:00', 'CERRADO'],
            'antiguo aún abierto' => ['2026-10-01', 'RECIBIENDO', '2026-09-25', null, 'RECIBIENDO'],
            'sin fecha de cierre' => ['2026-10-01', 'COMPLETADO', null, null, 'COMPLETADO'],
            'sin corte' => ['', 'COMPLETADO', '2026-09-25', null, 'COMPLETADO'],
        ];
    }
}
