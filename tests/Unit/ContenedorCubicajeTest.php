<?php

namespace Tests\Unit;

use App\Services\CargaConsolidada\ContenedorCubicaje;
use App\Services\ChinaCaja\ChinaContainerRules;
use PHPUnit\Framework\TestCase;

class ContenedorCubicajeTest extends TestCase
{
    public function test_tipos_de_china_tienen_cubicaje_maximo(): void
    {
        foreach (ChinaContainerRules::CONTAINER_TYPES as $tipo) {
            $this->assertArrayHasKey($tipo, ContenedorCubicaje::CBM_POR_TIPO);
            $this->assertGreaterThan(0, ContenedorCubicaje::cbmDeTipo($tipo));
        }
    }

    public function test_un_20_gp_llena_antes_que_el_maximo_de_67(): void
    {
        $this->assertSame(27.0, ContenedorCubicaje::cbmDeTipo('20 GP'));
        $this->assertSame(57.0, ContenedorCubicaje::cbmDeTipo('40 ST'));
        $this->assertSame(100.0, ContenedorCubicaje::progreso(27, 27));
        $this->assertLessThan(100, ContenedorCubicaje::progreso(27, ContenedorCubicaje::DEFAULT_CBM));
    }

    public function test_opciones_salen_con_etiqueta_y_valor(): void
    {
        $opciones = ContenedorCubicaje::opciones();
        $this->assertNotEmpty($opciones);
        $this->assertSame('20 pies', $opciones[0]['value']);
        $this->assertSame('20 pies · 27 CBM', $opciones[0]['label']);
        $this->assertSame('40 pies', $opciones[1]['value']);
        $this->assertSame('40 pies · 57 CBM', $opciones[1]['label']);
        $this->assertSame('40 HQ', $opciones[2]['value']);
        $this->assertSame('40 HQ · 67 CBM', $opciones[2]['label']);
        $this->assertSame(27.0, ContenedorCubicaje::cbmDeTipo('20 pies'));
        $this->assertSame(57.0, ContenedorCubicaje::cbmDeTipo('40 pies'));
        $this->assertSame(67.0, ContenedorCubicaje::cbmDeTipo('40 HQ'));
    }
}
