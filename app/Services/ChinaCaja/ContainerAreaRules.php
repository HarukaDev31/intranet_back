<?php

namespace App\Services\ChinaCaja;

use App\Services\CargaConsolidada\ContenedorCubicaje;
use Carbon\CarbonImmutable;

/** CFG-26-0074: reglas de Etapas para Ventas e Importaciones. Sin base de datos. */
final class ContainerAreaRules
{
    public const AREA_SALES = 'ventas';

    public const AREA_IMPORTS = 'importaciones';

    /** Contenedores que puede solicitar Ventas. */
    public const REQUEST_TYPES = ['20 GP', '40 ST', '40 HQ'];

    public const DEFAULT_TYPE = '40 HQ';

    public const BL_PRODUCTS = 5;

    /** El informe de llenado se activa con este % del CBM de China en Loaded. */
    public const REPORT_LOADED_PERCENT = 80.0;

    public const DONE = 'done';

    public const CURRENT = 'current';

    public const PENDING = 'pending';

    /**
     * China confirma la reserva cuando completa sus datos.
     *
     * @param  array<string, mixed>  $data
     */
    public static function reservationConfirmed(array $data): bool
    {
        if (empty($data['own_reservation'])) {
            return false;
        }
        foreach (array_keys(ChinaContainerRules::RESERVATION) as $key) {
            if (trim((string) ($data[$key] ?? '')) === '' || ($key === 'freight_usd' && (float) $data[$key] <= 0)) {
                return false;
            }
        }

        return true;
    }

    /** @return array{type: string, cbm: float, percent: int, remaining: float} */
    public static function capacity(string $type, float $cbm, float $soldCbm): array
    {
        return [
            'type' => $type, 'cbm' => $cbm,
            'percent' => $cbm > 0 ? (int) min(100, round($soldCbm / $cbm * 100)) : 0,
            'remaining' => round($cbm - $soldCbm, 2),
        ];
    }

    /** @return array<int, array{type: string, cbm: float, percent: int, remaining: float}> */
    public static function capacities(float $soldCbm): array
    {
        return array_map(fn (string $type) => self::capacity($type, (float) ContenedorCubicaje::cbmDeTipo($type), $soldCbm), self::REQUEST_TYPES);
    }

    public static function loadedPercent(float $loadedCbm, float $arrivedCbm): float
    {
        return $arrivedCbm > 0 ? round($loadedCbm / $arrivedCbm * 100, 2) : 0.0;
    }

    /** La información del BL se activa 1 día antes del cierre. */
    public static function blActivatesOn(?string $closingOn): ?string
    {
        return $closingOn ? CarbonImmutable::parse($closingOn)->subDay()->toDateString() : null;
    }

    /**
     * Mercadería en el formato de China: un producto por línea, «NOMBRE | HS CODE».
     *
     * @param  array<int, array{name: string, hs_code: string}>  $goods
     */
    public static function goodsText(array $goods): string
    {
        return implode("\n", array_map(
            fn (array $good) => trim((string) preg_replace('/[\s|]+/u', ' ', $good['name'])).' | '.$good['hs_code'],
            $goods
        ));
    }

    /**
     * @param  array{requested: bool, confirmed: bool, bl_registered: bool, bl_active: bool, draft: bool, report: bool, report_active: bool}  $flags
     * @return array{stages: array{reservation: string, bl: string, documents: string}, label: string}
     */
    public static function progress(array $flags): array
    {
        $stages = [
            'reservation' => $flags['confirmed'] ? self::DONE : ($flags['requested'] ? self::CURRENT : self::PENDING),
            'bl' => $flags['bl_registered'] ? self::DONE : ($flags['bl_active'] ? self::CURRENT : self::PENDING),
            'documents' => $flags['draft'] && $flags['report'] ? self::DONE
                : ($flags['draft'] || $flags['report'] || $flags['report_active'] ? self::CURRENT : self::PENDING),
        ];
        $label = match (true) {
            $stages['reservation'] === self::PENDING => 'Pendiente',
            $stages['reservation'] !== self::DONE => 'Reserva',
            $stages['bl'] !== self::DONE => 'BL',
            $stages['documents'] !== self::DONE => 'Docs.',
            default => 'Completado',
        };

        return ['stages' => $stages, 'label' => $label];
    }
}
