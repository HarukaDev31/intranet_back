<?php

namespace App\Services\Clientes;

use App\Models\CargaConsolidada\Cotizacion;
use App\Models\User;
use App\Support\Organizacion\OrganizacionPortalUrls;
use App\Support\Phone\CountryPhoneHelper;

/**
 * ¿La cotización es del usuario del portal de clientes? Misma organización y coincidencia exacta de
 * correo, documento o teléfono. Los formularios del portal solo muestran y aceptan las cotizaciones propias.
 */
class CotizacionDelCliente
{
    private const MIN_DIGITOS_TELEFONO = 8;

    public static function pertenece(Cotizacion $cotizacion, User $user): bool
    {
        if (OrganizacionPortalUrls::orgIdFromParent($cotizacion) !== OrganizacionPortalUrls::orgIdFromParent($user)) {
            return false;
        }

        $correo = self::texto($cotizacion->getAttribute('correo'));
        if ($correo !== '' && $correo === self::texto($user->getAttribute('email'))) {
            return true;
        }

        $documento = self::texto($cotizacion->getAttribute('documento'));
        if ($documento !== '' && $documento === self::texto($user->getAttribute('dni'))) {
            return true;
        }

        $telefono = self::telefono($cotizacion->getAttribute('telefono'));
        if (strlen($telefono) < self::MIN_DIGITOS_TELEFONO) {
            return false;
        }

        return $telefono === self::telefono($user->getAttribute('whatsapp'))
            || $telefono === self::telefono($user->getAttribute('phone'));
    }

    private static function texto(mixed $valor): string
    {
        return mb_strtolower(trim((string) $valor));
    }

    /** Número nacional (sin prefijo de país), solo dígitos. */
    private static function telefono(mixed $valor): string
    {
        return CountryPhoneHelper::nationalNumber((string) $valor);
    }
}
