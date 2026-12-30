<?php

namespace App\Services\ChinaCaja;

use App\Exceptions\ChinaBillingException;
use App\Models\CargaConsolidada\Contenedor;
use App\Models\ChinaCaja\ChinaContainerStage;
use App\Models\Usuario;
use App\Services\CargaConsolidada\CargaConsolidadaCacheService;
use App\Services\CargaConsolidada\ContenedorCubicaje;
use App\Services\ChinaReception\ChinaBlGoods;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * CFG-26-0074: Etapas del contenedor para Ventas e Importaciones.
 * Usa el mismo registro que China (china_container_stages) y no expone cobros ni pagos de China.
 */
class ContainerAreaService
{
    private const DEFAULT_CONSIGNEE = 'PRO MUNDO COMEX S.A.C.';

    private const DEFAULT_TAX_ID = '20612452432';

    private const TIMEZONE = BusinessHours::TIMEZONE;

    public function __construct(private readonly ChinaContainerService $china)
    {
    }

    /**
     * @param  array<int, int>  $organizationIds
     * @return array<int, array<string, mixed>>
     */
    public function rows(array $organizationIds, ?int $containerId = null): array
    {
        /** @var array<int, Contenedor> $containers */
        $containers = $this->query($organizationIds)->when($containerId, fn (Builder $query, int $id) => $query->whereKey($id))->get()->all();
        $ids = array_map(fn (Contenedor $container) => (int) $container->id, $containers);
        $stages = ChinaContainerStage::query()->whereIn('container_id', $ids)->get()->keyBy('container_id');
        $sold = ContenedorCubicaje::cbmConfirmado($ids);
        $cargo = $this->chinaCbm($ids);

        return array_map(fn (Contenedor $container) => $this->row(
            $container, $stages->get((int) $container->id), (float) ($sold[$container->id] ?? 0), $cargo[(int) $container->id] ?? ['total' => 0.0, 'loaded' => 0.0]
        ), $containers);
    }

    /**
     * @param  array<int, int>  $organizationIds
     * @return array<string, mixed>
     */
    public function find(int $id, array $organizationIds): array
    {
        return $this->rows($organizationIds, $id)[0] ?? throw new ChinaBillingException('Consolidado no encontrado.', 404);
    }

    /**
     * @param  array{id: int, area: string, organization_ids: array<int, int>}  $actor
     * @return array<string, mixed>
     */
    public function requestReservation(int $id, string $type, array $actor): array
    {
        return $this->change($id, $actor, function (array $row) use ($id, $type, $actor) {
            if ($row['reservation']['confirmed']) {
                throw new ChinaBillingException('China ya confirmó la reserva: la solicitud no se puede cambiar.', 409);
            }
            // Si China ya eligió un tipo manda el suyo; si no, el portal del cliente usa el solicitado.
            if (!$row['reservation']['container_type']) {
                ContenedorCubicaje::sincronizarDesdeChina($id, $type);
            }

            return ['requested_type' => $type, 'requested_at' => now(), 'requested_by' => $actor['id']];
        });
    }

    /**
     * @param  array{consignee: string, tax_id: string, goods: array<int, array{name: string, hs_code: string}>}  $data
     * @param  array{id: int, area: string, organization_ids: array<int, int>}  $actor
     * @return array<string, mixed>
     */
    public function saveBl(int $id, array $data, array $actor): array
    {
        return $this->change($id, $actor, function (array $row) use ($data) {
            if ($row['bl']['locked']) {
                throw new ChinaBillingException($row['bl']['lock_message'], 409);
            }

            return ['bl_consignee' => mb_strtoupper(trim($data['consignee'])), 'bl_tax_id' => $data['tax_id'], 'bl_description' => ContainerAreaRules::goodsText($data['goods'])];
        });
    }

    /**
     * @param  array{id: int, area: string, organization_ids: array<int, int>}  $actor
     * @return array<string, mixed>
     */
    public function saveReport(int $id, UploadedFile $file, array $actor): array
    {
        $guard = function (array $row): void {
            if (!$row['documents']['report_active']) {
                throw new ChinaBillingException('El informe de llenado se activa cuando el '.(int) ContainerAreaRules::REPORT_LOADED_PERCENT.'% de la carga esté en Loaded.', 409);
            }
        };
        // Se valida antes de subir para no dejar archivos sueltos.
        $guard($this->find($id, $actor['organization_ids']));
        $path = $this->china->storeFile($file, 'china-contenedores', 'informe-llenado-'.$id);

        return $this->change($id, $actor, function (array $row) use ($guard, $path, $file) {
            $guard($row);

            return ['filling_report_path' => $path, 'filling_report_name' => $file->getClientOriginalName(), 'filling_report_at' => now()];
        });
    }

