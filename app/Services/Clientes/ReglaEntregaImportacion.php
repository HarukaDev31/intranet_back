<?php

namespace App\Services\Clientes;

use Illuminate\Database\Eloquent\Builder;

/**
 * Única definición de "importación entregada" del portal de clientes (listas y seguimiento):
 * constancia de Lima o de provincia, o cargo de entrega firmado, o histórica (carga < 13 cerrada en 2025).
 */
class ReglaEntregaImportacion
{
    const PRIMERA_CARGA_NO_HISTORICA = 13;
    const ANIO_HISTORICO = 2025;

    private const TABLAS_CONSTANCIA = [
        'consolidado_delivery_form_lima_conformidad',
        'consolidado_delivery_form_province_conformidad',
    ];

    /**
     * @param int|string|null $carga
     * @param mixed $fCierre fecha de cierre del contenedor (Carbon o string)
     */
    public static function esHistorica($carga, $fCierre)
    {
        return (int) $carga < self::PRIMERA_CARGA_NO_HISTORICA
            && (int) substr((string) $fCierre, 0, 4) === self::ANIO_HISTORICO;
    }

    /**
     * Deja solo las cotizaciones entregadas.
     */
    public static function soloEntregadas(Builder $query)
    {
        $tabla = $query->getModel()->getTable();

        return $query->where(function (Builder $q) use ($tabla) {
            foreach (self::TABLAS_CONSTANCIA as $constancia) {
                $q->orWhereExists(self::constancia($constancia, $tabla));
            }
            $q->orWhere(function (Builder $firmado) {
                $firmado->whereNotNull('cargo_entrega_pdf_firmado_url')
                    ->where('cargo_entrega_pdf_firmado_url', '!=', '');
            });
            $q->orWhereHas('contenedor', self::contenedorHistorico());
        });
    }

    /**
     * Complemento exacto de soloEntregadas().
     */
    public static function soloNoEntregadas(Builder $query)
    {
        $tabla = $query->getModel()->getTable();

        foreach (self::TABLAS_CONSTANCIA as $constancia) {
            $query->whereNotExists(self::constancia($constancia, $tabla));
        }

        return $query->where(function (Builder $q) {
            $q->whereNull('cargo_entrega_pdf_firmado_url')
                ->orWhere('cargo_entrega_pdf_firmado_url', '');
        })->whereDoesntHave('contenedor', self::contenedorHistorico());
    }

    private static function constancia($constancia, $tablaCotizacion)
    {
        return function ($sub) use ($constancia, $tablaCotizacion) {
            $sub->from($constancia)->whereColumn($constancia . '.id_cotizacion', $tablaCotizacion . '.id');
        };
    }

    private static function contenedorHistorico()
    {
        return function ($query) {
            $query->whereRaw('CAST(carga AS UNSIGNED) < ' . self::PRIMERA_CARGA_NO_HISTORICA)
                ->whereYear('f_cierre', self::ANIO_HISTORICO);
        };
    }
}
