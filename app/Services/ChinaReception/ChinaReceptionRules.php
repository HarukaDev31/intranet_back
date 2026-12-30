<?php

namespace App\Services\ChinaReception;

use App\Exceptions\ChinaBillingException;

/**
 * Reglas de la recepción en China (cajas + pallets), sin base de datos.
 *
 * Recepción: qty_box, box_cbm, box_kg, qty_pallet, pallet_weight_total (null = peso por pallet) y
 * pallets [{length, width, height, weight}] en cm y kg.
 *
 * @phpstan-type Pallet array{length: float, width: float, height: float, weight: float|null}
 * @phpstan-type Reception array{qty_box: float, box_cbm: float, box_kg: float, qty_pallet: int, pallet_weight_total: float|null, pallets: array<int, Pallet>}
 */
final class ChinaReceptionRules
{
    public const MAX_PALLETS = 99;

    /** Una medida menor que 10 se entiende en metros: 1.2 = 120 cm. */
    private const METERS_BELOW = 10;

    /** Diferencia que solo es redondeo de las columnas de totales (2 decimales). */
    private const ROUNDING = 0.011;

    /**
     * Valida lo que llega del panel. No deja guardar pallets sin medidas o que no cuadren con la cantidad.
     *
     * @param  array<string, mixed>  $input
     * @return Reception
     */
    public static function normalize(array $input): array
    {
        $qtyPallet = self::number($input['qty_pallet'] ?? 0, 'La cantidad de pallets');
        if ($qtyPallet > self::MAX_PALLETS || floor($qtyPallet) !== $qtyPallet) {
            throw new ChinaBillingException('La cantidad de pallets debe ser un número entero, máximo '.self::MAX_PALLETS.'.');
        }

        $rows = is_array($input['pallets'] ?? null) ? array_values($input['pallets']) : [];
        if (count($rows) !== (int) $qtyPallet) {
            throw new ChinaBillingException('La cantidad de pallets no coincide con las medidas registradas.');
        }

        $total = $input['pallet_weight_total'] ?? null;
        $onlyTotal = $qtyPallet > 0 && $total !== null && $total !== '';
        $weightTotal = $onlyTotal ? self::number($total, 'El peso total de los pallets') : null;
        if ($onlyTotal && $weightTotal <= 0) {
            throw new ChinaBillingException('Falta el peso total de los pallets.');
        }

        $pallets = [];
        foreach ($rows as $index => $row) {
            $row = is_array($row) ? $row : [];
            $label = 'El pallet '.($index + 1);
            $pallet = [
                'length' => self::centimeters(self::number($row['length'] ?? 0, $label)),
                'width' => self::centimeters(self::number($row['width'] ?? 0, $label)),
                'height' => self::centimeters(self::number($row['height'] ?? 0, $label)),
                'weight' => $onlyTotal ? null : self::number($row['weight'] ?? 0, $label),
            ];
            if (! self::palletComplete($pallet, $onlyTotal)) {
                throw new ChinaBillingException($label.($onlyTotal ? ' no tiene todas sus medidas.' : ' no tiene todas sus medidas y su peso.'));
            }
            $pallets[] = $pallet;
        }

        return [
            'qty_box' => self::number($input['qty_box'] ?? 0, 'La cantidad de cajas'),
            'box_cbm' => round(self::number($input['box_cbm'] ?? 0, 'El CBM de las cajas'), 3),
            'box_kg' => round(self::number($input['box_kg'] ?? 0, 'El peso de las cajas'), 2),
            'qty_pallet' => (int) $qtyPallet,
            'pallet_weight_total' => $weightTotal,
            'pallets' => $pallets,
        ];
    }

    public static function centimeters(float $value): float
    {
        return $value > 0 && $value < self::METERS_BELOW ? round($value * 100, 2) : round($value, 2);
    }

    /**
     * CBM y KG de los pallets.
     *
     * @param  array<int, Pallet>  $pallets
     * @return array{cbm: float, kg: float}
     */
    public static function palletTotals(array $pallets, ?float $weightTotal): array
    {
        $cbm = 0.0;
        $kg = 0.0;
        foreach ($pallets as $pallet) {
            $cbm += $pallet['length'] * $pallet['width'] * $pallet['height'] / 1000000;
            $kg += (float) $pallet['weight'];
        }

        return ['cbm' => round($cbm, 3), 'kg' => $pallets === [] ? 0.0 : round($weightTotal ?? $kg, 2)];
    }

