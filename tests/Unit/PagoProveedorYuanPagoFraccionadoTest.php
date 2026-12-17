<?php

namespace Tests\Unit;

use App\Services\PagoProveedor\PagoProveedorYuanService;
use PHPUnit\Framework\TestCase;

class PagoProveedorYuanPagoFraccionadoTest extends TestCase
{
    public function test_pago_30_70_reparte_los_yuanes(): void
    {
        $pagos = [
            ['numero' => 1, 'porcentaje' => 30.0, 'carga' => 1041.26],
            ['numero' => 2, 'porcentaje' => 70.0, 'carga' => 2429.59],
        ];

        $this->assertSame(6966.0, PagoProveedorYuanService::yuanDelPago(23220.0, $pagos, 1));
        $this->assertSame(16254.0, PagoProveedorYuanService::yuanDelPago(23220.0, $pagos, 2));
    }

    public function test_los_dos_pagos_suman_el_total(): void
    {
        $pagos = [['porcentaje' => 30.0], ['porcentaje' => 70.0]];
        $primero = PagoProveedorYuanService::yuanDelPago(1000.01, $pagos, 1);
        $segundo = PagoProveedorYuanService::yuanDelPago(1000.01, $pagos, 2);

        $this->assertEqualsWithDelta(1000.01, $primero + $segundo, 0.001);
    }

    public function test_un_solo_pago_es_el_total(): void
    {
        $this->assertSame(23220.0, PagoProveedorYuanService::yuanDelPago(23220.0, [['numero' => 1, 'porcentaje' => 100.0]], 1));
        $this->assertSame(23220.0, PagoProveedorYuanService::yuanDelPago(23220.0, [], 1));
    }

    public function test_yuan_ya_pagado_se_respeta_al_cambiar_la_carga(): void
    {
        $pagos = [
            ['numero' => 1, 'porcentaje' => 35.0, 'yuan' => 70.0],
            ['numero' => 2, 'porcentaje' => 65.0],
        ];

        $this->assertSame(70.0, PagoProveedorYuanService::yuanDelPago(200.0, $pagos, 1));
        $this->assertSame(130.0, PagoProveedorYuanService::yuanDelPago(200.0, $pagos, 2));
    }

    public function test_sin_porcentaje_usa_la_proporcion_de_la_carga(): void
    {
        $pagos = [['carga' => 500.0], ['carga' => 1500.0]];

        $this->assertSame(250.0, PagoProveedorYuanService::yuanDelPago(1000.0, $pagos, 1));
        $this->assertSame(750.0, PagoProveedorYuanService::yuanDelPago(1000.0, $pagos, 2));
    }
}
