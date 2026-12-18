<?php

namespace App\Services\Integration;

use App\Models\CargaConsolidada\AlmacenInspection;
use App\Models\CargaConsolidada\CotizacionProveedor;
use App\Support\Storage\LegacyInspectionAssets;
use App\Support\Storage\StoragePathSanitizer;
use App\Traits\FileTrait;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * Recepciones de bodega (CBM real, peso, bultos, fotos) de UNA organización.
 * El código de proveedor es el shipping mark impreso en los bultos.
 */
class RecepcionBodegaService
{
    use FileTrait;

    /**
     * @param array{code_supplier?: string, search?: string, fecha_desde?: string, fecha_hasta?: string} $filtros
     */
    public function listar(int $orgId, array $filtros, int $perPage): LengthAwarePaginator
    {
        $query = $this->base($orgId);
        $codigo = trim((string) ($filtros['code_supplier'] ?? ''));
        if ($codigo !== '') {
            $query->where('code_supplier', $codigo);
        }
        $search = trim((string) ($filtros['search'] ?? ''));
        if ($search !== '') {
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $query->where(function (Builder $q) use ($like) {
                $q->where('code_supplier', 'like', $like)
                    ->orWhere('supplier', 'like', $like)
                    ->orWhereHas('cotizacion', function (Builder $cotizacion) use ($like) {
                        $cotizacion->where('nombre', 'like', $like);
                    });
            });
        }
        if (!empty($filtros['fecha_desde'])) {
            $query->whereDate('arrive_date_china', '>=', $filtros['fecha_desde']);
        }
        if (!empty($filtros['fecha_hasta'])) {
            $query->whereDate('arrive_date_china', '<=', $filtros['fecha_hasta']);
        }

        return $query
            ->orderByDesc('arrive_date_china')
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    public function encontrar(int $orgId, int $proveedorId): ?CotizacionProveedor
    {
        return $this->base($orgId)->where('contenedor_consolidado_cotizacion_proveedores.id', $proveedorId)->first();
    }

    public function archivo(int $orgId, int $proveedorId, int $archivoId): ?AlmacenInspection
    {
        $proveedor = $this->encontrar($orgId, $proveedorId);
        if (!$proveedor) {
            return null;
        }

        return AlmacenInspection::query()
            ->where('id', $archivoId)
            ->where('id_proveedor', $proveedor->id)
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    public function fila(CotizacionProveedor $proveedor): array
    {
        $cotizacion = $proveedor->cotizacion;
        $contenedor = $proveedor->contenedor;
        $fotos = [];
        foreach ($proveedor->inspectionAlmacen as $archivo) {
            $fotos[] = $this->foto($archivo);
        }

        return [
            'id' => (int) $proveedor->id,
            'code_supplier' => $proveedor->code_supplier,
            'shipping_mark' => $proveedor->code_supplier,
            'id_cotizacion' => $proveedor->id_cotizacion ? (int) $proveedor->id_cotizacion : null,
            'cliente' => $cotizacion ? $cotizacion->nombre : null,
            'consolidado' => $contenedor ? $contenedor->carga : null,
            'cbm_real' => $proveedor->cbm_total_china !== null ? (float) $proveedor->cbm_total_china : null,
            'peso' => $proveedor->peso_china !== null ? (float) $proveedor->peso_china : null,
            'bultos' => $proveedor->qty_box_china !== null ? (float) $proveedor->qty_box_china : null,
            'pallets' => $proveedor->qty_pallet_china !== null ? (float) $proveedor->qty_pallet_china : null,
            'fecha_llegada' => $proveedor->arrive_date_china
                ? substr((string) $proveedor->arrive_date_china, 0, 10)
                : null,
            'fotos' => $fotos,
        ];
    }

    /**
     * @return array{id: int, nombre: string|null, tipo: string|null, bytes: int|null, url: string|null}
     */
    public function foto(AlmacenInspection $archivo): array
    {
        return [
            'id' => (int) $archivo->id,
            'nombre' => $archivo->file_name,
            'tipo' => $archivo->file_type,
            'bytes' => $archivo->file_size !== null ? (int) $archivo->file_size : null,
            'url' => $this->urlPublica($archivo->file_path),
        ];
    }

    /**
     * Misma resolución que el panel de almacén: legacy en el front, el resto en el CDN.
     */
    public function urlPublica(?string $path): ?string
    {
        if ($path === null || trim($path) === '') {
            return null;
        }

        $path = trim(str_replace('\\', '/', $path));
        if (filter_var($path, FILTER_VALIDATE_URL)) {
            return $path;
        }

        $relative = ltrim($path, '/');
        if (LegacyInspectionAssets::isRelocatedPath($relative)) {
            return LegacyInspectionAssets::cdnUrl($relative);
        }

        if (stripos($relative, 'assets/') === 0) {
            $front = rtrim((string) config('manual_usuario.front_public_url', ''), '/');
            if ($front === '') {
                $front = 'https://intranet.probusiness.pe';
            }

            return $front . '/' . StoragePathSanitizer::encodeRelativePathForUrl($relative);
        }

        return $this->cdnStorageUrl($relative) ?: $this->generateImageUrl($relative);
    }

    /**
     * https y host público. Rechaza localhost, IPs privadas y metadata.
     */
    public function urlAvisoPermitida(string $url): bool
    {
        $partes = parse_url($url);
        if (!is_array($partes) || ($partes['scheme'] ?? '') !== 'https' || empty($partes['host'])) {
            return false;
        }
        if (isset($partes['user']) || isset($partes['pass'])) {
            return false;
        }
        $host = strtolower((string) $partes['host']);
        if ($host === 'localhost' || substr($host, -6) === '.local' || substr($host, -10) === '.internal') {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return $this->ipPublica($host);
        }
        $ips = @gethostbynamel($host);
        if (!is_array($ips) || $ips === []) {
            return false;
        }
        foreach ($ips as $ip) {
            if (!$this->ipPublica($ip)) {
                return false;
            }
        }

        return true;
    }

    private function ipPublica(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    private function base(int $orgId): Builder
    {
        return CotizacionProveedor::query()
            ->with(['cotizacion', 'contenedor', 'inspectionAlmacen'])
            ->where('contenedor_consolidado_cotizacion_proveedores.organizacion_id', $orgId)
            ->where(function (Builder $q) {
                $q->whereIn('estados_proveedor', ['R', 'INSPECTION', 'LOADED', 'NO LOADED'])
                    ->orWhere(function (Builder $medida) {
                        $medida->where('cbm_total_china', '>', 0)
                            ->whereNotNull('arrive_date_china');
                    });
            })
            ->whereHas('cotizacion', function (Builder $cotizacion) use ($orgId) {
                $cotizacion->where('organizacion_id', $orgId);
            });
    }
}