    /**
     * Totales que lee el resto del sistema: cajas + pallets.
     *
     * @param  Reception  $reception
     * @return array{qty_box_china: float, qty_pallet_china: int, cbm_total_china: float, peso_china: float}
     */
    public static function totals(array $reception): array
    {
        $pallets = self::palletTotals($reception['pallets'], $reception['pallet_weight_total']);

        return [
            'qty_box_china' => $reception['qty_box'],
            'qty_pallet_china' => $reception['qty_pallet'],
            'cbm_total_china' => round($reception['box_cbm'] + $pallets['cbm'], 3),
            'peso_china' => round($reception['box_kg'] + $pallets['kg'], 2),
        ];
    }

    /**
     * Arma la recepción desde los totales guardados y su detalle. Manda el total: si se editó desde otra
     * pantalla (o no hay detalle), las cajas son lo que queda al quitar los pallets.
     *
     * @param  array{qty_box: float, qty_pallet: float, cbm: float, kg: float}  $totals
     * @param  array{box_cbm: float, box_kg: float, pallet_weight_total: float|null}|null  $detail
     * @param  array<int, Pallet>  $pallets
     * @return Reception
     */
    public static function resolve(array $totals, ?array $detail, array $pallets): array
    {
        $weightTotal = $detail['pallet_weight_total'] ?? null;
        $sum = self::palletTotals($pallets, $weightTotal);

        return [
            'qty_box' => $totals['qty_box'],
            'box_cbm' => self::boxPart($totals['cbm'], $sum['cbm'], $detail['box_cbm'] ?? null, 3),
            'box_kg' => self::boxPart($totals['kg'], $sum['kg'], $detail['box_kg'] ?? null, 2),
            'qty_pallet' => (int) max(0, floor($totals['qty_pallet'])),
            'pallet_weight_total' => $weightTotal,
            'pallets' => $pallets,
        ];
    }

    /**
     * Qué falta para que el proveedor cuente como completo. Vacío = completo. La fecha de llegada no es obligatoria.
     *
     * @param  Reception  $reception
     * @return array<int, string>  packages, cbm, kg, pallets, documents, photos
     */
    public static function missing(array $reception, int $documents, int $media): array
    {
        $hasBoxes = $reception['qty_box'] > 0;
        $onlyTotal = $reception['pallet_weight_total'] !== null;
        $palletsOk = count($reception['pallets']) === $reception['qty_pallet']
            && (! $onlyTotal || $reception['qty_pallet'] === 0 || $reception['pallet_weight_total'] > 0);
        foreach ($reception['pallets'] as $pallet) {
            $palletsOk = $palletsOk && self::palletComplete($pallet, $onlyTotal);
        }

        return array_keys(array_filter([
            'packages' => ! $hasBoxes && $reception['qty_pallet'] === 0,
            'cbm' => $hasBoxes && $reception['box_cbm'] <= 0,
            'kg' => $hasBoxes && $reception['box_kg'] <= 0,
            'pallets' => ! $palletsOk,
            'documents' => $documents < 1,
            'photos' => $media < 1,
        ]));
    }

    private static function boxPart(float $total, float $pallets, ?float $stored, int $decimals): float
    {
        if ($stored !== null && abs($stored + $pallets - $total) <= self::ROUNDING) {
            return $stored;
        }

        return max(0.0, round($total - $pallets, $decimals));
    }

    /** @param  Pallet  $pallet */
    private static function palletComplete(array $pallet, bool $onlyTotal): bool
    {
        return $pallet['length'] > 0 && $pallet['width'] > 0 && $pallet['height'] > 0 && ($onlyTotal || (float) $pallet['weight'] > 0);
    }

    private static function number(mixed $value, string $label): float
    {
        if ($value === null || $value === '') {
            return 0.0;
        }
        if (is_string($value)) {
            $value = str_replace(',', '.', trim($value));
        }
        if (! is_numeric($value) || (float) $value < 0) {
            throw new ChinaBillingException($label.' tiene un número no válido.');
        }

        return (float) $value;
    }
}
