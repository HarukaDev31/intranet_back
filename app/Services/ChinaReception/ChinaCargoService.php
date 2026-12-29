<?php

namespace App\Services\ChinaReception;

use App\Exceptions\ChinaBillingException;
use App\Models\CargaConsolidada\Contenedor;
use App\Models\ChinaCaja\ChinaContainerStage;
use App\Models\ChinaReception\ChinaContainerDocument;
use App\Traits\FileTrait;
use App\Traits\UsesObjectStorage;
use Illuminate\Http\UploadedFile;

/** Un consolidado visto por China: datos, BL y documentos. */
class ChinaCargoService
{
    use FileTrait;
    use UsesObjectStorage;

    /**
     * @param  array<int, int>  $organizationIds
     * @return array<string, mixed>
     */
    public function detail(int $containerId, array $organizationIds): array
    {
        $container = $this->find($containerId, $organizationIds);
        $stage = ChinaContainerStage::query()->where('container_id', $containerId)->first();
        $year = $container->f_inicio ? date('Y', strtotime((string) $container->f_inicio)) : '';

        return [
            'id' => $containerId,
            'number' => $container->cargaConParte(),
            'label' => '#'.$container->cargaConParte().($year !== '' ? '-'.$year : ''),
            'country' => $container->pais->No_Pais ?? null,
            'country_iso2' => $container->paisFlag ? strtolower((string) $container->paisFlag->getAttribute('iso2')) : null,
            'closed' => $container->estado_china === Contenedor::CONTEDOR_CERRADO,
            'bl' => ChinaBlGoods::summary($stage->bl_consignee ?? null, $stage->bl_description ?? null),
            'documents' => $this->documents($container, $stage),
        ];
    }

    /**
     * @param  array<int, int>  $organizationIds
     * @return array<string, mixed>
     */
    public function addDocument(int $containerId, string $label, UploadedFile $file, ?int $userId, array $organizationIds): array
    {
        $this->find($containerId, $organizationIds);
        $extension = strtolower($file->getClientOriginalExtension());
        $path = $this->storageStoreUpload($file, 'china-consolidados', 'documento-'.$containerId.'-'.now()->format('YmdHisv').'.'.$extension);
        ChinaContainerDocument::query()->create([
            'container_id' => $containerId, 'kind' => ChinaContainerDocument::OTHER, 'label' => $label,
            'name' => $file->getClientOriginalName(), 'path' => $path, 'size' => (int) $file->getSize(), 'uploaded_by' => $userId,
        ]);

        return $this->detail($containerId, $organizationIds);
    }

    /**
     * Solo «Otro documento»: los demás se quitan desde su propio flujo.
     *
     * @param  array<int, int>  $organizationIds
     */
    public function removeDocument(int $containerId, int $documentId, array $organizationIds): void
    {
        $this->find($containerId, $organizationIds);
        $deleted = ChinaContainerDocument::query()
            ->where('container_id', $containerId)->where('kind', ChinaContainerDocument::OTHER)->where('id', $documentId)
            ->delete();
        if (! $deleted) {
            throw new ChinaBillingException('Documento no encontrado.', 404);
        }
    }

    /** Nombre original y tamaño de un packing recién subido (el archivo queda en el consolidado). */
    public function rememberPacking(int $containerId, string $kind, UploadedFile $file, string $path, ?int $userId): void
    {
        ChinaContainerDocument::query()->updateOrCreate(['container_id' => $containerId, 'kind' => $kind], [
            'label' => $kind === ChinaContainerDocument::PACKING_CHINA ? 'Packing China' : 'Packing Real',
            'name' => $file->getClientOriginalName(), 'path' => $path, 'size' => (int) $file->getSize(), 'uploaded_by' => $userId,
        ]);
    }

    /** @param  array<int, int>  $organizationIds */
    private function find(int $containerId, array $organizationIds): Contenedor
    {
        $container = Contenedor::query()->with(['pais', 'paisFlag'])->whereIn('organizacion_id', $organizationIds)->find($containerId);
        if (! $container) {
            throw new ChinaBillingException('Consolidado no encontrado.', 404);
        }

        return $container;
    }

    /** @return array<int, array<string, mixed>> */
    private function documents(Contenedor $container, ?ChinaContainerStage $stage): array
    {
        $rows = ChinaContainerDocument::query()->where('container_id', $container->id)->orderBy('id')->get();
        $packing = function (string $kind, string $label, ?string $path) use ($rows): array {
            // El nombre solo vale si corresponde al archivo vigente (pudo subirse desde otra pantalla).
            $meta = $rows->first(fn (ChinaContainerDocument $row): bool => $row->kind === $kind && $row->path === $path);

            return $this->document($kind, $label, $path, $meta?->name, $meta?->size);
        };

        $documents = [
            $packing(ChinaContainerDocument::PACKING_CHINA, 'Packing China', $container->lista_embarque_url),
            $packing(ChinaContainerDocument::PACKING_REAL, 'Packing Real', $container->lista_embarque_real_url),
            $this->document('bl_draft', 'BL draft', $stage->bl_draft_path ?? null, $stage->bl_draft_name ?? null),
            $this->document('bl_final', 'BL final', $stage->bl_official_path ?? null, $stage->bl_official_name ?? null),
        ];
        foreach ($rows->where('kind', ChinaContainerDocument::OTHER) as $row) {
            $documents[] = $this->document(ChinaContainerDocument::OTHER, $row->label, $row->path, $row->name, $row->size, $row->id);
        }

        return $documents;
    }

    /** @return array{key: string, id: int|null, label: string, file: array{name: string, size: int|null, url: string|null}|null} */
    private function document(string $key, string $label, ?string $path, ?string $name, ?int $size = null, ?int $id = null): array
    {
        $path = trim((string) $path);

        return ['key' => $key, 'id' => $id, 'label' => $label, 'file' => $path === '' ? null : [
            'name' => $name ?: basename((string) parse_url($path, PHP_URL_PATH)), 'size' => $size, 'url' => $this->cdnStorageUrl($path),
        ]];
    }
}
