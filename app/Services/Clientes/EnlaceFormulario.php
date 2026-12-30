<?php

namespace App\Services\Clientes;

use App\Models\CargaConsolidada\Cotizacion;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Enlace de los formularios del portal (entrega y comprobante).
 * Con el uuid de la cotización abre solo esa, para cualquier cuenta que tenga el enlace.
 * Los enlaces antiguos llevan el id del contenedor: ahí solo se ven las cotizaciones de la propia cuenta.
 */
class EnlaceFormulario
{
    private function __construct(
        public readonly int $idContenedor,
        public readonly ?Cotizacion $cotizacion,
    ) {
    }

    public static function resolver(string $referencia): ?self
    {
        if (ctype_digit($referencia)) {
            return new self((int) $referencia, null);
        }
        if (!Str::isUuid($referencia)) {
            return null;
        }

        $cotizacion = Cotizacion::where('uuid', $referencia)->first();
        $idContenedor = $cotizacion ? (int) $cotizacion->getAttribute('id_contenedor') : 0;

        return $idContenedor > 0 ? new self($idContenedor, $cotizacion) : null;
    }

    public function permite(Cotizacion $cotizacion, User $user): bool
    {
        if ($this->cotizacion) {
            return (int) $this->cotizacion->getKey() === (int) $cotizacion->getKey();
        }

        return CotizacionDelCliente::pertenece($cotizacion, $user);
    }

    /** Referencia para armar el enlace: el uuid; el id del contenedor solo si la cotización aún no tiene uuid. */
    public static function referencia(mixed $uuid, int $idContenedor): string
    {
        $uuid = trim((string) $uuid);

        return $uuid !== '' ? $uuid : (string) $idContenedor;
    }
}
