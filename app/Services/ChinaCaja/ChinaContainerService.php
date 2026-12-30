<?php

namespace App\Services\ChinaCaja;

use App\Exceptions\ChinaBillingException;
use App\Models\CargaConsolidada\Contenedor;
use App\Models\ChinaCaja\ChinaContainerStage;
use App\Models\ChinaCaja\ChinaFreightPayment;
use App\Models\ChinaCaja\ChinaFreightPaymentItem;
use App\Models\ChinaCaja\ChinaShippingOption;
use App\Models\Usuario;
use App\Services\CargaConsolidada\CargaConsolidadaCacheService;
use App\Services\CargaConsolidada\ContenedorCubicaje;
use App\Services\ChinaBilling\ChinaBillingCalculator;
use App\Services\ChinaBilling\ChinaBillingReader;
use App\Services\ChinaBilling\ChinaDraftService;
use App\Services\ChinaReception\ChinaBlGoods;
use App\Traits\FileTrait;
use App\Traits\UsesObjectStorage;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Etapas del consolidado y Estado de contenedores: un mismo registro (china_container_stages).
 */
class ChinaContainerService
{
    use FileTrait;
    use UsesObjectStorage;

    private const TEXT_FIELDS = ['filling_on', 'sailing_on', 'arrival_on', 'shipping_line', 'destination_port', 'free_days',
        'container_type', 'shipper', 'bl_consignee', 'bl_description', 'bl_number'];

    private const FILES = ['bl_draft', 'bl_official'];

    /** @var array<string, Collection<int, array<string, mixed>>> */
    private array $memo = [];

    public function __construct(
        private readonly ChinaBillingReader $billing,
        private readonly ChinaDraftService $drafts,
        private readonly ChinaBlDraftReader $blDraft,
    ) {
    }

    /**
     * @param  array<int, int>  $organizationIds
     * @return Collection<int, array<string, mixed>>
     */
    public function rows(array $organizationIds): Collection
    {
        $key = implode(',', $organizationIds);

        return $this->memo[$key] ??= $this->build($organizationIds);
    }

    /**
     * Estado de contenedores: los que ya tienen fecha de llenado o están cerrados en China, desde el
     * Consolidado #20-2026 (config china_billing.pendientes_desde: f_cierre desde esa fecha).
     *
     * @param  array<int, int>  $organizationIds
     * @return Collection<int, array<string, mixed>>
     */
    public function shipping(array $organizationIds): Collection
    {
        $desde = (string) config('china_billing.pendientes_desde', '');

        return $this->rows($organizationIds)
            ->filter(fn (array $row) => $row['data']['filling_on'] || $row['closed'])
            ->filter(fn (array $row) => $desde === '' || empty($row['closing_on']) || $row['closing_on'] >= $desde)
            ->sortByDesc(fn (array $row) => $row['data']['filling_on'] ?: $row['closed_on'])
            ->values();
    }

