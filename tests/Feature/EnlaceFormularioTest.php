<?php

namespace Tests\Feature;

use App\Http\Controllers\Clientes\ComprobanteFormController;
use App\Http\Controllers\Clientes\DeliveryController;
use App\Models\User;
use App\Services\Clientes\EnlaceFormulario;
use App\Support\Organizacion\OrganizacionPortalUrls;
use App\Support\Phone\CountryPhoneHelper;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/** Formularios del portal: el enlace con uuid abre solo la cotización de ese cliente. */
class EnlaceFormularioTest extends TestCase
{
    private const ANA = '11111111-1111-4111-8111-111111111111';
    private const BETO = '22222222-2222-4222-8222-222222222222';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'jwt.secret' => str_repeat('a', 32),
            'database.default' => 'enlace_formulario',
            'database.connections.enlace_formulario' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        ]);
        CountryPhoneHelper::resetCache();
        OrganizacionPortalUrls::forgetCache();
        $this->tables();
        DB::table('carga_consolidada_contenedor')->insert(['id' => 7, 'carga' => '23', 'organizacion_id' => 1]);
        foreach ([1 => ['ANA', self::ANA], 2 => ['BETO', self::BETO]] as $id => [$nombre, $uuid]) {
            DB::table('contenedor_consolidado_cotizacion')->insert([
                'id' => $id, 'uuid' => $uuid, 'nombre' => $nombre, 'id_contenedor' => 7, 'organizacion_id' => 1,
                'estado_cotizador' => 'CONFIRMADO', 'estado_cliente' => 'OK', 'correo' => strtolower($nombre) . '@example.test',
            ]);
            DB::table('contenedor_consolidado_cotizacion_proveedores')->insert([
                'id' => $id, 'id_cotizacion' => $id, 'supplier' => "PROV {$nombre}", 'products' => 'X', 'estados_proveedor' => 'LOADED',
            ]);
        }
    }

    protected function tearDown(): void
    {
        CountryPhoneHelper::resetCache();
        OrganizacionPortalUrls::forgetCache();
        parent::tearDown();
    }

    public function test_el_uuid_abre_solo_esa_cotizacion_con_cualquier_cuenta(): void
    {
        $this->login('contador@example.test');

        $entrega = $this->entrega(self::ANA);
        $this->assertSame(['ANA'], array_column($entrega['data'], 'label'));
        $this->assertSame('PROV ANA', $entrega['data'][0]['mercancias'][0]['proveedor']);
        $this->assertSame('23', $entrega['carga']);
        $this->assertSame([self::ANA], array_column($this->comprobante(self::ANA)['data'], 'value'));
    }

    public function test_el_enlace_antiguo_solo_muestra_lo_de_la_cuenta(): void
    {
        $this->login('ana@example.test');
        $this->assertSame(['ANA'], array_column($this->entrega('7')['data'], 'label'));
        $this->assertSame([self::ANA], array_column($this->comprobante('7')['data'], 'value'));

        $this->login('contador@example.test');
        $this->assertSame([], $this->entrega('7')['data']);
        $this->assertSame([], $this->comprobante('7')['data']);
    }

    public function test_un_uuid_desconocido_o_mal_escrito_no_abre_nada(): void
    {
        $this->login('ana@example.test');
        foreach (['33333333-3333-4333-8333-333333333333', 'abc', '7abc'] as $referencia) {
            $this->assertSame(404, app(DeliveryController::class)->getClientesConsolidado($referencia)->status());
            $this->assertSame(404, app(ComprobanteFormController::class)->getClientes($referencia)->status());
        }
    }

    public function test_no_se_guarda_el_comprobante_de_otro_cliente(): void
    {
        $this->login('ana@example.test');
        $datos = ['importador' => self::BETO, 'tipo_comprobante' => 'BOLETA', 'destino_entrega' => 'Lima', 'nombre_completo' => 'Ana Perez', 'dni_carnet' => '40000001'];

        foreach ([self::ANA, '7'] as $referencia) {
            $this->assertSame(404, app(ComprobanteFormController::class)->store(Request::create('/', 'POST', $datos), $referencia)->status());
        }
        $this->assertSame(0, DB::table('consolidado_comprobante_forms')->count());
    }

    public function test_los_enlaces_llevan_el_uuid(): void
    {
        config(['app.url_clientes' => 'https://portal.test']);
        $referencia = EnlaceFormulario::referencia(self::ANA, 7);

        $this->assertSame('https://portal.test/formulario-entrega/' . self::ANA . '?destino=lima', OrganizacionPortalUrls::formularioEntrega(1, $referencia, 1));
        $this->assertSame('https://portal.test/formulario-comprobante/' . self::ANA, OrganizacionPortalUrls::formularioComprobante(1, $referencia));
        $this->assertSame('7', EnlaceFormulario::referencia(null, 7));
    }

    private function login(string $email): void
    {
        $user = (new User())->forceFill(['id' => 50, 'email' => $email, 'organizacion_id' => 1]);
        JWTAuth::shouldReceive('user')->andReturn($user)->byDefault();
        JWTAuth::shouldReceive('parseToken->authenticate')->andReturn($user)->byDefault();
    }

    private function entrega(string $referencia): array
    {
        return app(DeliveryController::class)->getClientesConsolidado($referencia)->getData(true);
    }

    private function comprobante(string $referencia): array
    {
        return app(ComprobanteFormController::class)->getClientes($referencia)->getData(true);
    }

    private function tables(): void
    {
        Schema::create('carga_consolidada_contenedor', function (Blueprint $t) {
            $t->id();
            $t->string('carga');
            $t->unsignedBigInteger('organizacion_id')->nullable();
            $t->softDeletes();
        });
        Schema::create('contenedor_consolidado_cotizacion', function (Blueprint $t) {
            $t->id();
            foreach (['uuid', 'nombre', 'estado_cotizador', 'estado_cliente', 'correo', 'documento', 'telefono'] as $campo) {
                $t->string($campo)->nullable();
            }
            foreach (['id_contenedor', 'organizacion_id', 'id_cliente_importacion'] as $campo) {
                $t->unsignedBigInteger($campo)->nullable();
            }
            $t->timestamp('delivery_form_registered_at')->nullable();
            $t->softDeletes();
        });
        Schema::create('contenedor_consolidado_cotizacion_proveedores', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('id_cotizacion');
            $t->string('supplier')->nullable();
            $t->string('products')->nullable();
            $t->string('estados_proveedor')->nullable();
            $t->integer('qty_box_china')->nullable();
            $t->integer('qty_pallet_china')->nullable();
        });
        Schema::create('consolidado_delivery_form_lima', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('id_cotizacion');
            $t->unsignedBigInteger('id_range_date')->nullable();
        });
        Schema::create('consolidado_comprobante_forms', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('id_contenedor');
            $t->unsignedBigInteger('id_cotizacion');
            $t->unsignedBigInteger('id_user');
            $t->unsignedBigInteger('distrito_id')->nullable();
        });
        Schema::create('organizacion_portales', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('organizacion_id');
            $t->string('url_clientes')->nullable();
        });
        Schema::create('usuario_datos_facturacion', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('id_user');
            $t->timestamps();
        });
    }
}
