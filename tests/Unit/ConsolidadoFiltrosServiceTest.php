<?php

namespace Tests\Unit;

use App\Services\CargaConsolidada\ConsolidadoFiltrosService as ConsolidadoFiltros;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

class ConsolidadoFiltrosServiceTest extends TestCase
{
    public function test_acepta_listas_comas_y_valor_unico(): void
    {
        $request = Request::create('/x', 'GET', [
            'anio' => ['2026', '2027', '2026'],
            'id_pais' => '3,4',
            'empresa' => 'GENUINO',
            'estado_china' => 'todos',
            'mes' => 'enero,Diciembre',
        ]);

        $this->assertSame([
            'anio' => ['2026', '2027'],
            'id_pais' => ['3', '4'],
            'empresa' => ['GENUINO'],
            'estado_china' => [],
            'mes' => ['ENERO', 'DICIEMBRE'],
        ], ConsolidadoFiltros::seleccion($request));
    }

    public function test_traduce_los_estados_en_ingles_del_almacen(): void
    {
        $request = Request::create('/x', 'GET', ['estado_china' => ['WAITING', 'receiving', 'PENDIENTE']]);

        $this->assertSame(['PENDIENTE', 'RECIBIENDO'], ConsolidadoFiltros::seleccion($request)['estado_china']);
    }

    public function test_alias_year_y_company(): void
    {
        $request = Request::create('/x', 'GET', ['year' => '2025', 'company' => 'X']);

        $seleccion = ConsolidadoFiltros::seleccion($request);
        $this->assertSame(['2025'], $seleccion['anio']);
        $this->assertSame(['X'], $seleccion['empresa']);
    }

    public function test_ordena_los_meses_por_calendario(): void
    {
        $this->assertSame(0, ConsolidadoFiltros::ordenMes('enero'));
        $this->assertSame(8, ConsolidadoFiltros::ordenMes('SEPTIEMBRE'));
        $this->assertSame(11, ConsolidadoFiltros::ordenMes(' DICIEMBRE '));
        $this->assertSame(99, ConsolidadoFiltros::ordenMes('X'));
    }

    public function test_lee_la_carga_como_se_muestra(): void
    {
        $this->assertSame(['numero' => '24', 'parte' => '', 'anio' => 2026], ConsolidadoFiltros::busquedaCarga('CARGA CONSOLIDADA #24-2026'));
        $this->assertSame(['numero' => '19', 'parte' => 'A', 'anio' => 2026], ConsolidadoFiltros::busquedaCarga('consolidado #19a-2026'));
        $this->assertSame(['numero' => '24', 'parte' => '', 'anio' => null], ConsolidadoFiltros::busquedaCarga('#24'));
        $this->assertNull(ConsolidadoFiltros::busquedaCarga('PRO MUNDO'));
    }
}