    /**
     * @param  array<int, int>  $organizationIds
     * @return array<string, mixed>
     */
    public function find(int $containerId, array $organizationIds): array
    {
        $row = $this->rows($organizationIds)->firstWhere('id', $containerId);
        if (!$row) {
            throw new ChinaBillingException('Contenedor no encontrado.', 404);
        }

        return $row;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, UploadedFile|null>  $files
     * @param  array{id: int|null, organization_ids: array<int, int>}  $actor
     * @return array<string, mixed>
     */
    public function update(int $containerId, array $data, array $files, array $actor): array
    {
        $row = $this->find($containerId, $actor['organization_ids']);
        $this->guardLocks($row, $data, $files);
        $this->guardDescription($row, $data);
        $this->guardDraft($row, $files);
        $values = [];
        $type = $this->defaultType($row, $data);
        if ($type !== null) {
            $values['container_type'] = $type;
        }
        foreach (self::TEXT_FIELDS as $field) {
            if (array_key_exists($field, $data)) {
                $values[$field] = trim((string) $data[$field]) === '' ? null : trim((string) $data[$field]);
            }
        }
        foreach (['shipping_line', 'shipper', 'bl_consignee'] as $field) {
            if (!empty($values[$field])) {
                $values[$field] = mb_strtoupper($values[$field]);
            }
        }
        if (array_key_exists('freight_usd', $data)) {
            $this->guardFreight($containerId, $row, $data['freight_usd']);
            $values['freight_usd'] = $data['freight_usd'] === null || $data['freight_usd'] === '' ? null : round((float) $data['freight_usd'], 2);
        }
        foreach (['list_updated', 'telex', 'reservation_open', 'bl_official_confirmed'] as $flag) {
            if (array_key_exists($flag, $data)) {
                $values[$flag] = filter_var($data[$flag], FILTER_VALIDATE_BOOLEAN);
            }
        }
        foreach (self::FILES as $kind) {
            if (!empty($data['remove_'.$kind])) {
                $values[$kind.'_path'] = null;
                $values[$kind.'_name'] = null;
                if ($kind === 'bl_official') {
                    $values['bl_official_confirmed'] = false;
                }
                // El N. BL sale del BL draft: si se quita el documento se quita también su número.
                if ($kind === 'bl_draft' && !array_key_exists('bl_number', $data)) {
                    $values['bl_number'] = null;
                }
            }
            if (!empty($files[$kind])) {
                $values[$kind.'_path'] = $this->storeFile($files[$kind], 'china-contenedores', $kind.'-'.$containerId);
                $values[$kind.'_name'] = $files[$kind]->getClientOriginalName();
            }
        }
        if (!empty($files['bl_draft'])) {
            // El N. BL sale del documento (Excel, Word o PDF); si no se encuentra se conserva el que ya tenía.
            $detected = $this->blDraft->blNumber($files['bl_draft']);
            if ($detected !== null) {
                $values['bl_number'] = $detected;
            }
        }

        DB::transaction(function () use ($containerId, $values, $actor) {
            ChinaContainerStage::query()->updateOrCreate(['container_id' => $containerId], $values + ['updated_by' => $actor['id']]);
            if (array_key_exists('container_type', $values)) {
                ContenedorCubicaje::sincronizarDesdeChina($containerId, $values['container_type']);
            }
            foreach ([ChinaShippingOption::KIND_LINE => 'shipping_line', ChinaShippingOption::KIND_SHIPPER => 'shipper'] as $kind => $field) {
                if (!empty($values[$field])) {
                    ChinaShippingOption::query()->firstOrCreate(['kind' => $kind, 'name' => $values[$field]]);
                }
            }
        });
        // Una sola reconstrucción: CERRADO (china_cerrado_at) no cambia la fila que se devuelve.
        $this->memo = [];
        $updated = $this->find($containerId, $actor['organization_ids']);
        $this->sincronizarCerrado($containerId, $updated);
        // El detalle del consolidado (BL y documentos) se lee desde Carga Consolidada, que tiene caché propia.
        app(CargaConsolidadaCacheService::class)->invalidateModule();

        return $updated;
    }

    /**
     * Alinea china_cerrado_at con las 3 etapas para todos los consolidados candidatos:
     * marca la fecha si están COMPLETADO y las 3 etapas listas; la limpia si alguna etapa volvió atrás.
     *
     * @return array{revisados: int, marcados: int, limpiados: int}
     */
    public function sincronizarCerrados(bool $dryRun = false): array
    {
        $candidatos = Contenedor::query()->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where(fn ($query) => $query->where('estado_china', Contenedor::CONTEDOR_CERRADO)->orWhereNotNull('china_cerrado_at'))
            ->get(['id', 'organizacion_id']);
        $resumen = ['revisados' => $candidatos->count(), 'marcados' => 0, 'limpiados' => 0];
        if ($candidatos->isEmpty()) {
            return $resumen;
        }

        $organizationIds = $candidatos->pluck('organizacion_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
        $rows = $this->rows($organizationIds)->keyBy('id');
        foreach ($candidatos as $contenedor) {
            // Fuera del flujo de China (p. ej. cerrados antes de borradores_desde): no se toca.
            $row = $rows->get((int) $contenedor->id);
            if ($row === null) {
                continue;
            }
            $accion = $this->sincronizarCerrado((int) $contenedor->id, $row, $dryRun);
            if ($accion === 'marcar') {
                $resumen['marcados']++;
            } elseif ($accion === 'limpiar') {
                $resumen['limpiados']++;
            }
        }

        return $resumen;
    }

    /**
     * CERRADO = consolidado COMPLETADO con las 3 etapas listas. Devuelve la acción aplicada: 'marcar', 'limpiar' o null.
     *
     * @param  array<string, mixed>  $row
     */
    private function sincronizarCerrado(int $containerId, array $row, bool $dryRun = false): ?string
    {
        $contenedor = Contenedor::query()->withoutGlobalScopes()->find($containerId);
        if (!$contenedor) {
            return null;
        }
        $debeEstarCerrado = $contenedor->estado_china === Contenedor::CONTEDOR_CERRADO && (bool) ($row['progress']['complete'] ?? false);
        $accion = match (true) {
            $debeEstarCerrado && !$contenedor->china_cerrado_at => 'marcar',
            !$debeEstarCerrado && $contenedor->china_cerrado_at !== null => 'limpiar',
            default => null,
        };
        if ($accion !== null && !$dryRun) {
            $contenedor->forceFill(['china_cerrado_at' => $accion === 'marcar' ? now() : null])->save();
        }

        return $accion;
    }

    /** @return array{lines: array<int, string>, shippers: array<int, string>, container_types: array<int, string>} */
    public function options(): array
    {
        $names = fn (string $kind) => ChinaShippingOption::query()->where('kind', $kind)->orderBy('name')->pluck('name')->map(fn ($name) => (string) $name);
        $lines = $names(ChinaShippingOption::KIND_LINE)->concat(['MAERSK', 'MSC', 'COSCO', 'HAPAG-LLOYD', 'CMA CGM', 'ONE'])->unique()->sort()->values()->all();

        return ['lines' => $lines, 'shippers' => $names(ChinaShippingOption::KIND_SHIPPER)->all(), 'container_types' => ChinaContainerRules::CONTAINER_TYPES];
    }

    /**
     * Países de todos los consolidados de los socios (filtro País de Estado de contenedores),
     * aunque hoy no tengan un contenedor en la lista.
     *
     * @param  array<int, int>  $organizationIds
     * @return array<int, string>
     */
    public function countries(array $organizationIds): array
    {
        return $this->rows($organizationIds)->pluck('country')->filter()->unique()->sort()->values()->all();
    }

    /**
     * Un voucher puede pagar varios contenedores; sin voucher el pago queda como confirmado manualmente.
     *
     * @param  array<int, int>  $containerIds
     * @param  array{id: int|null, organization_ids: array<int, int>}  $actor
     */
    public function payFreight(array $containerIds, string $paidOn, ?UploadedFile $voucher, float $rate, array $actor): ChinaFreightPayment
    {
        $containerIds = array_values(array_unique(array_map('intval', $containerIds)));
        if ($containerIds === []) {
            throw new ChinaBillingException('Selecciona al menos un contenedor.');
        }
        $amounts = [];
        foreach ($containerIds as $id) {
            $row = $this->find($id, $actor['organization_ids']);
            if ($row['freight']['paid']) {
                throw new ChinaBillingException('El flete de '.$row['label'].' ya está pagado.', 409);
            }
            if ((float) $row['data']['freight_usd'] <= 0) {
                throw new ChinaBillingException($row['label'].' no tiene precio de flete.');
            }
            $amounts[$id] = (float) $row['data']['freight_usd'];
        }
        $path = $voucher ? $this->storeFile($voucher, 'china-contenedores', 'flete-'.$containerIds[0]) : null;

        $payment = DB::transaction(function () use ($amounts, $paidOn, $voucher, $path, $rate, $actor) {
            $taken = ChinaFreightPaymentItem::query()->whereIn('container_id', array_keys($amounts))->lockForUpdate()->exists();
            if ($taken) {
                throw new ChinaBillingException('Uno de los fletes ya está pagado.', 409);
            }
            $usd = array_sum($amounts);
            $payment = ChinaFreightPayment::query()->create([
                'paid_on' => $paidOn, 'manual' => $voucher === null, 'exchange_rate' => $rate, 'usd_amount' => round($usd, 2),
                'yuan_amount' => round($usd * $rate, 2), 'voucher_path' => $path, 'voucher_name' => $voucher?->getClientOriginalName(),
                'created_by' => $actor['id'],
            ]);
            foreach ($amounts as $containerId => $amount) {
                $payment->items()->create(['container_id' => $containerId, 'usd_amount' => $amount]);
            }

            return $payment;
        });
        $this->memo = [];

        return $payment;
    }

    public function freightPayment(int $paymentId): ChinaFreightPayment
    {
        $payment = ChinaFreightPayment::query()->with('items')->find($paymentId);
        if (!$payment) {
            throw new ChinaBillingException('Pago de flete no encontrado.', 404);
        }

        return $payment;
    }

    /** @param  array{organization_ids: array<int, int>}  $actor */
    public function cancelFreight(int $paymentId, array $actor): void
    {
        $payment = $this->freightPayment($paymentId);
        foreach ($payment->items as $item) {
            $this->find((int) $item->container_id, $actor['organization_ids']);
        }
        DB::transaction(function () use ($payment) {
            $payment->items()->delete();
            $payment->delete();
        });
        $this->memo = [];
    }

    /**
     * Guardar el archivo de un cierre, voucher o BL.
     */
    public function storeFile(UploadedFile $file, string $directory, string $prefix): string
    {
        $extension = strtolower($file->getClientOriginalExtension() ?: 'pdf');

        return $this->storageFinalizeCdnPath($this->storageStoreUpload($file, $directory, $prefix.'-'.now()->format('YmdHisv').'.'.$extension));
    }

    public function url(?string $path): ?string
    {
        return $path ? $this->cdnStorageUrl($path) : null;
    }

    /**
     * @param  array<int, int>  $organizationIds
     * @return Collection<int, array<string, mixed>>
     */
    private function build(array $organizationIds): Collection
    {
        $today = ChinaCashRules::today();
        $since = config('china_billing.borradores_desde');
        $stagesDesde = (string) config('china_billing.pendientes_desde', '');
        $containers = Contenedor::query()->withoutGlobalScopes()->with('pais')
            ->whereNull('deleted_at')
            ->whereIn('organizacion_id', $organizationIds)
            ->where(fn ($query) => $query->whereNull('empresa')->orWhere('empresa', '!=', '1'))
            // Los cerrados antes del inicio del flujo no se arrastran (igual que en Operaciones).
            ->where(fn ($query) => $query->whereNull('estado_china')
                ->orWhere('estado_china', '!=', Contenedor::CONTEDOR_CERRADO)
                ->when($since, fn ($inner, $date) => $inner->orWhereRaw('DATE(COALESCE(lista_embarque_uploaded_at, f_cierre)) >= ?', [$date]))
                ->when(!$since, fn ($inner) => $inner->orWhere('estado_china', Contenedor::CONTEDOR_CERRADO)))
            ->get();
        $ids = $containers->pluck('id')->map(fn ($id) => (int) $id)->all();
        $stages = ChinaContainerStage::query()->whereIn('container_id', $ids)->get()->keyBy('container_id');
        $cbm = DB::table('contenedor_consolidado_cotizacion_proveedores as p')
            ->join('contenedor_consolidado_cotizacion as c', 'c.id', '=', 'p.id_cotizacion')
            ->whereIn('p.id_contenedor', $ids)->whereNull('c.deleted_at')->where('c.estado_cotizador', 'CONFIRMADO')
            ->groupBy('p.id_contenedor')->selectRaw('p.id_contenedor, COALESCE(SUM(p.cbm_total_china), 0) as cbm')->pluck('cbm', 'id_contenedor');
        $operations = $this->billing->operations($organizationIds, null, null)->whereNotNull('container_id')->keyBy('container_id');
        $drafts = $this->drafts->list($organizationIds)->keyBy('container_id');
        $freights = ChinaFreightPaymentItem::query()->with('payment')->whereIn('container_id', $ids)->get()->keyBy('container_id');
        $names = $this->billing->organizationNames($organizationIds);

        /** @var Collection<int, array<string, mixed>> $rows */
        $rows = $containers->toBase()->map(function (Contenedor $container) use ($today, $stages, $cbm, $operations, $drafts, $freights, $names, $stagesDesde) {
            $id = (int) $container->id;
            $data = $this->stageData($stages->get($id), $container);
            $closed = $container->estado_china === Contenedor::CONTEDOR_CERRADO;
            $closingOn = $this->date($container->f_cierre);
            $operation = $operations->get($id);
            $metrics = $operation ? ChinaBillingCalculator::operationMetrics($operation) : null;
            $freight = $freights->get($id)?->payment;
            $collection = match (true) {
                !$metrics => 'none',
                in_array($metrics['status'], [ChinaBillingCalculator::STATUS_CONFIRMED, ChinaBillingCalculator::STATUS_IN_CASH], true) && $metrics['partner_status'] === 'paid' => 'paid',
                $metrics['confirmed'] > 0 => 'partial',
                default => 'pending',
            };

            return [
                'id' => $id,
                // Como en la tabla: «Consolidado #24-2026» (año de inicio del consolidado).
                'label' => 'Consolidado #'.$container->cargaConParte().($container->f_inicio ? '-'.date('Y', strtotime((string) $container->f_inicio)) : ''),
                'country' => (string) ($container->pais->No_Pais ?? ''),
                // N° de consolidado tal cual (19A, 20…): Flujo de caja lo muestra como «Flete PERU20».
                'number' => (string) $container->cargaConParte(),
                'organization_id' => (int) $container->organizacion_id,
                'client' => $names[(int) $container->organizacion_id]['name'] ?? (string) $container->empresa,
                'closed' => $closed,
                'closed_on' => $this->date($container->lista_embarque_uploaded_at ?: $container->f_cierre),
                // Flujo 3: la fecha mostrada es la de cierre del consolidado.
                'closing_on' => $this->date($container->f_cierre),
                'cbm' => round((float) ($cbm[$id] ?? 0), 3),
                'data' => $data,
                'bl_draft_url' => $this->url($data['bl_draft_path']),
                'bl_official_url' => $this->url($data['bl_official_path']),
                'filling_report_url' => $this->url($stages->get($id)->filling_report_path ?? null),
                // CFG-26-0074: en Pro Business la mercadería la registra primero Importaciones.
                'bl_description_lock' => $this->descriptionLock($data, (int) $container->organizacion_id),
                'operation' => $operation ? ['id' => (int) $operation->id, 'code' => $operation->code, 'status' => $metrics['status'], 'pending' => $metrics['pending']] : null,
                'operation_to_approve' => $drafts->has($id),
                'suggested_type' => $this->suggestedType($data, $container),
                'collection' => $collection,
                'freight' => [
                    'paid' => $freight !== null, 'payment_id' => $freight ? (int) $freight->id : null, 'code' => $freight ? sprintf('PF-%04d', $freight->id) : null,
                    'usd_amount' => $freight?->usd_amount, 'paid_on' => $freight?->paid_on,
                    'manual' => (bool) ($freight->manual ?? false), 'voucher_name' => $freight?->voucher_name, 'voucher_url' => $this->url($freight?->voucher_path),
                ],
                'cubicaje_maximo' => ContenedorCubicaje::maximo($container),
                'progress' => ChinaContainerRules::progress(
                    $data,
                    (float) ($cbm[$id] ?? 0),
                    $closed,
                    $operation !== null,
                    $today,
                    ContenedorCubicaje::definido($container)
                        ? min(ContenedorCubicaje::maximo($container), ChinaContainerRules::CBM_TO_UNLOCK)
                        : null
                ),
                // PRY-26-0005: etapas solo desde el corte de consolidados (#20-2026); los anteriores salen sin estado de etapas.
                'stages_visible' => $stagesDesde === '' || $closingOn === null || $closingOn >= $stagesDesde,
                'status' => ChinaContainerRules::status([
                    'sailing_on' => $data['sailing_on'], 'arrival_on' => $data['arrival_on'],
                    // BL oficial: con el PDF o confirmado a mano sin PDF.
                    'has_bl' => $data['bl_official_path'] !== null || $data['bl_official_confirmed'],
                    'telex' => $data['telex'], 'collected' => $collection === 'paid', 'freight_paid' => $freight !== null,
                ], $today),
            ];
        })->values();

        return $rows;
    }

    /**
     * Datos de la etapa; lo que China no escribió se completa con lo de Documentación.
     *
     * @return array<string, mixed>
     */
    public function stageData(?ChinaContainerStage $stage, Contenedor $container): array
    {
        $data = [];
        foreach (self::TEXT_FIELDS as $field) {
            $data[$field] = $stage->{$field} ?? null;
        }
        foreach (self::FILES as $kind) {
            $data[$kind.'_path'] = $stage->{$kind.'_path'} ?? null;
            $data[$kind.'_name'] = $stage->{$kind.'_name'} ?? null;
        }
        $data['freight_usd'] = isset($stage->freight_usd) ? (float) $stage->freight_usd : null;
        $data['list_updated'] = (bool) ($stage->list_updated ?? false);
        $data['telex'] = (bool) ($stage->telex ?? false);
        $data['bl_official_confirmed'] = (bool) ($stage->bl_official_confirmed ?? false);
        $data['requested_type'] = $stage->requested_type ?? null;
        $data['filling_report_name'] = $stage->filling_report_name ?? null;
        $data['house'] = (int) $container->organizacion_id === Usuario::ID_ORGANIZACION_ADMIN;
        $data['reservation_open'] = (bool) ($stage->reservation_open ?? false);
        $data['own_reservation'] = array_filter(array_keys(ChinaContainerRules::RESERVATION), fn (string $key) => !empty($data[$key])) !== [];
        // Mientras China no los escriba se muestran los que ya puso Documentación.
        $data['sailing_on'] ??= $this->date($container->fecha_zarpe);
        $data['arrival_on'] ??= $this->date($container->fecha_arribo);
        $data['shipping_line'] ??= $container->naviera ?: null;
        if ($data['house']) {
            $data['destination_port'] ??= ChinaContainerRules::HOUSE_PORT;
        }

        return $data;
    }

    private function date(mixed $value): ?string
    {
        $text = trim((string) $value);

        return $text === '' || str_starts_with($text, '0000') ? null : CarbonImmutable::parse($text)->toDateString();
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $data
     * @param  array<string, UploadedFile|null>  $files
     */
    private function guardLocks(array $row, array $data, array $files): void
    {
        $groups = [
            0 => ['destination_port', ...array_keys(ChinaContainerRules::RESERVATION)],
            1 => ['list_updated', 'bl_consignee', 'bl_description'],
            2 => ['bl_number', 'bl_draft', 'remove_bl_draft'],
        ];
        $sent = array_merge(array_keys($data), array_keys(array_filter($files)));
        foreach ($groups as $index => $fields) {
            $stage = $row['progress']['stages'][$index];
            // Un contenedor que ya está en Estado de contenedores se edita completo desde su panel.
            if ($stage['locked'] && !$row['closed'] && array_intersect($fields, $sent) !== []) {
                throw new ChinaBillingException($stage['lock_message'].'.', 409);
            }
        }
    }

    /** @param  array<string, mixed>  $data */
    private function suggestedType(array $data, Contenedor $container): string
    {
        $defined = (string) $container->tipo_contenedor;

        return $data['requested_type'] ?: (in_array($defined, ChinaContainerRules::CONTAINER_TYPES, true) ? $defined : ContainerAreaRules::DEFAULT_TYPE);
    }

    /** @param  array<string, mixed>  $data */
    private function descriptionLock(array $data, int $organizationId): ?string
    {
        // Los consolidados de socios no pasan por Importaciones: ahí la sigue escribiendo China.
        if ($organizationId !== Usuario::ID_ORGANIZACION_ADMIN) {
            return null;
        }

        return match (true) {
            empty($data['bl_description']) => 'Importaciones aún no registra los productos del BL',
            !empty($data['bl_draft_path']) => 'Con el BL draft subido los productos del BL ya no se editan',
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $data
     */
    private function guardDescription(array $row, array $data): void
    {
        if ($row['bl_description_lock'] !== null && array_key_exists('bl_description', $data)
            && trim((string) $data['bl_description']) !== trim((string) $row['data']['bl_description'])) {
            throw new ChinaBillingException($row['bl_description_lock'].'.', 409);
        }
        // Lo que registró Importaciones se puede corregir, no dejar incompleto.
        if ($row['data']['house'] && array_key_exists('bl_description', $data) && trim((string) $data['bl_description']) !== trim((string) $row['data']['bl_description'])
            && !ContainerAreaRules::goodsComplete(ChinaBlGoods::parse((string) $data['bl_description']))) {
            throw new ChinaBillingException('Registra los '.ContainerAreaRules::BL_PRODUCTS.' productos con nombre y HS Code de 6 dígitos.');
        }
    }

    /**
     * El BL draft se arma con los productos que registra Importaciones.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, UploadedFile|null>  $files
     */
    private function guardDraft(array $row, array $files): void
    {
        if (!empty($files['bl_draft']) && $row['data']['house'] && empty($row['data']['bl_description'])) {
            throw new ChinaBillingException('Importaciones aún no registra los productos del BL.', 409);
        }
    }

    /**
     * Al llenar la reserva sin elegir tipo queda el que solicitó Ventas (o 40 HQ), que es el que ya se muestra.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $data
     */
    private function defaultType(array $row, array $data): ?string
    {
        $fields = array_keys(ChinaContainerRules::reservationFields($row['data']));
        if (!$row['data']['house'] || $row['data']['container_type'] || array_key_exists('container_type', $data) || array_intersect($fields, array_keys($data)) === []) {
            return null;
        }

        return (string) $row['suggested_type'];
    }

    /** @param  array<string, mixed>  $row */
    private function guardFreight(int $containerId, array $row, mixed $value): void
    {
        if ($row['freight']['paid'] && abs((float) $value - (float) $row['data']['freight_usd']) > 0.004) {
            throw new ChinaBillingException('El flete ya está pagado: anula el pago para cambiar el precio.', 409);
        }
    }
}
