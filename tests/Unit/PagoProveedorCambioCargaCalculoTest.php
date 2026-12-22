<?php

namespace Tests\Unit;

use App\Services\PagoProveedor\PagoProveedorCambioCargaCalculo;
use PHPUnit\Framework\TestCase;

class PagoProveedorCambioCargaCalculoTest extends TestCase
{
    private PagoProveedorCambioCargaCalculo $calculo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->calculo = new PagoProveedorCambioCargaCalculo();
    }

    public function test_pago2_sube_y_cambia_de_tramo(): void
    {
        $r = $this->calculo->pago2($this->basePago2(28000, 6.95));
        $this->assertTrue($r['ok']);
        $this->assertSame(23800.0, $r['pago2']);
        $this->assertSame(3424.46, $r['pago2_usd']);
        $this->assertSame(90.0, $r['bancaria_nueva']);
        $this->assertSame(PagoProveedorCambioCargaCalculo::RESULT_COLLECT, $r['tipo']);
        $this->assertSame(3064.46, $r['monto']);
        $this->assertSame(4024.46, $r['valor_usd']);
    }

    public function test_pago2_baja_reembolso_aproximado(): void
    {
        $r = $this->calculo->pago2($this->basePago2(5600, 6.95));
        $this->assertSame(1400.0, $r['pago2']);
        $this->assertSame(201.44, $r['pago2_usd']);
        $this->assertSame(PagoProveedorCambioCargaCalculo::RESULT_REFUND, $r['tipo']);
        $this->assertSame(198.56, $r['monto']);
    }

    public function test_reembolso_exacto_con_tipo_de_cambio_real(): void
    {
        $exacto = $this->calculo->reembolsoExacto(198.56, -4.44, 1);
        $this->assertSame(194.12, $exacto['exacto']);
        $this->assertFalse($exacto['a_cobrar']);
        $igual = $this->calculo->reembolsoExacto(198.56, 0.0, 1);
        $this->assertSame(198.56, $igual['exacto']);
    }

    public function test_pago2_igual_a_lo_pagado(): void
    {
        $r = $this->calculo->pago2($this->basePago2(4200, 0));
        $this->assertSame(PagoProveedorCambioCargaCalculo::RESULT_CANCEL, $r['tipo']);
        $this->assertSame(430.0, $r['monto']);
        $this->assertSame(30.0, $r['admin_nueva']);
    }

    public function test_pago2_menor_a_lo_pagado(): void
    {
        $r = $this->calculo->pago2($this->basePago2(3000, 6.95));
        $this->assertFalse($r['ok']);
        $this->assertTrue($r['below_paid']);
    }

    public function test_cuota2_dolares(): void
    {
        $sube = $this->calculo->cuota2($this->baseCuota(8000));
        $this->assertSame(5000.0, $sube['cuota2']);
        $this->assertSame(120.0, $sube['bancaria_nueva']);
        $this->assertSame(5150.0, $sube['total_nuevo']);

        $tramo = $this->calculo->cuota2($this->baseCuota(13000));
        $this->assertSame(150.0, $tramo['bancaria_nueva']);
        $this->assertSame(10180.0, $tramo['total_nuevo']);

        $baja = $this->calculo->cuota2($this->baseCuota(5000));
        $this->assertSame(100.0, $baja['bancaria_nueva']);
        $this->assertSame(2130.0, $baja['total_nuevo']);

        $igual = $this->calculo->cuota2($this->baseCuota(3000));
        $this->assertSame(PagoProveedorCambioCargaCalculo::RESULT_CANCEL, $igual['tipo']);
    }

    public function test_cuota2_yuanes(): void
    {
        $r = $this->calculo->cuota2([
            'moneda' => 'RMB',
            'valor_antes' => 10000,
            'valor_nuevo' => 12000,
            'cuota1' => 4000,
            'cuota1_usd' => 571.43,
            'cuota2_usd_antes' => 857.14,
            'tc_hoy' => 7,
            'bancaria_cuota2_antes' => 50,
            'admin_cuota2' => 30,
            'cobra_bancaria' => true,
            'total_cuota2_antes' => 937.14,
        ]);
        $this->assertTrue($r['ok']);
        $this->assertSame(8000.0, $r['cuota2']);
        $this->assertSame(1142.86, $r['cuota2_usd']);
        $this->assertSame(1222.86, $r['total_nuevo']);
    }

    public function test_envio_compartido_cobra_diferencia_de_tramo(): void
    {
        $r = $this->calculo->pago2([
            'moneda' => 'RMB',
            'valor_antes' => 7000,
            'valor_nuevo' => 28000,
            'pago1' => 4200,
            'pago1_usd' => 600,
            'pago2_usd_antes' => 400,
            'valor_usd_antes' => 1000,
            'tc_hoy' => 6.95,
            'bancaria_antes' => 0,
            'admin_antes' => 60,
            'cobra_bancaria' => true,
            'cobra_admin' => true,
            'bancaria_incluida' => true,
            'envio_usd' => 2000,
            'envio_usd_antes' => 2000,
        ]);
        $this->assertTrue($r['ok']);
        $this->assertSame(40.0, $r['diff_bancaria']);
    }

    /**
     * @return array<string, mixed>
     */
    private function basePago2(float $nuevo, float $tc): array
    {
        return [
            'moneda' => 'RMB',
            'valor_antes' => 7000,
            'valor_nuevo' => $nuevo,
            'pago1' => 4200,
            'pago1_usd' => 600,
            'pago2_usd_antes' => 400,
            'valor_usd_antes' => 1000,
            'tc_hoy' => $tc,
            'bancaria_antes' => 50,
            'admin_antes' => 60,
            'cobra_bancaria' => true,
            'cobra_admin' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function baseCuota(float $nuevo): array
    {
        return [
            'moneda' => 'USD',
            'valor_antes' => 6000,
            'valor_nuevo' => $nuevo,
            'cuota1' => 3000,
            'cuota1_usd' => 3000,
            'cuota2_usd_antes' => 3000,
            'bancaria_cuota2_antes' => 120,
            'admin_cuota2' => 30,
            'cobra_bancaria' => true,
            'total_cuota2_antes' => 3150,
        ];
    }
}
