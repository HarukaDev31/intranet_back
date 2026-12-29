<?php

namespace Tests\Feature;

use App\Http\Controllers\CargaConsolidada\CotizacionProveedorController;
use App\Http\Controllers\CargaConsolidada\CustomersController;
use App\Models\Usuario;
use App\Services\ChinaReception\ChinaReceptionRules;
use App\Services\ChinaReception\ChinaReceptionService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/** Seguimiento / Customers: medir por cajas y pallets, y pasar de Pending a Completed. */
class ChinaReceptionTest extends TestCase
{
    private const SUPPLIERS = 'contenedor_consolidado_cotizacion_proveedores';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'jwt.secret' => str_repeat('a', 32),
            'database.default' => 'china_reception',
            'database.connections.china_reception' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        ]);
        Queue::fake();
        Event::fake();
        $this->tables();
        DB::table('organizacion')->insert(['ID_Organizacion' => 1, 'No_Organizacion' => 'Pro Business', 'Nu_Estado' => 1]);
        DB::table('pais')->insert(['ID_Pais' => 1, 'No_Pais' => 'PERU']);
        DB::table('carga_consolidada_contenedor')->insert(['id' => 1, 'carga' => '23', 'id_pais' => 1, 'organizacion_id' => 1, 'empresa' => 0, 'estado_china' => 'RECIBIENDO', 'f_inicio' => '2026-11-01']);
        $this->actingAsRole(Usuario::ROL_ALMACEN_CHINA);
    }

    public function test_el_cliente_pasa_a_completed_solo_con_todos_sus_proveedores_completos(): void
    {
        $this->customer(1, 'JEAN PIERRE', [10 => 'ZARA', 11 => 'LILY']);
        $this->complete(10);

        $this->assertSame(['pending' => 1, 'completed' => 0], $this->list()['tabs']);
        $this->assertSame([[], ['packages', 'documents', 'photos']], array_column($this->list(['tab' => 'pending'])['data'][0]['proveedores'], 'missing'));

        $this->complete(11);
        $this->assertSame(['pending' => 0, 'completed' => 1], $this->list()['tabs']);
        $this->assertCount(0, $this->list(['tab' => 'pending'])['data']);
        $this->assertCount(1, $this->list(['tab' => 'completed'])['data']);

        // Si se borra un archivo, vuelve a Pending.
        DB::table('contenedor_consolidado_almacen_inspection')->where('id_proveedor', 11)->delete();
        $this->assertSame(['pending' => 1, 'completed' => 0], $this->list()['tabs']);
    }

    public function test_buscar_un_proveedor_muestra_solo_ese_y_no_cambia_los_totales(): void
    {
        $this->customer(1, 'JEAN PIERRE', [10 => 'ZARA', 11 => 'LILY']);
        $this->customer(2, 'CARLA', [12 => 'ALEN']);

        $found = $this->list(['search' => 'lily']);
        $this->assertSame([11], array_column($found['data'][0]['proveedores'], 'id'));
        $this->assertSame(2, $found['data'][0]['total_proveedores']);
        $this->assertSame('2', $found['headers']['total_customers']['value']);
        $this->assertCount(2, $this->list(['search' => 'jean'])['data'][0]['proveedores']);
    }

    public function test_guardar_el_panel_actualiza_totales_detalle_y_estado_como_siempre(): void
    {
        $this->customer(1, 'JEAN PIERRE', [10 => 'ZARA']);
        $pallet = ['length' => 1.2, 'width' => 100, 'height' => 150, 'weight' => 300];
        $response = $this->save(['id' => 10, 'recepcion' => json_encode(['qty_box' => 20, 'box_cbm' => 1.5, 'box_kg' => 100, 'qty_pallet' => 1, 'pallets' => [$pallet]])]);

        $this->assertTrue($response['success'], json_encode($response) ?: '');
        $row = DB::table(self::SUPPLIERS)->find(10);
        $this->assertEquals([20, 1, 3.3, 400, 'R'], [$row->qty_box_china, $row->qty_pallet_china, $row->cbm_total_china, $row->peso_china, $row->estados_proveedor]);

        $panel = app(CustomersController::class)->recepcion(1)->getData(true)['data'];
        $this->assertSame('Pro Business', $panel['partner']);
        $this->assertEquals([1.5, 100, 120], [$panel['suppliers'][0]['box_cbm'], $panel['suppliers'][0]['box_kg'], $panel['suppliers'][0]['pallets'][0]['length']]);
        $this->assertSame(['documents', 'photos'], $panel['suppliers'][0]['missing']);
    }

    public function test_no_guarda_pallets_sin_medidas_ni_de_otros_roles(): void
    {
        $this->customer(1, 'JEAN PIERRE', [10 => 'ZARA']);
        $bad = ['id' => 10, 'recepcion' => ['qty_box' => 5, 'qty_pallet' => 1, 'pallets' => [['length' => 100]]]];
        $this->assertStringContainsString('pallet 1', $this->save($bad)['message']);

        $this->actingAsRole(Usuario::ROL_COORDINACION);
        $this->assertFalse($this->save(['id' => 10, 'recepcion' => ['qty_box' => 5]])['success']);
        $this->assertEquals(0, DB::table(self::SUPPLIERS)->where('id', 10)->value('qty_box_china'));
        $this->assertSame(0, DB::table('china_supplier_receptions')->count());
    }

    public function test_el_panel_no_muestra_clientes_de_otra_organizacion(): void
    {
        $this->customer(1, 'JEAN PIERRE', [10 => 'ZARA']);
        $this->actingAsRole(Usuario::ROL_ALMACEN_CHINA, [2]);
        $this->assertSame(404, app(CustomersController::class)->recepcion(1)->getStatusCode());
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function list(array $query = []): array
    {
        $response = app(CustomersController::class)->index(new Request($query))->getData(true);
        $this->assertTrue($response['success']);

        return $response;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function save(array $data): array
    {
        return app(CotizacionProveedorController::class)->updateProveedorData(new Request($data))->getData(true);
    }

    /** @param array<int, string> $suppliers */
    private function customer(int $id, string $name, array $suppliers): void
    {
        DB::table('contenedor_consolidado_cotizacion')->insert(['id' => $id, 'id_contenedor' => 1, 'nombre' => $name, 'telefono' => '519'.$id, 'estado_cotizador' => 'CONFIRMADO']);
        foreach ($suppliers as $supplierId => $supplier) {
            DB::table(self::SUPPLIERS)->insert(['id' => $supplierId, 'id_cotizacion' => $id, 'id_contenedor' => 1, 'supplier' => $supplier, 'code_supplier' => 'PE-'.$supplierId, 'estados_proveedor' => 'WAIT']);
        }
    }

    private function complete(int $supplierId): void
    {
        $reception = ChinaReceptionRules::normalize(['qty_box' => 2, 'box_cbm' => 0.5, 'box_kg' => 20]);
        DB::table(self::SUPPLIERS)->where('id', $supplierId)->update(ChinaReceptionRules::totals($reception));
        app(ChinaReceptionService::class)->store($supplierId, $reception, 1);
        foreach (['contenedor_consolidado_almacen_documentacion', 'contenedor_consolidado_almacen_inspection'] as $table) {
            DB::table($table)->insert(['id_proveedor' => $supplierId, 'file_name' => 'a.pdf', 'file_path' => 'x/a.pdf']);
        }
    }

    /** @param array<int, int> $organizations */
    private function actingAsRole(string $role, array $organizations = [1]): void
    {
        $user = \Mockery::mock(Usuario::class)->makePartial();
        $user->shouldReceive('getNombreGrupo')->andReturn($role);
        $user->shouldReceive('organizacionesPermitidas')->andReturn($organizations);
        $user->shouldReceive('getIdUsuario')->andReturn(9);
        $auth = \Mockery::mock();
        $auth->shouldReceive('parseToken->authenticate')->andReturn($user);
        JWTAuth::swap($auth);
    }

    private function tables(): void
    {
        $make = function (string $name, array $columns, string $key = 'id'): void {
            Schema::create($name, function (Blueprint $table) use ($columns, $key): void {
                $table->increments($key);
                foreach ($columns as $column) {
                    $table->string($column)->nullable();
                }
            });
        };
        $make('organizacion', ['No_Organizacion', 'Nu_Estado'], 'ID_Organizacion');
        $make('pais', ['No_Pais'], 'ID_Pais');
        $make('grupo', ['No_Grupo'], 'ID_Grupo');
        $make('grupo_usuario', ['ID_Grupo', 'ID_Usuario']);
        $make('usuario', ['No_Nombres_Apellidos'], 'ID_Usuario');
        $make('carga_consolidada_contenedor', ['carga', 'id_pais', 'organizacion_id', 'empresa', 'estado', 'estado_china', 'f_inicio', 'lista_embarque_url', 'deleted_at', 'updated_at']);
        $make('contenedor_consolidado_cotizacion', ['uuid', 'id_contenedor', 'id_cliente_importacion', 'nombre', 'telefono', 'documento', 'estado_cotizador', 'estado_resumen', 'volumen', 'volumen_china', 'organizacion_id', 'deleted_at', 'updated_at']);
        $make('contenedor_consolidado_almacen_documentacion', ['id_proveedor', 'id_cotizacion', 'file_name', 'file_path', 'file_size']);
        $make('contenedor_consolidado_almacen_inspection', ['id_proveedor', 'id_cotizacion', 'file_name', 'file_path', 'file_size', 'send_status']);
        Schema::create(self::SUPPLIERS, function (Blueprint $table): void {
            $table->increments('id');
            foreach (['id_cotizacion', 'id_contenedor', 'organizacion_id', 'products', 'supplier', 'code_supplier', 'supplier_phone', 'estados', 'estados_proveedor', 'tipo_rotulado', 'arrive_date', 'arrive_date_china', 'updated_at', 'created_at'] as $column) {
                $table->string($column)->nullable();
            }
            foreach (['qty_box', 'qty_box_china', 'qty_pallet_china', 'cbm_total', 'cbm_imo', 'cbm_total_china', 'peso', 'peso_china'] as $column) {
                $table->decimal($column, 12, 3)->default(0);
            }
        });
        (require database_path('migrations/2026_12_29_100000_create_china_reception_tables.php'))->up();
    }
}
