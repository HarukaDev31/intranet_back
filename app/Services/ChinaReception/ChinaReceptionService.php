<?php

namespace App\Services\ChinaReception;

use App\Exceptions\ChinaBillingException;
use App\Models\CargaConsolidada\AlmacenDocumentacion;
use App\Models\CargaConsolidada\AlmacenInspection;
use App\Models\CargaConsolidada\Contenedor;
use App\Models\CargaConsolidada\Cotizacion;
use App\Models\CargaConsolidada\CotizacionProveedor;
use App\Models\ChinaReception\ChinaSupplierPallet;
use App\Models\ChinaReception\ChinaSupplierReception;
use App\Models\Organizacion;
use App\Services\Integration\RecepcionBodegaService;
use App\Services\CargaConsolidada\RotuladoPdfService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Recepción en China por proveedor (Seguimiento / Customers): detalle de cajas y pallets, archivos y qué falta.
 *
 * @phpstan-import-type Reception from ChinaReceptionRules
 */
class ChinaReceptionService
{
    /** Proveedores por consulta, para no armar un IN enorme. */
    private const CHUNK = 500;

    public function __construct(private readonly RecepcionBodegaService $files, private readonly RotuladoPdfService $rotulado)
    {
    }

    /**
     * Qué le falta a cada proveedor de las cotizaciones indicadas.
     *
     * @param  array<int, int>  $quoteIds
     * @return array<int, array<int, array<int, string>>>  [cotización => [proveedor => faltantes]]
     */
    public function missingByQuote(array $quoteIds): array
    {
        $result = [];
        foreach (array_chunk($quoteIds, self::CHUNK) as $ids) {
            $suppliers = CotizacionProveedor::query()->toBase()->whereIn('id_cotizacion', $ids)
                ->get(['id', 'id_cotizacion', 'qty_box_china', 'qty_pallet_china', 'cbm_total_china', 'peso_china']);
            $supplierIds = array_values($suppliers->pluck('id')->map(fn ($id): int => (int) $id)->all());
            $receptions = $this->receptions($suppliers);
            $documents = $this->countFiles(AlmacenDocumentacion::class, $supplierIds);
            $media = $this->countFiles(AlmacenInspection::class, $supplierIds);
            foreach ($suppliers as $supplier) {
                $id = (int) $supplier->id;
                $result[(int) $supplier->id_cotizacion][$id] = ChinaReceptionRules::missing($receptions[$id], $documents[$id] ?? 0, $media[$id] ?? 0);
            }
        }

        return $result;
    }

    /**
     * Cliente completo = todos sus proveedores completos.
     *
     * @param  array<int, array<int, string>>  $suppliers
     */
    public static function customerComplete(array $suppliers): bool
    {
        return $suppliers !== [] && array_filter($suppliers) === [];
    }

    /**
     * Shipping mark = rotulado general del proveedor en PDF, el mismo que recibe el cliente. Solo se genera: no avisa ni marca envío.
     *
     * @param  array<int, int>  $organizationIds
     * @return array{name: string, content: string}
     */
    public function shippingMark(int $supplierId, array $organizationIds): array
    {
        $supplier = CotizacionProveedor::query()->find($supplierId);
        $quote = $supplier ? Cotizacion::query()->find($supplier->id_cotizacion) : null;
        $container = $quote ? Contenedor::query()->whereIn('organizacion_id', $organizationIds)->find($quote->id_contenedor) : null;
        if (! $supplier || ! $quote || ! $container) {
            throw new ChinaBillingException('Proveedor no encontrado.', 404);
        }

        $code = (string) $supplier->code_supplier;
        $html = $this->rotulado->buildHtmlForCotizacion((string) $quote->nombre, $code, (string) $container->carga, $quote);

        return [
            'name' => 'Shipping-mark-'.(preg_replace('/[^A-Za-z0-9_-]+/', '_', $code) ?: $supplierId).'.pdf',
            'content' => $this->rotulado->renderPdf($html),
        ];
    }

