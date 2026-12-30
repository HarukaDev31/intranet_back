<?php

namespace Tests\Feature;

use App\Http\Controllers\CargaConsolidada\CotizacionProveedorController;
use App\Http\Controllers\CargaConsolidada\CustomersController;
use App\Models\Usuario;
use App\Services\CargaConsolidada\CustomersHeadersService;
use App\Services\CargaConsolidada\RotuladoPdfService;
use App\Services\ChinaReception\ChinaReceptionRules;
use App\Services\ChinaReception\ChinaReceptionService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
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

    public function test_filtra_por_carga_y_mantiene_el_orden_de_los_proveedores(): void
    {
        DB::table('carga_consolidada_contenedor')->insert(['id' => 2, 'carga' => '24', 'id_pais' => 1, 'organizacion_id' => 1, 'empresa' => 0, 'estado_china' => 'RECIBIENDO', 'f_inicio' => '2026-12-01']);
        $this->customer(1, 'JEAN PIERRE', [12 => 'ZARA', 10 => 'LILY', 11 => 'ALEN']);
        $this->customer(2, 'CARLA', [20 => 'WILLIAM'], 2);

        $all = $this->list();
        $this->assertSame(['#24-2026', '#23-2026'], array_column($all['cargas'], 'label'));
        $found = $this->list(['id_carga' => 1]);
        $this->assertSame([1], array_column($found['data'], 'id'));
        $this->assertSame([10, 11, 12], array_column($found['data'][0]['proveedores'], 'id'));
        $this->assertSame(['pending' => 1, 'completed' => 0], $found['tabs']);
        $this->assertCount(2, $found['cargas']);
    }

    public function test_guardar_el_panel_actualiza_totales_detalle_y_estado_como_siempre(): void
    {
        $this->customer(1, 'JEAN PIERRE', [10 => 'ZARA']);
        $pallet = ['length' => 1.2, 'width' => 100, 'height' => 150, 'weight' => 300];
        $response = $this->save(['id' => 10, 'recepcion' => json_encode(['qty_box' => 20, 'box_cbm' => 1.5, 'box_kg' => 100, 'qty_pallet' => 1, 'pallets' => [$pallet]])]);

        $this->assertTrue($response['success'], json_encode($response) ?: '');
        $row = DB::table(self::SUPPLIERS)->where('id', 10)->first();
        $this->assertNotNull($row);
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

    public function test_el_detalle_de_un_consolidado_embarcado_trae_sus_clientes_bl_y_totales(): void
    {
        $this->customer(1, 'JEAN PIERRE', [10 => 'ZARA', 11 => 'LILY']);
        DB::table('carga_consolidada_contenedor')->insert(['id' => 2, 'carga' => '24', 'id_pais' => 1, 'organizacion_id' => 1, 'empresa' => 0, 'estado_china' => 'COMPLETADO', 'f_inicio' => '2026-10-01']);
        $this->customer(2, 'CARLA', [12 => 'ALEN'], 2);
        DB::table(self::SUPPLIERS)->where('id', 10)->update(['cbm_total' => 2, 'cbm_total_china' => 1.5]);
        DB::table(self::SUPPLIERS)->where('id', 11)->update(['cbm_total' => 1, 'cbm_imo' => 0.5]);
        DB::table('china_container_stages')->insert(['container_id' => 2, 'bl_consignee' => 'ACME', 'bl_description' => "A | 1111\nB | 2222\nC | 3333", 'bl_official_path' => 'x/bl.pdf', 'bl_official_name' => 'BL.pdf']);

        $this->assertSame(['JEAN PIERRE'], array_column($this->list()['data'], 'nombre'));
        $shipped = $this->list(['id_contenedor' => 2]);
        $this->assertSame(['CARLA'], array_column($shipped['data'], 'nombre'));
        $this->assertSame(['#24-2026', true, true], [$shipped['container']['label'], $shipped['container']['closed'], $shipped['container']['bl']['ready']]);
        $this->assertSame([null, null, null, 'BL.pdf'], array_map(fn (array $doc) => $doc['file']['name'] ?? null, $shipped['container']['documents']));

        $open = $this->list(['id_contenedor' => 1]);
        $this->assertSame(['3.500', '1.500'], [$open['headers']['cbm_pais']['value'], $open['headers']['cbm_warehouse']['value']]);
        $this->assertEquals(['peru' => 3.5, 'china' => 1.5], (new CustomersHeadersService())->cbmPorContenedor([1])[1]);
        $this->assertSame([10], array_column($this->list(['id_contenedor' => 1, 'medido' => 'si'])['data'][0]['proveedores'], 'id'));
        $this->assertSame([11], array_column($this->list(['id_contenedor' => 1, 'medido' => 'no'])['data'][0]['proveedores'], 'id'));
    }

    public function test_otro_documento_se_agrega_y_se_elimina_solo_desde_china(): void
    {
        Storage::fake('public');
        config(['object_storage.upload_disk' => 'public']);
        $controller = app(CustomersController::class);
        $file = UploadedFile::fake()->create('lista.pdf', 12);
        $request = Request::create('/', 'POST', ['label' => 'Certificado'], [], ['file' => $file]);
        $added = $controller->agregarDocumento($request, 1)->getData(true);

        $this->assertTrue($added['success'], json_encode($added) ?: '');
        $this->assertSame(['other', 'Certificado', 'lista.pdf'], [$added['data']['documents'][4]['key'], $added['data']['documents'][4]['label'], $added['data']['documents'][4]['file']['name']]);

        $id = $added['data']['documents'][4]['id'];
        $this->actingAsRole(Usuario::ROL_COORDINACION);
        $this->assertSame(403, app(CustomersController::class)->eliminarDocumento(1, $id)->getStatusCode());
        $this->actingAsRole(Usuario::ROL_ENCARGADO_CHINA);
        $this->assertCount(4, app(CustomersController::class)->eliminarDocumento(1, $id)->getData(true)['data']['documents']);
    }

    public function test_shipping_mark_baja_el_rotulado_del_proveedor_sin_avisar(): void
    {
        $this->customer(1, 'JEAN PIERRE', [10 => 'ZARA']);
        $code = (string) DB::table(self::SUPPLIERS)->where('id', 10)->value('code_supplier');
        $this->app->instance(RotuladoPdfService::class, new class extends RotuladoPdfService
        {
            public function buildHtmlForCotizacion($cliente, $supplierCode, $carga, $cotizacion = null)
            {
                return implode('|', [$cliente, $supplierCode, $carga]);
            }

            public function renderPdf($htmlContent)
            {
                return $htmlContent;
            }
        });

        $response = app(CustomersController::class)->shippingMark(10);
        $this->assertSame([200, 'application/pdf', 'JEAN PIERRE|'.$code.'|23'], [$response->getStatusCode(), $response->headers->get('Content-Type'), $response->getContent()]);
        $this->assertSame(404, app(CustomersController::class)->shippingMark(999)->getStatusCode());
        Queue::assertNothingPushed();

        $this->actingAsRole(Usuario::ROL_COORDINACION);
        $this->assertSame(403, app(CustomersController::class)->shippingMark(10)->getStatusCode());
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
    private function customer(int $id, string $name, array $suppliers, int $container = 1): void
    {
        DB::table('contenedor_consolidado_cotizacion')->insert(['id' => $id, 'id_contenedor' => $container, 'nombre' => $name, 'telefono' => '519'.$id, 'estado_cotizador' => 'CONFIRMADO']);
        foreach ($suppliers as $supplierId => $supplier) {
            DB::table(self::SUPPLIERS)->insert(['id' => $supplierId, 'id_cotizacion' => $id, 'id_contenedor' => $container, 'supplier' => $supplier, 'code_supplier' => 'PE-'.$supplierId, 'estados_proveedor' => 'WAIT']);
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
        $make('china_container_stages', ['container_id', 'bl_consignee', 'bl_description', 'bl_draft_path', 'bl_draft_name', 'bl_official_path', 'bl_official_name']);
        $make('china_container_documents', ['container_id', 'kind', 'label', 'name', 'path', 'size', 'uploaded_by', 'created_at', 'updated_at']);
        $make('pais_flags', ['id_pais', 'iso2']);
        $make('grupo', ['No_Grupo'], 'ID_Grupo');
        $make('grupo_usuario', ['ID_Grupo', 'ID_Usuario']);
        $make('usuario', ['No_Nombres_Apellidos'], 'ID_Usuario');
        $make('carga_consolidada_contenedor', ['carga', 'id_pais', 'organizacion_id', 'empresa', 'estado', 'estado_china', 'f_inicio', 'parte', 'lista_embarque_url', 'lista_embarque_real_url', 'deleted_at', 'updated_at']);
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
