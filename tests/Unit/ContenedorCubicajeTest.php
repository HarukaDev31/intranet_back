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
        $this->assertSame(28.0, ContenedorCubicaje::cbmDeTipo('20 GP'));
        $this->assertSame(100.0, ContenedorCubicaje::progreso(28, 28));
        $this->assertLessThan(100, ContenedorCubicaje::progreso(28, ContenedorCubicaje::DEFAULT_CBM));
    }

    public function test_opciones_salen_con_etiqueta_y_valor(): void
    {
        $opciones = ContenedorCubicaje::opciones();
        $this->assertNotEmpty($opciones);
        $this->assertSame('20 GP', $opciones[1]['value']);
        $this->assertStringContainsString('CBM', $opciones[1]['label']);
    }
}
