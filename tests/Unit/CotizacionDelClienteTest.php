<?php

namespace Tests\Unit;

use App\Models\CargaConsolidada\Cotizacion;
use App\Models\User;
use App\Services\Clientes\CotizacionDelCliente;
use App\Support\Phone\CountryPhoneHelper;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CotizacionDelClienteTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        CountryPhoneHelper::resetCache();
        Schema::shouldReceive('hasTable')->andReturn(false);
    }

    protected function tearDown(): void
    {
        CountryPhoneHelper::resetCache();
        parent::tearDown();
    }

    public function test_reconoce_al_dueno_por_correo_documento_o_telefono(): void
    {
        $user = $this->usuario(['email' => 'ana@example.test', 'dni' => '40000001', 'whatsapp' => '+987 654 321']);

        $this->assertTrue($this->pertenece(['correo' => ' ANA@example.test '], $user));
        $this->assertTrue($this->pertenece(['documento' => '40000001', 'organizacion_id' => 1], $user));
        $this->assertTrue($this->pertenece(['telefono' => '987-654-321'], $user));
    }

    public function test_no_muestra_cotizaciones_de_otros_clientes(): void
    {
        $user = $this->usuario(['email' => 'ana@example.test', 'dni' => '40000001', 'whatsapp' => '987654321']);

        $this->assertFalse($this->pertenece(['correo' => 'beto@example.test', 'documento' => '40000002', 'telefono' => '911111111'], $user));
        $this->assertFalse($this->pertenece(['telefono' => '87654321'], $user));
        $this->assertFalse($this->pertenece(['correo' => 'ana@example.test', 'organizacion_id' => 2], $user));
    }

    public function test_los_datos_vacios_no_coinciden(): void
    {
        $this->assertFalse($this->pertenece(['correo' => '', 'documento' => null, 'telefono' => ''], $this->usuario([])));
    }

    private function usuario(array $datos): User
    {
        return (new User())->forceFill($datos);
    }

    private function pertenece(array $datos, User $user): bool
    {
        return CotizacionDelCliente::pertenece((new Cotizacion())->forceFill($datos), $user);
    }
}
