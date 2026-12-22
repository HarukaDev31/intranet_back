<?php

namespace App\Services\PagoProveedor;

/**
 * Cuentas del cambio de valor de carga (Adenda N.° 2, CV-01 y CV-02).
 * El pago 1 / la cuota 1 no cambian. La diferencia va al segundo tramo.
 */
class PagoProveedorCambioCargaCalculo
{
    public const RESULT_COLLECT = 'cobrar';
    public const RESULT_REFUND = 'reembolso';
    public const RESULT_CANCEL = 'no_se_realizara';
    public const RESULT_CUOTA = 'cuota2';

    public function __construct(private readonly TarifaPagoProveedor $tarifa = new TarifaPagoProveedor())
    {
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function pago2(array $in): array
    {
        $rmb = strtoupper((string) ($in['moneda'] ?? 'RMB')) === 'RMB';
        $antes = $this->money($in['valor_antes'] ?? 0);
        $nuevo = $this->money($in['valor_nuevo'] ?? 0);
        $pago1 = $this->money($in['pago1'] ?? 0);
        $pago1Usd = $this->money($in['pago1_usd'] ?? 0);
        $pago2UsdAntes = $this->money($in['pago2_usd_antes'] ?? 0);
        $tcHoy = (float) ($in['tc_hoy'] ?? 0);
        $bancariaAntes = $this->money($in['bancaria_antes'] ?? 0);
        $adminAntes = $this->money($in['admin_antes'] ?? 0);
        $cobraBancaria = (bool) ($in['cobra_bancaria'] ?? true);
        $cobraAdmin = (bool) ($in['cobra_admin'] ?? false);
        $envioUsd = isset($in['envio_usd']) ? $this->money($in['envio_usd']) : null;
        $envioUsdAntes = isset($in['envio_usd_antes']) ? $this->money($in['envio_usd_antes']) : null;
        $bancariaIncluida = (bool) ($in['bancaria_incluida'] ?? false);

        if ($nuevo <= 0) {
            return $this->error('El valor de carga tiene que ser mayor a 0.');
        }
        if ($nuevo + 0.001 < $pago1) {
            return $this->error('Debe ser mayor o igual a '.$this->fmt($pago1, $rmb).' (pago 1 ya realizado).', true);
        }
        if (empty($in['recalculo']) && abs($nuevo - $antes) < 0.001) {
            return $this->error('El valor actualizado tiene que ser distinto del actual.');
        }

        $igual = abs($nuevo - $pago1) < 0.001;
        if ($rmb && !$igual && $tcHoy <= 0) {
            return ['ok' => false, 'needs_rate' => true, 'message' => 'Ingresa el tipo de cambio de hoy para calcular el pago 2.'];
        }

        $pago2 = $this->money($nuevo - $pago1);
        $pago2Usd = $igual ? 0.0 : ($rmb ? $this->money($pago2 / $tcHoy) : $pago2);
        $valorUsd = $this->money($pago1Usd + $pago2Usd);
        $baseBancaria = $envioUsd !== null ? $this->money($envioUsd - ($in['valor_usd_antes'] ?? 0) + $valorUsd) : $valorUsd;
        $bancariaNueva = 0.0;
        if ($cobraBancaria) {
            if ($bancariaIncluida && $envioUsdAntes !== null) {
                $bancariaNueva = $this->money($this->tarifa->bancaria($rmb ? 'RMB' : 'USD', $baseBancaria) - $this->tarifa->bancaria($rmb ? 'RMB' : 'USD', $envioUsdAntes));
            } else {
                $bancariaNueva = $this->tarifa->bancaria($rmb ? 'RMB' : 'USD', $baseBancaria);
            }
        }
        $adminNueva = $cobraAdmin ? $this->money(($igual ? 1 : 2) * $this->tarifa->administrativaPara($rmb ? 'RMB' : 'USD')) : 0.0;
        $diffCarga = $this->money($pago2Usd - $pago2UsdAntes);
        $diffBancaria = $this->money($bancariaNueva - $bancariaAntes);
        $diffAdmin = $this->money($adminNueva - $adminAntes);
        $resultado = $this->money($diffCarga + $diffBancaria + $diffAdmin);

        $tipo = $igual ? self::RESULT_CANCEL : ($resultado > 0.005 ? self::RESULT_COLLECT : self::RESULT_REFUND);
        $monto = $igual || $resultado <= 0.005 ? abs($resultado) : $resultado;
        if ($igual) {
            $monto = $this->money($pago2UsdAntes + max(0, $bancariaAntes - $bancariaNueva) + max(0, $adminAntes - $adminNueva));
            // Caso 3 de la adenda: se devuelve la carga del pago 2 y la segunda administrativa. La bancaria no se devuelve si el envío ya se hizo, salvo que el tramo baje.
            $monto = $this->money($pago2UsdAntes + ($adminAntes - $adminNueva) + ($bancariaAntes - $bancariaNueva));
        }

        return [
            'ok' => true,
            'kind' => 'pago2',
            'moneda' => $rmb ? 'RMB' : 'USD',
            'valor_antes' => $antes,
            'valor_nuevo' => $nuevo,
            'valor_usd' => $valorUsd,
            'pago1' => $pago1,
            'pago1_usd' => $pago1Usd,
            'pago2' => $pago2,
            'pago2_usd' => $pago2Usd,
            'pago2_usd_antes' => $pago2UsdAntes,
            'pct1' => $nuevo > 0 ? round($pago1 * 100 / $nuevo, 1) : 0,
            'pct2' => $nuevo > 0 ? round($pago2 * 100 / $nuevo, 1) : 0,
            'tc_hoy' => $rmb && !$igual ? round($tcHoy, 4) : null,
            'bancaria_antes' => $bancariaAntes,
            'bancaria_nueva' => $bancariaNueva,
            'admin_antes' => $adminAntes,
            'admin_nueva' => $adminNueva,
            'diff_carga' => $diffCarga,
            'diff_bancaria' => $diffBancaria,
            'diff_admin' => $diffAdmin,
            'resultado' => $resultado,
            'tipo' => $tipo,
            'monto' => $this->money($monto),
            'envio_usd' => $baseBancaria,
        ];
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public function cuota2(array $in): array
    {
        $rmb = strtoupper((string) ($in['moneda'] ?? 'USD')) === 'RMB';
        $antes = $this->money($in['valor_antes'] ?? 0);
        $nuevo = $this->money($in['valor_nuevo'] ?? 0);
        $cuota1 = $this->money($in['cuota1'] ?? 0);
        $cuota1Usd = $this->money($in['cuota1_usd'] ?? $cuota1);
        $cuota2UsdAntes = $this->money($in['cuota2_usd_antes'] ?? 0);
        $tcHoy = (float) ($in['tc_hoy'] ?? 0);
        $bancariaAntes = $this->money($in['bancaria_cuota2_antes'] ?? 0);
        $admin = $this->money($in['admin_cuota2'] ?? 0);
        $cobraBancaria = (bool) ($in['cobra_bancaria'] ?? true);
        $totalAntes = $this->money($in['total_cuota2_antes'] ?? ($cuota2UsdAntes + $bancariaAntes + $admin));

        if ($nuevo <= 0) {
            return $this->error('El valor de carga tiene que ser mayor a 0.');
        }
        if ($nuevo + 0.001 < $cuota1) {
            return $this->error('Debe ser mayor o igual a '.$this->fmt($cuota1, $rmb).' (cuota 1 ya pagada).', true);
        }
        if (empty($in['recalculo']) && abs($nuevo - $antes) < 0.001) {
            return $this->error('El valor actualizado tiene que ser distinto del actual.');
        }

        $igual = abs($nuevo - $cuota1) < 0.001;
        if ($rmb && !$igual && $tcHoy <= 0) {
            return ['ok' => false, 'needs_rate' => true, 'message' => 'Ingresa el tipo de cambio de hoy para estimar la cuota 2.'];
        }

        $cuota2 = $this->money($nuevo - $cuota1);
        $cuota2Usd = $igual ? 0.0 : ($rmb ? $this->money($cuota2 / $tcHoy) : $cuota2);
        $bancariaNueva = (!$igual && $cobraBancaria) ? $this->tarifa->bancaria($rmb ? 'RMB' : 'USD', $cuota2Usd) : 0.0;
        $adminNueva = $igual ? 0.0 : $admin;
        $totalNuevo = $this->money($cuota2Usd + $bancariaNueva + $adminNueva);

        return [
            'ok' => true,
            'kind' => 'cuota2',
            'moneda' => $rmb ? 'RMB' : 'USD',
            'valor_antes' => $antes,
            'valor_nuevo' => $nuevo,
            'cuota1' => $cuota1,
            'cuota1_usd' => $cuota1Usd,
            'cuota2' => $cuota2,
            'cuota2_usd' => $cuota2Usd,
            'cuota2_usd_antes' => $cuota2UsdAntes,
            'pct1' => $nuevo > 0 ? round($cuota1 * 100 / $nuevo, 1) : 0,
            'pct2' => $nuevo > 0 ? round($cuota2 * 100 / $nuevo, 1) : 0,
            'tc_hoy' => $rmb && !$igual ? round($tcHoy, 4) : null,
            'bancaria_antes' => $bancariaAntes,
            'bancaria_nueva' => $bancariaNueva,
            'admin_antes' => $admin,
            'admin_nueva' => $adminNueva,
            'total_antes' => $totalAntes,
            'total_nuevo' => $totalNuevo,
            'diff_carga' => $this->money($cuota2Usd - $cuota2UsdAntes),
            'diff_bancaria' => $this->money($bancariaNueva - $bancariaAntes),
            'tipo' => $igual ? self::RESULT_CANCEL : self::RESULT_CUOTA,
            'monto' => $totalNuevo,
            'valor_usd' => $this->money($cuota1Usd + $cuota2Usd),
        ];
    }

    public function reembolsoExacto(float $aproximado, float $diferenciaUsd, float $tolerancia): array
    {
        $exacto = abs($diferenciaUsd) <= $tolerancia + 0.001
            ? $this->money($aproximado)
            : $this->money($aproximado + $diferenciaUsd);

        return [
            'exacto' => abs($exacto),
            'a_cobrar' => $exacto < -0.005,
            'firmado' => $exacto,
        ];
    }

    private function money(mixed $value): float
    {
        return round((float) $value, 2);
    }

    private function fmt(float $value, bool $rmb): string
    {
        return ($rmb ? '¥' : '$').number_format($value, 2, '.', ',');
    }

    /**
     * @return array{ok: false, message: string, below_paid?: bool}
     */
    private function error(string $message, bool $below = false): array
    {
        $out = ['ok' => false, 'message' => $message];
        if ($below) {
            $out['below_paid'] = true;
        }

        return $out;
    }
}
