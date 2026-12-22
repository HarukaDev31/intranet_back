<?php

namespace Tests\Unit;

use App\Support\CargaConsolidada\FiltroEstadoProveedor;
use PHPUnit\Framework\TestCase;

class FiltroEstadoProveedorTest extends TestCase
{
    public function test_acepta_uno_varios_o_ninguno(): void
    {
        $this->assertSame(['NC'], FiltroEstadoProveedor::valores('NC'));
        $this->assertSame(['NC', 'NO LOADED'], FiltroEstadoProveedor::valores('NC,NO LOADED'));
        $this->assertSame(['R', 'C'], FiltroEstadoProveedor::valores(['R', 'C', 'R']));
        $this->assertSame([], FiltroEstadoProveedor::valores('todos'));
        $this->assertSame([], FiltroEstadoProveedor::valores(null));
    }
}
