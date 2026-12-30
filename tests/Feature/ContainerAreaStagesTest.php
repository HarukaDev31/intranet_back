<?php

namespace Tests\Feature;

use App\Exceptions\ChinaBillingException;
use App\Http\Requests\ChinaCaja\SaveContainerBlRequest;
use App\Services\CargaConsolidada\CargaConsolidadaCacheService;
use App\Services\ChinaBilling\ChinaBillingReader;
use App\Services\ChinaBilling\ChinaDraftService;
use App\Services\ChinaCaja\ChinaBlDraftReader;
use App\Services\ChinaCaja\ChinaContainerService;
use App\Services\ChinaCaja\ContainerAreaAuthorization;
use App\Services\ChinaCaja\ContainerAreaPendingService;
use App\Services\ChinaCaja\ContainerAreaRules;
use App\Services\ChinaCaja\ContainerAreaService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/** CFG-26-0074: Etapas de Ventas e Importaciones. */
class ContainerAreaStagesTest extends TestCase
{
    private const SALES = ['id' => 5, 'area' => ContainerAreaRules::AREA_SALES, 'organization_ids' => [1]];

    private const IMPORTS = ['id' => 6, 'area' => ContainerAreaRules::AREA_IMPORTS, 'organization_ids' => [1]];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'areas',
            'database.connections.areas' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'china_billing.borradores_desde' => '', 'china_billing.pendientes_desde' => '2026-10-01',
        ]);
        $this->today('2026-12-10');
        $this->tables();
        $this->mock(CargaConsolidadaCacheService::class)->shouldReceive('invalidateModule');
        $this->app->bind(ChinaContainerService::class, fn ($app) => new class($app->make(ChinaBillingReader::class), $app->make(ChinaDraftService::class), $app->make(ChinaBlDraftReader::class)) extends ChinaContainerService {
            public function storeFile(UploadedFile $file, string $directory, string $prefix): string
            {
                return $directory.'/'.$prefix;
            }

            public function url(?string $path): ?string
            {
                return $path;
            }
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_solo_cotizador_y_coordinacion_entran(): void
    {
        $this->assertSame('ventas', ContainerAreaAuthorization::areaOf('Cotizador'));
        $this->assertSame('importaciones', ContainerAreaAuthorization::areaOf('Coordinación'));
        foreach (['ContenedorAlmacen', 'Encargado China', 'Documentacion', 'Socio', 'Administración'] as $role) {
            $this->assertNull(ContainerAreaAuthorization::areaOf($role));
        }
        $this->assertFails(fn () => app(ContainerAreaAuthorization::class)->requireArea(self::IMPORTS, 'ventas'), 'Solo Ventas');
        $this->assertFails(fn () => app(ContainerAreaAuthorization::class)->requireArea(self::SALES, 'importaciones'), 'Solo Importaciones');
    }

    public function test_la_correccion_de_capacidad_solo_toca_abiertos_con_el_valor_anterior(): void
    {
        Schema::dropIfExists('carga_consolidada_contenedor');
        Schema::create('carga_consolidada_contenedor', function (Blueprint $table) {
            $table->id();
            $table->string('estado_china')->nullable();
            $table->string('tipo_contenedor')->nullable();
            $table->decimal('cubicaje_maximo', 8, 2)->nullable();
        });
        DB::table('carga_consolidada_contenedor')->insert([
            ['id' => 1, 'estado_china' => 'PENDIENTE', 'tipo_contenedor' => '40 ST', 'cubicaje_maximo' => 67],
            ['id' => 2, 'estado_china' => 'RECIBIENDO', 'tipo_contenedor' => '20 GP', 'cubicaje_maximo' => 28],
            ['id' => 3, 'estado_china' => 'COMPLETADO', 'tipo_contenedor' => '40 ST', 'cubicaje_maximo' => 67],
            ['id' => 4, 'estado_china' => 'PENDIENTE', 'tipo_contenedor' => '40 HQ', 'cubicaje_maximo' => 67],
            ['id' => 5, 'estado_china' => 'PENDIENTE', 'tipo_contenedor' => '40 ST', 'cubicaje_maximo' => 60],
            ['id' => 6, 'estado_china' => 'PENDIENTE', 'tipo_contenedor' => null, 'cubicaje_maximo' => null],
        ]);

        $migration = require database_path('migrations/2026_12_29_230000_update_cubicaje_maximo_open_containers.php');
        ob_start();
        $migration->up();
        $migration->up();
        ob_end_clean();

        $this->assertEquals(
            [1 => 57, 2 => 27, 3 => 67, 4 => 67, 5 => 60, 6 => null],
            DB::table('carga_consolidada_contenedor')->pluck('cubicaje_maximo', 'id')->all(),
        );
    }

    public function test_capacidades_y_porcentaje_usan_el_cbm_vendido(): void
    {
        $id = $this->container();
        $this->supplier($id, 34.2, 0);
        $row = $this->service()->find($id, [1]);

        $this->assertSame(['40 HQ', 67.0, 51, 32.8], array_values($row['container']));
        $this->assertSame([[27.0, 100, -7.2], [57.0, 60, 22.8], [67.0, 51, 32.8]], array_map(fn ($item) => [$item['cbm'], $item['percent'], $item['remaining']], $row['capacities']));
        $this->assertSame('Pendiente', $row['progress']['label']);
    }

    public function test_ventas_solicita_y_cambia_hasta_que_china_confirma(): void
    {
        $id = $this->container();
        $row = $this->service()->requestReservation($id, '20 GP', self::SALES);
        $this->assertSame(['20 GP', 27.0, 'Reserva'], [$row['container']['type'], $row['container']['cbm'], $row['progress']['label']]);
        $this->assertSame(['20 GP', '27'], [$this->value($id, 'tipo_contenedor'), (string) (float) $this->value($id, 'cubicaje_maximo')]);

        $this->assertSame('40 ST', $this->service()->requestReservation($id, '40 ST', self::SALES)['container']['type']);
        $this->confirm($id, '40 HQ');
        $row = $this->service()->find($id, [1]);
        $this->assertSame([true, true, '40 HQ', '40 ST'], [$row['reservation']['confirmed'], $row['reservation']['changed_by_china'], $row['container']['type'], $row['reservation']['requested_type']]);
        $this->assertFails(fn () => $this->service()->requestReservation($id, '20 GP', self::SALES), 'ya confirmó');
    }

    public function test_si_china_ya_eligio_tipo_la_solicitud_no_lo_pisa(): void
    {
        $id = $this->container();
        DB::table('china_container_stages')->insert(['container_id' => $id, 'container_type' => '40 HQ']);
        $row = $this->service()->requestReservation($id, '20 GP', self::SALES);
        $this->assertSame(['40 HQ', null], [$row['container']['type'], $this->value($id, 'tipo_contenedor')]);
    }

    public function test_bl_se_activa_un_dia_antes_y_se_bloquea_con_el_draft(): void
    {
        $id = $this->container('2026-12-20');
        $this->assertFails(fn () => $this->service()->saveBl($id, $this->bl(), self::IMPORTS), '19/12/2026');

        // 23:30 en Lima del 18 ya es 19 en UTC: todavía no se activa.
        $this->today('2026-12-19 04:30:00');
        $this->assertTrue($this->service()->find($id, [1])['bl']['locked']);
        $this->today('2026-12-19 05:30:00');
        $this->assertSame(['PRO MUNDO COMEX S.A.C.', '20612452432'], [$this->service()->find($id, [1])['bl']['consignee'], $this->service()->find($id, [1])['bl']['tax_id']]);
        $row = $this->service()->saveBl($id, $this->bl(), self::IMPORTS);
        $this->assertSame([true, 5, ['name' => 'Producto 1', 'hs_code' => '870891']], [$row['bl']['registered'], count($row['bl']['goods']), $row['bl']['goods'][0]]);

        DB::table('china_container_stages')->where('container_id', $id)->update(['bl_draft_path' => 'x.xlsx', 'bl_draft_name' => 'x.xlsx']);
        $this->assertFails(fn () => $this->service()->saveBl($id, $this->bl(), self::IMPORTS), 'quedó bloqueada');
        DB::table('china_container_stages')->where('container_id', $id)->update(['bl_draft_path' => null]);
        $this->assertFalse($this->service()->find($id, [1])['bl']['locked']);
    }

    public function test_formulario_del_bl_exige_ruc_y_cinco_productos(): void
    {
        $request = new SaveContainerBlRequest();
        $valid = fn (array $data) => Validator::make($data, $request->rules(), $request->messages())->passes();
        $this->assertTrue($valid($this->bl()));
        $this->assertFalse($valid(['tax_id' => '123'] + $this->bl()));
        $this->assertFalse($valid(['goods' => array_slice($this->bl()['goods'], 1)] + $this->bl()));
        $bad = $this->bl();
        $bad['goods'][2]['hs_code'] = '8708.91';
        $this->assertFalse($valid($bad));
        $this->assertSame('A B | 870891', ContainerAreaRules::goodsText([['name' => " A |\nB ", 'hs_code' => '870891']]));
    }

    public function test_informe_se_activa_al_80_por_ciento_en_loaded(): void
    {
        $id = $this->container();
        $this->supplier($id, 10, 79, 'LOADED');
        $this->supplier($id, 10, 21, 'R');
        $file = UploadedFile::fake()->create('informe.pdf', 5, 'application/pdf');
        $this->assertFails(fn () => $this->service()->saveReport($id, $file, self::SALES), '80%');

        $this->supplier($id, 1, 6, 'LOADED');
        $row = $this->service()->saveReport($id, $file, self::SALES);
        $this->assertSame(['informe.pdf', true], [$row['documents']['report_name'], $row['documents']['report_active']]);
    }

    public function test_no_ve_consolidados_de_otra_organizacion_ni_anteriores_al_corte(): void
    {
        $other = $this->container('2026-12-20', 2);
        $this->container('2026-09-15');
        $mine = $this->container();
        $this->assertSame([$mine], array_column($this->service()->rows([1]), 'id'));
        $this->assertFails(fn () => $this->service()->requestReservation($other, '40 HQ', self::SALES), 'no encontrado');
    }

    public function test_con_todo_listo_queda_completado(): void
    {
        $id = $this->container();
        $this->confirm($id, '40 HQ');
        DB::table('china_container_stages')->where('container_id', $id)->update(['bl_description' => 'A | 870891', 'bl_draft_path' => 'd.xlsx', 'filling_report_path' => 'i.pdf']);
        $this->assertSame('Completado', $this->service()->find($id, [1])['progress']['label']);
    }

    public function test_el_plazo_del_informe_corre_desde_el_80_por_ciento_y_no_se_vuelve_a_bloquear(): void
    {
        $this->today('2026-12-24 15:00:00'); // 10:00 en Lima
        $id = $this->container('2026-12-28');
        $this->supplier($id, 10, 80, 'LOADED');
        $this->supplier($id, 10, 20, 'R');
        $this->assertSame([1, 0], [$this->service()->activateReports(), $this->service()->activateReports()]);

        $sales = fn () => app(ContainerAreaPendingService::class)->list(self::SALES);
        $report = fn () => array_values(array_filter($sales(), fn (array $item) => $item['section'] === 'Informe de llenado'));
        $this->assertSame(['Vence 29/12/2026 10:00', false], [$report()[0]['tag'], $report()[0]['urgent']]);

        DB::table('contenedor_consolidado_cotizacion_proveedores')->where('cbm_total_china', 80)->update(['estados_proveedor' => 'R']);
        $this->today('2026-12-29 15:01:00');
        $this->assertSame(['Vencido 29/12/2026 10:00', true], [$report()[0]['tag'], $report()[0]['urgent']]);
        $row = $this->service()->saveReport($id, UploadedFile::fake()->create('informe.pdf', 5, 'application/pdf'), self::SALES);
        $this->assertFalse($row['documents']['report_overdue']);
        $this->assertSame([], $report());
    }

    public function test_pendientes_de_ventas_e_importaciones(): void
    {
        $this->today('2026-12-10 15:00:00');
        $id = $this->container('2026-12-17');
        $this->container('2026-12-20');
        $pending = app(ContainerAreaPendingService::class);
        $this->assertSame([['Solicitar reserva de contenedor', false, 'Cierra en 7 días', '/cargaconsolidada/abiertos?etapas='.$id.'&etapa=1']],
            array_map(fn (array $item) => [$item['title'], $item['urgent'], $item['tag'], $item['to']], $pending->list(self::SALES)));
        $this->assertSame([], $pending->list(self::IMPORTS));

        $this->today('2026-12-16 15:00:00');
        $item = $pending->list(self::IMPORTS)[0];
        $this->assertSame(['Completar información del BL', 'Cierra mañana', true], [$item['title'], $item['tag'], $item['urgent']]);
        $this->assertTrue($pending->list(self::SALES)[0]['urgent']);
        $this->service()->saveBl($id, $this->bl(), self::IMPORTS);
        $this->assertSame([], $pending->list(self::IMPORTS));
        $this->service()->requestReservation($id, '40 ST', self::SALES);
        $this->assertNotContains($id, array_map(fn (array $item) => (int) explode('etapas=', $item['to'])[1], $pending->list(self::SALES)));
    }

    public function test_el_aviso_de_otro_tipo_se_quita_al_verlo_y_vuelve_si_china_cambia_de_nuevo(): void
    {
        $id = $this->container('2027-01-20');
        $this->service()->requestReservation($id, '20 GP', self::SALES);
        $this->confirm($id, '40 HQ');
        $titles = fn () => array_column(app(ContainerAreaPendingService::class)->list(self::SALES), 'detail');
        $this->assertStringContainsString('Solicitaste 20 GP, pero China reservó 40 HQ', $titles()[0]);
        $this->assertTrue($this->service()->seeTypeChange($id, self::SALES)['reservation']['change_seen']);
        $this->assertSame([], $titles());
        $this->confirm($id, '40 ST');
        $this->assertStringContainsString('40 ST', $titles()[0]);
    }

    public function test_puerto_destino_arranca_en_callao_y_cuenta_en_la_reserva(): void
    {
        $id = $this->container();
        $this->assertSame('Callao', $this->service()->find($id, [1])['reservation']['destination_port']);
    }

    private function service(): ContainerAreaService
    {
        return app(ContainerAreaService::class);
    }

    private function today(string $date): void
    {
        Carbon::setTestNow(Carbon::parse($date, 'UTC'));
        CarbonImmutable::setTestNow(CarbonImmutable::parse($date, 'UTC'));
    }

    /** @return array{consignee: string, tax_id: string, goods: array<int, array{name: string, hs_code: string}>} */
    private function bl(): array
    {
        return ['consignee' => 'Pro Mundo', 'tax_id' => '20612452432', 'goods' => array_map(fn (int $n) => ['name' => 'Producto '.$n, 'hs_code' => '870891'], range(1, 5))];
    }

    private function value(int $id, string $column): mixed
    {
        return DB::table('carga_consolidada_contenedor')->where('id', $id)->value($column);
    }

    private function confirm(int $id, string $type): void
    {
        DB::table('china_container_stages')->updateOrInsert(['container_id' => $id], ['container_type' => $type, 'shipper' => 'SHI', 'freight_usd' => 4500,
            'filling_on' => '2026-12-21', 'sailing_on' => '2026-12-25', 'arrival_on' => '2027-01-25', 'shipping_line' => 'MAERSK', 'free_days' => '21']);
    }

    private function container(string $closing = '2026-12-20', int $organization = 1): int
    {
        return (int) DB::table('carga_consolidada_contenedor')->insertGetId(['carga' => '24', 'organizacion_id' => $organization, 'empresa' => 'PRO MUNDO',
            'estado_china' => 'RECIBIENDO', 'f_cierre' => $closing, 'f_inicio' => '2026-12-01']);
    }

    private function supplier(int $id, float $sold, float $china, string $status = 'R'): void
    {
        $quote = DB::table('contenedor_consolidado_cotizacion')->insertGetId(['id_contenedor' => $id, 'estado_cotizador' => 'CONFIRMADO', 'volumen' => $sold]);
        DB::table('contenedor_consolidado_cotizacion_proveedores')->insert(['id_cotizacion' => $quote, 'id_contenedor' => $id, 'cbm_total_china' => $china, 'estados_proveedor' => $status]);
    }

    private function assertFails(callable $action, string $message): void
    {
        try {
            $action();
        } catch (ChinaBillingException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());

            return;
        }
        $this->fail('Se esperaba: '.$message);
    }

    private function tables(): void
    {
        Schema::create('contenedor_consolidado_cotizacion', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('id_contenedor');
            $table->string('estado_cotizador')->nullable();
            $table->decimal('volumen', 10, 3)->default(0);
            $table->timestamp('deleted_at')->nullable();
        });
        Schema::create('contenedor_consolidado_cotizacion_proveedores', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('id_cotizacion');
            $table->unsignedInteger('id_contenedor');
            $table->decimal('cbm_total_china', 10, 3)->default(0);
            $table->string('estados_proveedor')->nullable();
        });
        Schema::create('carga_consolidada_contenedor', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('organizacion_id');
            foreach (['carga', 'parte', 'empresa', 'estado_china', 'f_cierre', 'f_inicio', 'lista_embarque_uploaded_at', 'fecha_zarpe', 'fecha_arribo', 'naviera', 'tipo_contenedor', 'deleted_at'] as $column) {
                $table->string($column)->nullable();
            }
            $table->decimal('cubicaje_maximo', 8, 2)->nullable();
        });
        foreach (['2026_11_10_100000_create_china_billing_tables', '2026_11_24_100000_create_china_cash_and_container_tables', '2026_12_01_100000_add_reservation_open_to_china_container_stages',
            '2026_12_14_120000_add_bl_official_confirmed_to_china_container_stages', '2026_12_29_180000_add_area_stages_to_china_container_stages',
            '2026_12_29_220000_add_report_deadline_to_china_container_stages'] as $migration) {
            (require database_path('migrations/'.$migration.'.php'))->up();
        }
    }
}