    /**
     * Todo lo que muestra el panel lateral, en una sola petición por cliente.
     *
     * @param  array<int, int>  $organizationIds
     * @return array{partner: string|null, suppliers: array<int, array<string, mixed>>}
     */
    public function panel(int $quoteId, array $organizationIds): array
    {
        $container = Contenedor::query()
            ->whereIn('organizacion_id', $organizationIds)
            ->whereIn('id', DB::table('contenedor_consolidado_cotizacion')->select('id_contenedor')->where('id', $quoteId)->whereNull('deleted_at'))
            ->first(['id', 'organizacion_id']);
        if (! $container) {
            throw new ChinaBillingException('Cliente no encontrado.', 404);
        }

        $suppliers = CotizacionProveedor::query()->toBase()->where('id_cotizacion', $quoteId)->orderBy('id')
            ->get(['id', 'id_cotizacion', 'qty_box_china', 'qty_pallet_china', 'cbm_total_china', 'peso_china', 'estados_proveedor', 'arrive_date_china']);
        $ids = $suppliers->pluck('id')->all();
        $receptions = $this->receptions($suppliers);
        $documents = AlmacenDocumentacion::query()->whereIn('id_proveedor', $ids)->orderBy('id')->get()->groupBy('id_proveedor');
        $media = AlmacenInspection::query()->whereIn('id_proveedor', $ids)->orderBy('id')->get()->groupBy('id_proveedor');

        return [
            'partner' => Organizacion::query()->where('ID_Organizacion', $container->organizacion_id)->value('No_Organizacion'),
            'suppliers' => array_values($suppliers->map(function (object $supplier) use ($receptions, $documents, $media): array {
                $reception = $receptions[(int) $supplier->id];
                $docs = $this->fileRows($documents->get($supplier->id));
                $photos = $this->fileRows($media->get($supplier->id));

                return $reception + [
                    'id' => (int) $supplier->id,
                    'status' => $supplier->estados_proveedor,
                    'arrive_date' => $supplier->arrive_date_china ? substr((string) $supplier->arrive_date_china, 0, 10) : null,
                    'missing' => ChinaReceptionRules::missing($reception, count($docs), count($photos)),
                    'documents' => $docs,
                    'media' => $photos,
                ];
            })->all()),
        ];
    }

    /**
     * Guarda el detalle; los totales los guarda quien llama, junto con los avisos de siempre.
     *
     * @param  Reception  $reception
     */
    public function store(int $supplierId, array $reception, ?int $userId): void
    {
        DB::transaction(function () use ($supplierId, $reception, $userId): void {
            ChinaSupplierReception::query()->updateOrCreate(['supplier_id' => $supplierId], [
                'box_cbm' => $reception['box_cbm'],
                'box_kg' => $reception['box_kg'],
                'pallet_weight_total' => $reception['pallet_weight_total'],
                'updated_by' => $userId,
            ]);
            ChinaSupplierPallet::query()->where('supplier_id', $supplierId)->delete();
            $now = now();
            $rows = [];
            foreach ($reception['pallets'] as $index => $pallet) {
                $rows[] = [
                    'supplier_id' => $supplierId, 'position' => $index + 1,
                    'length_cm' => $pallet['length'], 'width_cm' => $pallet['width'], 'height_cm' => $pallet['height'],
                    'weight_kg' => $pallet['weight'], 'created_at' => $now, 'updated_at' => $now,
                ];
            }
            if ($rows !== []) {
                ChinaSupplierPallet::query()->insert($rows);
            }
        });
    }

    /**
     * @param  Collection<int, \stdClass>  $suppliers
     * @return array<int, Reception>
     */
    private function receptions(Collection $suppliers): array
    {
        $ids = $suppliers->pluck('id')->all();
        $details = ChinaSupplierReception::query()->whereIn('supplier_id', $ids)->get()->keyBy('supplier_id');
        $pallets = [];
        foreach (ChinaSupplierPallet::query()->whereIn('supplier_id', $ids)->orderBy('position')->get() as $pallet) {
            $pallets[$pallet->supplier_id][] = [
                'length' => $pallet->length_cm, 'width' => $pallet->width_cm, 'height' => $pallet->height_cm, 'weight' => $pallet->weight_kg,
            ];
        }

        $result = [];
        foreach ($suppliers as $supplier) {
            $id = (int) $supplier->id;
            $detail = $details->get($id);
            $result[$id] = ChinaReceptionRules::resolve(
                ['qty_box' => (float) $supplier->qty_box_china, 'qty_pallet' => (float) $supplier->qty_pallet_china, 'cbm' => (float) $supplier->cbm_total_china, 'kg' => (float) $supplier->peso_china],
                $detail ? ['box_cbm' => $detail->box_cbm, 'box_kg' => $detail->box_kg, 'pallet_weight_total' => $detail->pallet_weight_total] : null,
                $pallets[$id] ?? []
            );
        }

        return $result;
    }

    /**
     * @param  class-string<AlmacenDocumentacion|AlmacenInspection>  $model
     * @param  array<int, int>  $supplierIds
     * @return array<int, int>
     */
    private function countFiles(string $model, array $supplierIds): array
    {
        return $model::query()->toBase()->whereIn('id_proveedor', $supplierIds)
            ->selectRaw('id_proveedor, COUNT(*) as total')->groupBy('id_proveedor')
            ->pluck('total', 'id_proveedor')->map(fn ($total): int => (int) $total)->all();
    }

    /**
     * @param  Collection<int, covariant AlmacenDocumentacion|AlmacenInspection>|null  $files
     * @return array<int, array{id: int, name: string|null, size: int, url: string|null}>
     */
    private function fileRows(?Collection $files): array
    {
        $rows = [];
        foreach ($files ?? [] as $file) {
            $rows[] = [
                'id' => (int) $file->getAttribute('id'),
                'name' => $file->getAttribute('file_name'),
                'size' => (int) $file->getAttribute('file_size'),
                'url' => $this->files->urlPublica($file->getAttribute('file_path')),
            ];
        }

        return $rows;
    }
}
