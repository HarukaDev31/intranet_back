<?php

namespace Tests\Unit;

use App\Services\Clientes\SeguimientoImportacionService;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use PHPUnit\Framework\TestCase;

class SeguimientoImportacionServiceTest extends TestCase
{
    private function armar(array $cotizacion = [], array $contenedor = [], array $pagos = [], $documentos = false, $provincia = null)
    {
        $pasos = (new SeguimientoImportacionService())->armar(
            (object) array_merge([
                'monto' => 100, 'logistica_final' => 0, 'impuestos_final' => 0,
                'cargo_entrega_pdf_firmado_url' => null,
            ], $cotizacion),
            (object) array_merge([
                'carga' => '20', 'f_cierre' => '2026-10-01', 'created_at' => null, 'lista_embarque_url' => null, 'lista_embarque_uploaded_at' => null,
                'fecha_zarpe' => null, 'naviera' => null, 'fecha_declaracion' => null, 'canal_control' => null,
                'fecha_arribo' => null, 'f_puerto' => null, 'fecha_levante' => null,
            ], $contenedor),
            new Collection(array_map(function ($pago) {
                return (object) array_merge(['status' => 'CONFIRMADO', 'payment_date' => '2026-12-01', 'confirmation_date' => null], $pago);
            }, $pagos)),
            null,
            $documentos,
            null,
            $provincia,
            '2026-12-28'
        );

        return array_column($pasos, null, 'key');
    }

    public function test_orden_de_los_diez_pasos()
    {
        $this->assertSame([
            'carga_recibida', 'pago_servicio', 'llenado_de_contenedor', 'zarpe', 'en_trayecto',
            'declaracion_aduanera', 'pago_tributos', 'arribo', 'levante', 'entregado',
        ], array_keys($this->armar()));
    }

    public function test_pagos_separados_por_concepto_y_sin_delivery()
    {
        $pasos = $this->armar(['logistica_final' => 200, 'impuestos_final' => 50], [], [
            ['id_concept' => 1, 'monto' => 200],
            ['id_concept' => 2, 'monto' => 40, 'status' => 'PENDIENTE'],
            ['id_concept' => 3, 'monto' => 500],
        ]);

        $this->assertSame('COMPLETADO', $pasos['pago_servicio']['status']);
        $this->assertSame('PENDIENTE', $pasos['pago_tributos']['status']);
    }

    public function test_servicio_usa_monto_si_no_hay_logistica_final_y_sin_confirmar()
    {
        $pasos = $this->armar(['monto' => 100, 'logistica_final' => null], [], [
            ['id_concept' => 1, 'monto' => 100, 'status' => 'PENDIENTE'],
        ]);

        $this->assertSame('COMPLETADO', $pasos['pago_servicio']['status']);
        $this->assertSame('Tu pago ha sido recibido, pero aún no ha sido confirmado', $pasos['pago_servicio']['description']);
    }

    public function test_tributos_en_cero_queda_pendiente()
    {
        $pasos = $this->armar([], [], [['id_concept' => 2, 'monto' => 10]]);

        $this->assertSame('PENDIENTE', $pasos['pago_tributos']['status']);
    }

    public function test_declaracion_se_completa_con_documentos_y_no_con_la_fecha()
    {
        $conFecha = $this->armar([], ['fecha_declaracion' => '2026-12-01']);
        $conDocumentos = $this->armar([], [], [], true);

        $this->assertSame('PENDIENTE', $conFecha['declaracion_aduanera']['status']);
        $this->assertSame('COMPLETADO', $conDocumentos['declaracion_aduanera']['status']);
        $this->assertSame('-', $conDocumentos['declaracion_aduanera']['date']);
    }

    public function test_f_puerto_se_muestra_pero_no_completa_sin_zarpe()
    {
        $sinZarpe = $this->armar([], ['f_puerto' => '2026-12-01 00:00:00']);
        $conZarpe = $this->armar([], ['f_puerto' => '2026-12-01 00:00:00', 'fecha_zarpe' => Carbon::parse('2026-11-01')]);

        $this->assertSame('PENDIENTE', $sinZarpe['arribo']['status']);
        $this->assertSame('2026-12-01', $sinZarpe['arribo']['date']->format('Y-m-d'));
        $this->assertSame('COMPLETADO', $conZarpe['arribo']['status']);
    }

    public function test_entregado_por_constancia_de_provincia_o_cargo_firmado()
    {
        $provincia = $this->armar([], [], [], false, (object) ['created_at' => '2026-12-20 10:00:00']);
        $firmado = $this->armar(['cargo_entrega_pdf_firmado_url' => 'cargo.pdf']);

        $this->assertSame('2026-12-20 10:00:00', $provincia['entregado']['date']);
        $this->assertSame('COMPLETADO', $firmado['entregado']['status']);
        $this->assertSame('PENDIENTE', $this->armar()['entregado']['status']);
    }

    public function test_solo_las_historicas_de_2025_salen_entregadas_sin_constancia()
    {
        $historica = $this->armar([], ['carga' => '6', 'f_cierre' => Carbon::parse('2025-05-01')]);
        $nueva = $this->armar([], ['carga' => '1', 'f_cierre' => '2027-01-10']);

        $this->assertSame('COMPLETADO', $historica['entregado']['status']);
        $this->assertSame('PENDIENTE', $nueva['entregado']['status']);
    }
}