    /**
     * Ventas abrió el consolidado: el aviso de que China reservó otro tipo ya no se muestra en Inicio.
     *
     * @param  array{id: int, area: string, organization_ids: array<int, int>}  $actor
     * @return array<string, mixed>
     */
    public function seeTypeChange(int $id, array $actor): array
    {
        return $this->change($id, $actor, fn (array $row) => ['seen_type' => $row['reservation']['container_type']]);
    }

    /** Anota cuándo cada consolidado llegó al 80% en Loaded. Una vez activado no se vuelve a bloquear. */
    public function activateReports(): int
    {
        $ids = array_map(fn (Contenedor $container) => (int) $container->id, $this->query([Usuario::ID_ORGANIZACION_ADMIN])->get(['id'])->all());
        $done = ChinaContainerStage::query()->whereIn('container_id', $ids)
            ->where(fn (Builder $query) => $query->whereNotNull('filling_report_active_at')->orWhereNotNull('filling_report_path'))
            ->pluck('container_id')->map(fn ($id) => (int) $id)->all();
        $activated = 0;
        foreach ($this->chinaCbm(array_values(array_diff($ids, $done))) as $id => $cargo) {
            if (ContainerAreaRules::loadedPercent($cargo['loaded'], $cargo['total']) < ContainerAreaRules::REPORT_LOADED_PERCENT) {
                continue;
            }
            $stage = ChinaContainerStage::query()->firstOrCreate(['container_id' => $id]);
            $activated += ChinaContainerStage::query()->whereKey($stage->getKey())->whereNull('filling_report_active_at')->update(['filling_report_active_at' => now()]);
        }

        return $activated;
    }

    /**
     * Relee la fila con el registro bloqueado: Ventas, Importaciones y China escriben sobre el mismo.
     *
     * @param  array{id: int, area: string, organization_ids: array<int, int>}  $actor
     * @param  callable(array<string, mixed>): array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function change(int $id, array $actor, callable $values): array
    {
        $this->find($id, $actor['organization_ids']);
        DB::transaction(function () use ($id, $actor, $values) {
            ChinaContainerStage::query()->firstOrCreate(['container_id' => $id]);
            $stage = ChinaContainerStage::query()->where('container_id', $id)->lockForUpdate()->firstOrFail();
            $stage->fill($values($this->find($id, $actor['organization_ids'])) + ['updated_by' => $actor['id']])->save();
        });
        app(CargaConsolidadaCacheService::class)->invalidateModule();

        return $this->find($id, $actor['organization_ids']);
    }

    /**
     * Los mismos consolidados que ve China en Etapas: desde el corte y sin los cerrados antes del flujo.
     *
     * @param  array<int, int>  $organizationIds
     * @return Builder<Contenedor>
     */
    private function query(array $organizationIds): Builder
    {
        $since = (string) config('china_billing.borradores_desde', '');
        $from = (string) config('china_billing.pendientes_desde', '');

        return Contenedor::query()->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->whereIn('organizacion_id', $organizationIds)
            ->where(fn ($query) => $query->whereNull('empresa')->orWhere('empresa', '!=', '1'))
            ->when($from !== '', fn ($query) => $query->where(fn ($inner) => $inner->whereNull('f_cierre')->orWhereDate('f_cierre', '>=', $from)))
            ->when($since !== '', fn ($query) => $query->where(fn ($inner) => $inner->whereNull('estado_china')
                ->orWhere('estado_china', '!=', Contenedor::CONTEDOR_CERRADO)
                ->orWhereRaw('DATE(COALESCE(lista_embarque_uploaded_at, f_cierre)) >= ?', [$since])));
    }

    /**
     * CBM llegado al almacén de China y cuánto está en Loaded.
     *
     * @param  array<int, int>  $ids
     * @return array<int, array{total: float, loaded: float}>
     */
    private function chinaCbm(array $ids): array
    {
        $rows = DB::table('contenedor_consolidado_cotizacion_proveedores as p')
            ->join('contenedor_consolidado_cotizacion as c', 'c.id', '=', 'p.id_cotizacion')
            ->whereIn('p.id_contenedor', $ids)->whereNull('c.deleted_at')->where('c.estado_cotizador', 'CONFIRMADO')
            ->groupBy('p.id_contenedor')
            ->selectRaw("p.id_contenedor, COALESCE(SUM(p.cbm_total_china), 0) as total, COALESCE(SUM(CASE WHEN p.estados_proveedor = 'LOADED' THEN p.cbm_total_china ELSE 0 END), 0) as loaded")
            ->get();
        $cbm = [];
        foreach ($rows as $row) {
            $cbm[(int) $row->id_contenedor] = ['total' => (float) $row->total, 'loaded' => (float) $row->loaded];
        }

        return $cbm;
    }

