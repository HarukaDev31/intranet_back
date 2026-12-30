<?php

namespace Tests\Feature;

use App\Exceptions\ChinaBillingException;
use App\Services\ChinaCaja\ChinaCashService;
use App\Services\ChinaCaja\ChinaContainerService;
use App\Services\ChinaCaja\ChinaPendingService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Recorrido completo del Encargado China: etapas → contenedores → caja → Inicio. */
class ChinaCajaTest extends TestCase
{
    private const ACTOR = ['id' => 9, 'name' => 'Armando', 'organization_ids' => [1]];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'china_caja',
            'database.connections.china_caja' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'china_billing.borradores_desde' => '2026-09-01',
        ]);
        Carbon::setTestNow('2026-11-16 04:00:00');
        CarbonImmutable::setTestNow('2026-11-16 04:00:00');
        $this->tables();
        DB::table('organizacion')->insert(['ID_Organizacion' => 1, 'No_Organizacion' => 'Pro Business', 'id_pais' => 1]);
        DB::table('pais')->insert(['ID_Pais' => 1, 'No_Pais' => 'PERU']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_la_reserva_espera_60_cbm_y_luego_alimenta_el_contenedor(): void
    {
        $id = $this->container('RECIBIENDO');
        $this->supplier($id, 40);
        $this->assertFails(fn () => $this->containers()->update($id, ['freight_usd' => 4500], [], self::ACTOR), 'Bloqueada hasta 60 CBM');

        $this->supplier($id, 20);
        $row = $this->containers()->update($id, ['freight_usd' => 4500, 'filling_on' => '2026-11-20', 'shipping_line' => 'nueva línea', 'arrival_on' => '2026-12-01'], [], self::ACTOR);

        $this->assertSame([4500.0, 'NUEVA LÍNEA'], [$row['data']['freight_usd'], $row['data']['shipping_line']]);
        $this->assertContains('NUEVA LÍNEA', $this->containers()->options()['lines']);
        $this->assertCount(1, $this->containers()->shipping([1]));
        $this->assertNull(DB::table('carga_consolidada_contenedor')->value('naviera'));
    }

    public function test_la_reserva_se_puede_abrir_antes_de_60_cbm(): void
    {
        $id = $this->container('RECIBIENDO');
        $this->supplier($id, 27);
        $this->assertFails(fn () => $this->containers()->update($id, ['container_type' => '20 GP'], [], self::ACTOR), 'Bloqueada hasta 60 CBM');

        $this->containers()->update($id, ['reservation_open' => true], [], self::ACTOR);
        $row = $this->containers()->update($id, ['container_type' => '20 GP'], [], self::ACTOR);

        $this->assertSame([false, '20 GP'], [$row['progress']['stages'][0]['locked'], $row['data']['container_type']]);
    }

    public function test_pendientes_del_inicio_solo_desde_el_corte_de_consolidados(): void
    {
        config(['china_billing.pendientes_desde' => '2026-10-01']);
        $id = $this->container('COMPLETADO');
        DB::table('carga_consolidada_contenedor')->where('id', $id)->update(['f_cierre' => '2026-09-15']);
        $this->containers()->update($id, ['freight_usd' => 1000, 'arrival_on' => '2026-11-20', 'sailing_on' => '2026-10-20'], [], self::ACTOR);

        $this->assertNotContains('Flete', $this->kinds());
        $this->assertNotContains('BL oficial', $this->kinds());
        // Tampoco aparece en Estado de contenedores.
        $this->assertCount(0, $this->containers()->shipping([1]));

        config(['china_billing.pendientes_desde' => '']);
        $this->assertContains('Flete', $this->kinds());
    }

    public function test_quitar_el_bl_draft_quita_tambien_el_numero_de_bl(): void
    {
        $id = $this->container('COMPLETADO');
        $this->containers()->update($id, ['bl_number' => 'MEDUQ1234567'], [], self::ACTOR);

        $row = $this->containers()->update($id, ['remove_bl_draft' => true], [], self::ACTOR);

        $this->assertNull($row['data']['bl_number']);
        $this->assertNull($row['data']['bl_draft_name']);
        $this->assertSame(['PERU'], $this->containers()->countries([1]));
    }

    public function test_los_productos_del_bl_los_registra_primero_importaciones(): void
    {
        $id = $this->container('COMPLETADO');
        $this->assertFails(fn () => $this->containers()->update($id, ['bl_description' => 'A | 870891'], [], self::ACTOR), 'Importaciones aún no registra');
        DB::table('china_container_stages')->updateOrInsert(['container_id' => $id], ['bl_description' => 'A | 870891']);
        $five = implode("\n", array_map(fn (int $n) => 'B '.$n.' | 870891', range(1, 5)));
        $this->assertFails(fn () => $this->containers()->update($id, ['bl_description' => 'B | 870891'], [], self::ACTOR), '5 productos');
        $this->assertSame($five, $this->containers()->update($id, ['bl_description' => $five], [], self::ACTOR)['data']['bl_description']);

        DB::table('china_container_stages')->where('container_id', $id)->update(['bl_draft_path' => 'x.xlsx']);
        $this->assertFails(fn () => $this->containers()->update($id, ['bl_description' => 'C | 870891'], [], self::ACTOR), 'ya no se editan');

        // Los socios no tienen Importaciones: China la escribe como antes.
        $partner = $this->container('COMPLETADO');
        DB::table('carga_consolidada_contenedor')->where('id', $partner)->update(['organizacion_id' => 2]);
        $row = $this->containers()->update($partner, ['bl_description' => 'A | 870891'], [], ['id' => 9, 'name' => 'Armando', 'organization_ids' => [1, 2]]);
        $this->assertSame('A | 870891', $row['data']['bl_description']);
    }

    public function test_la_solicitud_de_ventas_abre_la_reserva_y_el_tipo_queda_por_defecto(): void
    {
        $id = $this->container('RECIBIENDO');
        DB::table('china_container_stages')->updateOrInsert(['container_id' => $id], ['requested_type' => '20 GP']);
        $row = $this->containers()->update($id, ['shipper' => 'SHI-XUA'], [], self::ACTOR);
        $stage = $row['progress']['stages'][0];
        $this->assertSame(['20 GP', false, 2, 8, 'Callao'], [$row['data']['container_type'], $stage['locked'], $stage['done'], $stage['total'], $row['data']['destination_port']]);
    }

    public function test_el_flete_vence_7_dias_antes_se_paga_una_vez_y_sale_de_pendientes(): void
    {
        $id = $this->container('COMPLETADO');
        $this->containers()->update($id, ['freight_usd' => 1000, 'arrival_on' => '2026-11-20', 'sailing_on' => '2026-10-20'], [], self::ACTOR);
        $this->assertFails(fn () => app(ChinaCashService::class)->rateFor('2026-11-16'), 'TC del mes');
        $this->cash()->setRate('2026-11', 7.1);

        $month = $this->cash()->month([1], '2026-11');
        $this->assertSame([7100.0, -3], [$month['late'][0]['amount'], $month['late'][0]['days']]);
        $this->assertContains('Atrasados', $this->kinds());
        $this->assertContains('Flete', $this->kinds());
        $this->assertContains('BL oficial', $this->kinds());

        $payment = $this->containers()->payFreight([$id], '2026-11-16', null, 7.1, self::ACTOR);
        $this->assertFails(fn () => $this->containers()->payFreight([$id], '2026-11-16', null, 7.1, self::ACTOR), 'ya está pagado');
        $this->assertFails(fn () => $this->containers()->update($id, ['freight_usd' => 900], [], self::ACTOR), 'anula el pago');

        $month = $this->cash()->month([1], '2026-11');
        $this->assertSame([], $month['late']);
        $this->assertSame(7100.0, $month['totals']['expense']);
        $freight = collect($month['real'])->firstWhere('origin', 'Flete');
        $this->assertStringStartsWith('Flete PERU', $freight['title']);
        $this->assertNotContains('Flete', $this->kinds());

        $this->containers()->cancelFreight($payment->id, self::ACTOR);
        $this->assertContains('Flete', $this->kinds());
    }

    public function test_cobro_pendiente_confirmado_y_en_caja_recorren_el_flujo(): void
    {
        $id = $this->container('COMPLETADO');
        $this->assertContains('Por aprobar', $this->kinds());
        $this->containers()->update($id, ['arrival_on' => '2026-12-01'], [], self::ACTOR);
        $this->cash()->setRate('2026-11', 7);
        $op = DB::table('china_operations')->insertGetId(['code' => 'OP-0001', 'organization_id' => 1, 'service_name' => 'Consolidado', 'billing_type' => 'fixed',
            'container_id' => $id, 'issued_on' => '2026-11-10', 'description' => 'C', 'amount' => 500]);
        $row = $this->containers()->find($id, [1]);
        $this->assertSame(['pending', 1], [$row['collection'], $row['progress']['stages'][2]['done']]);
        $pending = $this->cash()->month([1], '2026-11')['pending'];
        $this->assertSame([3500.0, '2026-11-24', 8], [$pending[0]['amount'], $pending[0]['due_on'], $pending[0]['days']]);

        $pay = DB::table('china_payments')->insertGetId(['code' => 'PG-0001', 'organization_id' => 1, 'paid_on' => '2026-11-12', 'amount_sent' => 500,
            'amount_received' => 500, 'confirmed_at' => '2026-11-13 02:00:00', 'created_at' => now()]);
        DB::table('china_payment_allocations')->insert(['payment_id' => $pay, 'operation_id' => $op, 'amount' => 500]);
        $month = $this->cash()->month([1], '2026-11');
        $this->assertSame([], $month['pending']);
        $this->assertSame(500.0, $month['weeks'][1]['usd_to_exchange'][0]['usd']);
        $this->assertSame([], $month['weeks'][0]['usd_to_exchange']);
        $this->assertContains('Cambiar a RMB', $this->kinds());
        $this->assertSame('paid', $this->containers()->find($id, [1])['collection']);

        // 20:00 UTC del 15 ya es 16 en China.
        DB::table('china_payments')->where('id', $pay)->update(['exchange_rate' => 7.2, 'yuan_amount' => 3600, 'cashed_at' => '2026-11-15 20:00:00']);
        $month = $this->cash()->month([1], '2026-11');
        $this->assertSame(['2026-11-16', 3600.0], [$month['real'][0]['date'], $month['totals']['income']]);
        $this->assertNotContains('Cambiar a RMB', $this->kinds());
    }

    public function test_sin_tc_ni_saldo_inicio_reclama_las_semanas_del_mes_actual(): void
    {
        $weeks = app(ChinaCashService::class)->weeksToClose(CarbonImmutable::parse('2026-11-24'));

        $this->assertSame(['2026-11-01', '2026-11-09', '2026-11-16'], array_column($weeks, 'starts_on'));
    }

    public function test_cierres_de_semana_y_mes_y_saldo_que_pasa_al_mes_siguiente(): void
    {
        Storage::fake('public');
        $this->fakeUpload();
        $this->cash()->setRate('2026-11', 7);
        $this->cash()->setOpening('2026-11', 1000);
        $this->assertContains('Semana sin cerrar', $this->kinds());
        $this->assertFails(fn () => $this->cash()->closeWeek('2026-11', '2026-11-16', 1, $this->file(), self::ACTOR), 'se cierra desde');
        $this->cash()->closeWeek('2026-11', '2026-11-01', 900, $this->file(), self::ACTOR);
        $this->assertSame(900.0, $this->cash()->month([1], '2026-11')['balance']);
        $this->assertFalse($this->cash()->month([1], '2026-11')['opening_editable']);
        $this->assertFails(fn () => $this->cash()->setOpening('2026-11', 5), 'ya no se edita');
        $this->assertFails(fn () => $this->cash()->closeWeek('2026-11', '2026-11-01', 1, $this->file(), self::ACTOR), 'ya está cerrada');
        $this->cash()->closeWeek('2026-11', '2026-11-09', 950, $this->file(), self::ACTOR);
        $this->assertNotContains('Semana sin cerrar', $this->kinds());
        $this->assertFails(fn () => $this->cash()->closeMonth('2026-11', 1, self::ACTOR), 'Primero cierra 2 semanas aún en curso');

        $this->cash()->createFixedCost(['name' => 'Alquiler', 'amount' => 300]);
        $this->cash()->createFixedCost(['name' => 'Pausado', 'amount' => 50]);
        $this->cash()->toggleFixedCost(2, false);
        Carbon::setTestNow('2026-11-30 04:00:00');
        CarbonImmutable::setTestNow('2026-11-30 04:00:00');
        $this->assertFails(fn () => $this->cash()->closeMonth('2026-11', 1, self::ACTOR), 'Primero cierra 1 semana sin cerrar y 1 semana aún en curso');
        $this->cash()->closeWeek('2026-11', '2026-11-16', 800, $this->file(), self::ACTOR);
        $this->cash()->closeWeek('2026-11', '2026-11-23', 700, $this->file(), self::ACTOR);
        $this->cash()->closeMonth('2026-11', 690, self::ACTOR);

        $this->assertFails(fn () => $this->cash()->setRate('2026-11', 8), 'cerrado');
        $history = $this->cash()->history([1], 2026);
        $row = $history['rows'][0];
        $this->assertSame([300.0, 700.0, 690.0], [$row['expense'], $row['final'], $row['bank']]);
        $this->assertSame([['client' => null, 'amount' => 300.0, 'movements' => 1]], $history['clients']['out']);
        // Eliminar el costo no cambia lo ya descontado.
        $this->cash()->deleteFixedCost(1);
        $this->assertSame(300.0, $this->cash()->month([1], '2026-11')['totals']['expense']);
        Carbon::setTestNow('2026-12-01 04:00:00');
        CarbonImmutable::setTestNow('2026-12-01 04:00:00');
        $december = $this->cash()->month([1], '2026-12');
        $this->assertSame([690.0, false], [$december['opening_balance'], $december['opening_editable']]);
    }

    public function test_inversion_vencida_va_a_atrasados_y_sale_en_su_fecha_al_pagarse(): void
    {
        $investment = $this->cash()->createInvestment(['name' => 'Licencias', 'amount' => 100, 'due_on' => '2026-11-05']);
        $month = $this->cash()->month([1], '2026-11');
        // Lo vencido tiene su propia tabla (Cobros y pagos atrasados), no queda en Por realizar.
        $this->assertSame([[], -11, 'Inversión anual 2026'], [$month['pending'], $month['late'][0]['days'], $month['late'][0]['detail']]);
        $this->cash()->payInvestment($investment->id);
        $real = $this->cash()->month([1], '2026-11')['real'];
        $this->assertSame(['2026-11-05', 100.0], [$real[0]['date'], $real[0]['amount']]);
        $this->assertFails(fn () => $this->cash()->payInvestment($investment->id), 'ya está pagada');
    }

    public function test_fechas_de_documentacion_no_desbloquean_la_etapa_1(): void
    {
        $id = $this->container('RECIBIENDO');
        DB::table('carga_consolidada_contenedor')->where('id', $id)->update(['fecha_arribo' => '2026-12-01', 'naviera' => 'COSCO']);
        $row = $this->containers()->find($id, [1]);
        $this->assertSame([true, 0, '2026-12-01'], [$row['progress']['stages'][0]['locked'], $row['progress']['stages'][0]['done'], $row['data']['arrival_on']]);
    }

    public function test_usd_sin_cambiar_pasa_a_la_semana_siguiente(): void
    {
        DB::table('china_payments')->insert(['code' => 'PG-0001', 'organization_id' => 1, 'paid_on' => '2026-11-03', 'amount_sent' => 500, 'amount_received' => 490, 'confirmed_at' => '2026-11-04 02:00:00']);
        $this->fakeUpload();
        $this->cash()->closeWeek('2026-11', '2026-11-01', 10, $this->file(), self::ACTOR);
        $weeks = $this->cash()->month([1], '2026-11')['weeks'];
        $this->assertSame([490.0, []], [$weeks[0]['closing']['usd_pending'], $weeks[0]['usd_to_exchange']]);
        $this->assertSame([490.0, 1], [$weeks[1]['usd_to_exchange'][0]['usd'], $weeks[1]['usd_to_exchange'][0]['from_week']]);
    }

    public function test_proveedores_nc_llevan_a_seguimiento(): void
    {
        $this->supplier($this->container('RECIBIENDO'), 0, 'NC');
        $row = collect(app(ChinaPendingService::class)->list([1]))->firstWhere('section', 'Seguimiento');
        $this->assertSame(['1 en NC', '/seguimiento-china?estado=NC'], [$row['tag'], $row['to']]);
    }

    public function test_pago_a_proveedor_entra_y_sale_agrupado_por_solicitud(): void
    {
        $request = DB::table('pago_proveedor_solicitudes')->insertGetId(['organizacion_id' => 1, 'partner' => 'PE', 'client_name' => 'Andina', 'exchange_rate' => 7.1]);
        foreach ([1, 2] as $position) {
            $provider = DB::table('pago_proveedor_solicitud_proveedores')->insertGetId(['request_id' => $request, 'currency' => 'RMB', 'position' => $position, 'request_code' => 'PE02NOV26',
                'stage' => 3, 'status' => 'en_proceso', 'approval_status' => 'aprobado', 'cargo_value_usd' => 100, 'current_installment' => 1, 'current_payment' => 1]);
            DB::table('pago_proveedor_ejecuciones')->insert(['request_provider_id' => $provider, 'installment' => 1, 'supplier_payment' => 1, 'cargo_amount' => 100, 'yuan_paid' => 710, 'executed_on' => '2026-11-10']);
        }
        DB::table('pago_proveedor_ingresos')->insert(['request_id' => $request, 'usd_amount' => 150, 'exchange_rate' => 7.1, 'yuan_amount' => 1065, 'received_on' => '2026-11-09 00:00:00']);

        // El código visible lo arma el modelo de Pago a proveedor.
        $code = \App\Models\PagoProveedor\PagoProveedorSolicitudProveedor::query()->first()->request_code;
        $month = $this->cash()->month([1], '2026-11');
        $this->assertSame([1065.0, 1420.0], [$month['totals']['income'], $month['totals']['expense']]);
        $this->assertSame(['Pago a proveedores · '.$code, '2 proveedores', 'Pro Business'], [$month['real'][0]['title'], $month['real'][0]['detail'], $month['real'][0]['client']]);
        $this->assertSame('Ingreso socio · '.$code, $month['real'][1]['title']);
        // Lo recibido al TC es menor a lo pagado: la diferencia se espera del socio.
        $this->assertSame(['Ingreso esperado socio · '.$code, 355.0], [$month['pending'][0]['title'], $month['pending'][0]['amount']]);
    }

    private function cash(): ChinaCashService
    {
        return app(ChinaCashService::class);
    }

    private function containers(): ChinaContainerService
    {
        return app(ChinaContainerService::class);
    }

    /** @return array<int, string> */
    private function kinds(): array
    {
        return array_column(app(ChinaPendingService::class)->list([1]), 'kind');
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

    private function file(): UploadedFile
    {
        return UploadedFile::fake()->create('banco.pdf', 5, 'application/pdf');
    }

    private function fakeUpload(): void
    {
        $this->app->bind(ChinaContainerService::class, fn ($app) => new class($app->make(\App\Services\ChinaBilling\ChinaBillingReader::class), $app->make(\App\Services\ChinaBilling\ChinaDraftService::class), $app->make(\App\Services\ChinaCaja\ChinaBlDraftReader::class)) extends ChinaContainerService {
            public function storeFile(UploadedFile $file, string $directory, string $prefix): string
            {
                return $directory.'/'.$prefix;
            }
        });
    }

    private function container(string $status): int
    {
        return (int) DB::table('carga_consolidada_contenedor')->insertGetId(['carga' => '21', 'id_pais' => 1, 'organizacion_id' => 1, 'empresa' => 'PRO MUNDO',
            'estado_china' => $status, 'f_cierre' => '2026-11-01', 'f_inicio' => '2026-10-01']);
    }

    private function supplier(int $containerId, float $cbm, string $status = 'R'): void
    {
        $quote = DB::table('contenedor_consolidado_cotizacion')->insertGetId(['id_contenedor' => $containerId, 'estado_cotizador' => 'CONFIRMADO', 'nombre' => 'Ana']);
        DB::table('contenedor_consolidado_cotizacion_proveedores')->insert(['id_cotizacion' => $quote, 'id_contenedor' => $containerId, 'cbm_total_china' => $cbm, 'estados_proveedor' => $status]);
    }

    private function tables(): void
    {
        $make = function (string $name, array $columns, string $key = 'id') {
            Schema::create($name, function (Blueprint $table) use ($columns, $key) {
                $table->increments($key);
                foreach ($columns as $column) {
                    $table->string($column)->nullable();
                }
            });
        };
        $make('organizacion', ['No_Organizacion', 'id_pais'], 'ID_Organizacion');
        Schema::table('organizacion', fn (Blueprint $table) => $table->boolean('facturable_china')->default(true));
        $make('pais', ['No_Pais'], 'ID_Pais');
        $make('contenedor_consolidado_cotizacion', ['id_contenedor', 'estado_cotizador', 'nombre', 'deleted_at']);
        Schema::create('contenedor_consolidado_cotizacion_proveedores', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('id_cotizacion');
            $table->unsignedInteger('id_contenedor');
            $table->decimal('cbm_total_china', 10, 3)->default(0);
            $table->string('estados_proveedor')->nullable();
        });
        Schema::create('carga_consolidada_contenedor', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('id_pais');
            $table->unsignedInteger('organizacion_id');
            foreach (['carga', 'parte', 'empresa', 'estado_china', 'f_cierre', 'f_inicio', 'lista_embarque_uploaded_at', 'fecha_zarpe', 'fecha_arribo', 'naviera', 'deleted_at'] as $column) {
                $table->string($column)->nullable();
            }
        });
        $make('pago_proveedor_solicitudes', ['organizacion_id', 'partner', 'client_name', 'origin', 'exchange_rate', 'created_at', 'updated_at']);
        $make('pago_proveedor_solicitud_proveedores', ['request_id', 'currency', 'position', 'request_code', 'code_supplier', 'supplier_name', 'stage', 'status', 'approval_status',
            'cargo_value_usd', 'current_installment', 'current_payment', 'china_observation_reason', 'proforma_path', 'summary_json', 'total_amount', 'first_share_percent']);
        $make('pago_proveedor_datos_proveedor', ['request_provider_id', 'wechat', 'seller_name']);
        $make('organizacion_paises_habilitados', ['organizacion_id', 'id_pais']);
        $make('pago_proveedor_abonos', ['request_id', 'request_provider_id', 'exchange_provider_id', 'status']);
        $make('pago_proveedor_reembolsos', ['request_id', 'request_provider_id', 'status']);
        $make('pago_proveedor_ingresos', ['request_id', 'usd_amount', 'exchange_rate', 'yuan_amount', 'received_on']);
        $make('pago_proveedor_ejecuciones', ['request_provider_id', 'installment', 'supplier_payment', 'cargo_amount', 'yuan_paid', 'executed_on']);
        (require database_path('migrations/2026_11_10_100000_create_china_billing_tables.php'))->up();
        (require database_path('migrations/2026_11_24_100000_create_china_cash_and_container_tables.php'))->up();
        (require database_path('migrations/2026_12_01_100000_add_reservation_open_to_china_container_stages.php'))->up();
        (require database_path('migrations/2026_12_29_180000_add_area_stages_to_china_container_stages.php'))->up();
        (require database_path('migrations/2026_12_29_220000_add_report_deadline_to_china_container_stages.php'))->up();
    }
}
