<?php

namespace App\Http\Resources\PagoProveedor;

use App\Models\PagoProveedor\PagoProveedorSolicitudProveedor;
use App\Services\PagoProveedor\PagoProveedorConfiguracionService;
use App\Services\PagoProveedor\PagoProveedorYuanService;
use App\Traits\FileTrait;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class YuanPagoResource extends JsonResource
{
    use FileTrait;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var PagoProveedorSolicitudProveedor $provider */
        $provider = $this->resource;
        $yuan = app(PagoProveedorYuanService::class);
        $quote = $yuan->quote($provider);
        $execution = $provider->ejecuciones->first(
            fn ($row) => (int) $row->installment === (int) $provider->current_installment
                && (int) $row->supplier_payment === (int) $provider->current_payment
        );
        if (!$execution && (int) $provider->stage >= PagoProveedorSolicitudProveedor::STAGE_CONFIRMATION) {
            $execution = $provider->ejecuciones->sortByDesc('id')->first();
        }
        $status = $yuan->statusOf($provider);
        $manual = $provider->solicitud?->origin === \App\Models\PagoProveedor\PagoProveedorSolicitud::ORIGIN_MANUAL;
        // Pago que se gestiona (30% / 70%), su porcentaje y lo que queda por pagar del proveedor.
        $summary = is_array($provider->summary_json) ? $provider->summary_json : [];
        $payments = is_array($summary['pagos_proveedor'] ?? null) ? array_values($summary['pagos_proveedor']) : [];
        $payment = $payments[max(0, (int) $provider->current_payment - 1)] ?? [];
        $percentage = (float) ($payment['porcentaje'] ?? 100);
        $totalYuan = $yuan->totalYuan($provider);

        return [
            'provider_id' => $provider->id,
            'request_id' => $provider->request_id,
            'order_number' => $provider->solicitud?->order_number,
            'request_code' => $provider->request_code,
            'supplier_code' => $provider->code_supplier,
            'supplier_name' => $provider->supplier_name,
            'client' => $provider->client_name ?: $provider->solicitud?->client_name,
            'cargo_value_changed' => $provider->relationLoaded('cambiosCarga')
                ? $provider->cambiosCarga->isNotEmpty()
                : $provider->cambiosCarga()->exists(),
            'product' => $provider->product,
            'wechat' => $provider->datos?->wechat,
            'seller_name' => $provider->datos?->seller_name,
            'client_name' => $provider->solicitud?->client_name,
            'consolidation' => $provider->solicitud?->consolidation,
            'partner' => \App\Models\PagoProveedor\PagoProveedorSolicitud::partnerLabel($provider->solicitud?->partner),
            'manual' => $manual,
            'payment_mode' => $provider->supplier_payment_mode,
            'payment_percentage' => round($percentage, 2),
            'payment_percentages' => array_map(fn (array $row) => round((float) ($row['porcentaje'] ?? 100), 2), $payments),
            'payment_total_yuan' => $totalYuan,
            'pending_yuan' => $yuan->pendingYuan($provider),
            'usd_amount' => $quote['usd'],
            'quoted_rate' => $quote['quoted_rate'],
            'yuan_amount' => $quote['quoted_yuan'],
            'yuan_obtained' => $execution?->yuan_obtained,
            'yuan_paid' => $execution?->yuan_paid,
            'real_exchange_rate' => $execution?->real_exchange_rate,
            'difference_yuan' => $execution ? round((float) $execution->yuan_obtained - (float) $execution->yuan_paid, 2) : null,
            'difference_usd' => $execution?->exchange_difference_usd,
            'difference_result' => $execution?->exchange_result,
            'difference_label' => $execution?->exchange_result ? $yuan->resultLabel((string) $execution->exchange_result) : null,
            'status' => $status,
            'status_label' => $yuan->statusLabel($status),
            'proforma_name' => $provider->proforma_name,
            'proforma_url' => $provider->proforma_path ? $this->cdnStorageUrl($provider->proforma_path) : null,
            'receipt_url' => $execution?->receipt_path ? $this->cdnStorageUrl($execution->receipt_path) : null,
            'receipt_name' => $execution?->receipt_name,
            'paid_on' => $execution?->executed_on?->toDateString(),
            'current_payment' => (int) $provider->current_payment,
            'supplier_payments' => $payments !== [] ? count($payments) : 1,
            'can_register' => $status === 'pendiente',
            'can_observe' => $status === 'pendiente',
            'can_undo' => $yuan->canUndo($provider),
            'can_lift' => $status === 'observado',
            'needs_notice' => !$manual,
            'needs_receipt' => !$manual,
            'observation_reason' => $provider->china_observation_reason,
            'observation_label' => $provider->china_observation_reason
                ? $yuan->reasonLabel((string) $provider->china_observation_reason)
                : null,
            'observation_detail' => $provider->china_observation_detail,
            'observation_until' => optional($provider->china_observe_until)->toIso8601String(),
            'observation_until_text' => $provider->china_observe_until
                ? ($provider->china_observe_until->isPast()
                    ? 'plazo vencido'
                    : \App\Services\PagoProveedor\PagoProveedorPlazo::remainingText($provider->china_observe_until))
                : null,
            'observation_overdue' => $provider->china_observe_until ? $provider->china_observe_until->isPast() : false,
            'tolerance' => (float) app(PagoProveedorConfiguracionService::class)->value(PagoProveedorSolicitudProveedor::SETTING_TOLERANCE, 1),
        ];
    }
}