    /**
     * @param  array{total: float, loaded: float}  $cargo
     * @return array<string, mixed>
     */
    private function row(Contenedor $container, ?ChinaContainerStage $stage, float $sold, array $cargo): array
    {
        $data = $this->china->stageData($stage, $container);
        $closingOn = $container->f_cierre ? CarbonImmutable::parse((string) $container->f_cierre)->toDateString() : null;
        $confirmed = ContainerAreaRules::reservationConfirmed($data);
        $requested = $stage->requested_type ?? null;
        $goods = ChinaBlGoods::parse($data['bl_description']);
        $registered = $goods !== [];
        $activatesOn = ContainerAreaRules::blActivatesOn($closingOn);
        $blActive = $activatesOn !== null && CarbonImmutable::now(self::TIMEZONE)->toDateString() >= $activatesOn;
        $hasDraft = $data['bl_draft_path'] !== null;
        $reportPath = $stage->filling_report_path ?? null;
        $loaded = ContainerAreaRules::loadedPercent($cargo['loaded'], $cargo['total']);
        // Una vez activado no se vuelve a bloquear aunque el % baje.
        $activeAt = $stage->filling_report_active_at ?? null;
        $reportActive = $loaded >= ContainerAreaRules::REPORT_LOADED_PERCENT || $activeAt !== null || $reportPath !== null;
        $dueAt = $activeAt === null || $reportPath !== null ? null
            : BusinessHours::deadline(CarbonImmutable::parse((string) $activeAt), (int) config('etapas_contenedor.informe_horas_habiles', 48));
        $changed = $confirmed && $requested !== null && $requested !== $data['container_type'];
        $type = $data['container_type'] ?: ($requested ?: ($container->tipo_contenedor ?: ContainerAreaRules::DEFAULT_TYPE));
        $own = (int) $container->organizacion_id === Usuario::ID_ORGANIZACION_ADMIN;
        $blLock = match (true) {
            $hasDraft && $registered => 'China ya subió el BL draft: la información del BL quedó bloqueada.',
            !$blActive && !$registered => $activatesOn
                ? 'Se activa 1 día antes de la fecha de cierre ('.CarbonImmutable::parse($activatesOn)->format('d/m/Y').').'
                : 'Se activa 1 día antes de la fecha de cierre.',
            default => null,
        };

        return [
            'id' => (int) $container->id,
            'label' => 'Consolidado #'.$container->cargaConParte().($container->f_inicio ? '-'.date('Y', (int) strtotime((string) $container->f_inicio)) : ''),
            'closing_on' => $closingOn,
            'closed' => $container->estado_china === Contenedor::CONTEDOR_CERRADO,
            'sold_cbm' => round($sold, 2),
            'container' => ContainerAreaRules::capacity($type, ContenedorCubicaje::cbmDeTipo($type) ?? ContenedorCubicaje::maximo($container), $sold),
            'capacities' => ContainerAreaRules::capacities($sold),
            'progress' => ContainerAreaRules::progress([
                'requested' => $requested !== null, 'confirmed' => $confirmed, 'bl_registered' => $registered, 'bl_active' => $blActive,
                'draft' => $hasDraft, 'report' => $reportPath !== null, 'report_active' => $reportActive,
            ]),
            'reservation' => [
                'confirmed' => $confirmed,
                'requested_type' => $requested,
                // Manda el tipo de China; el aviso queda mientras no coincida con lo solicitado.
                'changed_by_china' => $changed,
                'change_seen' => !$changed || ($stage->seen_type ?? null) === $data['container_type'],
                'container_type' => $data['container_type'], 'shipper' => $data['shipper'], 'freight_usd' => $data['freight_usd'],
                'filling_on' => $data['filling_on'], 'sailing_on' => $data['sailing_on'], 'arrival_on' => $data['arrival_on'],
                'shipping_line' => $data['shipping_line'], 'destination_port' => $data['destination_port'], 'free_days' => $data['free_days'],
            ],
            'bl' => [
                'registered' => $registered, 'locked' => $blLock !== null, 'lock_message' => $blLock,
                'consignee' => $data['bl_consignee'] ?: ($own ? self::DEFAULT_CONSIGNEE : null),
                'tax_id' => ($stage->bl_tax_id ?? null) ?: ($own && (!$data['bl_consignee'] || $data['bl_consignee'] === self::DEFAULT_CONSIGNEE) ? self::DEFAULT_TAX_ID : null),
                'goods' => $goods,
            ],
            'documents' => [
                'bl_number' => $data['bl_number'], 'bl_draft_name' => $data['bl_draft_name'], 'bl_draft_url' => $this->china->url($data['bl_draft_path']),
                'report_active' => $reportActive, 'loaded_percent' => $loaded,
                'report_due_at' => $dueAt?->toIso8601String(), 'report_overdue' => $dueAt !== null && $dueAt->isPast(),
                'report_name' => $stage->filling_report_name ?? null, 'report_url' => $this->china->url($reportPath),
            ],
        ];
    }
}
