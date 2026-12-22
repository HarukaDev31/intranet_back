<?php

namespace App\Services\PagoProveedor;

use App\Exceptions\PagoProveedorException;
use App\Models\PagoProveedor\PagoProveedorAbono;
use App\Models\PagoProveedor\PagoProveedorCotizacionProveedor;
use App\Models\PagoProveedor\PagoProveedorEjecucion;
use App\Models\PagoProveedor\PagoProveedorHistorial;
use App\Models\PagoProveedor\PagoProveedorReembolso;
use App\Models\PagoProveedor\PagoProveedorSolicitud;
use App\Models\PagoProveedor\PagoProveedorSolicitudProveedor;
use App\Traits\UsesObjectStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

class PagoProveedorConfirmacionService
{
    use UsesObjectStorage;

    /** @var array<int, string|null> */
    private array $userNames = [];

    public function __construct(
        private readonly PagoProveedorConfiguracionService $configuration,
        private readonly PagoProveedorHistorialService $history,
    ) {
    }

    public function refresh(PagoProveedorSolicitud $solicitud): void
    {
        $solicitud->loadMissing(['proveedores.ejecuciones', 'proveedores.aplicaciones.abono', 'proveedores.exchangeDeposits', 'proveedores.refunds']);
        foreach ($solicitud->proveedores as $provider) {
            if ((int) $provider->stage !== PagoProveedorSolicitudProveedor::STAGE_CONFIRMATION) {
                continue;
            }
            if ($provider->status === PagoProveedorSolicitudProveedor::STATUS_COMPLETED) {
                continue;
            }
            $this->armDeadline($provider);
            $this->tryComplete($provider);
        }
    }

    public function open(PagoProveedorSolicitudProveedor $provider): void
    {
        $provider->loadMissing(['ejecuciones', 'aplicaciones.abono', 'solicitud', 'exchangeDeposits', 'refunds']);
        $this->armDeadline($provider);
        $this->tryComplete($provider);
    }

    /**
     * @param  array{id: int|null, nombre: string, area: string}  $actor
     */
    public function decideSecondInstallment(int $requestId, int $providerId, string $choice, array $actor): PagoProveedorSolicitud
    {
        return DB::transaction(function () use ($requestId, $providerId, $choice, $actor) {
            $provider = $this->find($requestId, $providerId);
            if (!$this->awaitsInstallmentChoice($provider)) {
                throw new PagoProveedorException('Esta cuota 2 ya no está por decidir.');
            }
            if (!in_array($choice, [PagoProveedorSolicitudProveedor::CHOICE_PROCEED, PagoProveedorSolicitudProveedor::CHOICE_CANCEL], true)) {
                throw new PagoProveedorException('La decisión de la cuota 2 no es válida.');
            }

            $provider->second_installment_choice = $choice;
            $provider->decision_due_at = null;
            if ($choice === PagoProveedorSolicitudProveedor::CHOICE_PROCEED) {
                $provider->current_installment = PagoProveedorSolicitudProveedor::FIRST_INSTALLMENT + 1;
                $provider->stage = PagoProveedorSolicitudProveedor::STAGE_DATA;
                $provider->status = PagoProveedorSolicitudProveedor::STATUS_IN_PROGRESS;
                $provider->approval_status = null;
                $provider->approval_mode = null;
                $provider->approved_at = null;
                $provider->approved_by_user_id = null;
                $provider->exchange_rate_pending = true;
                $provider->save();
                $this->history->registrar(
                    PagoProveedorHistorial::ENTITY_REQUEST,
                    $requestId,
                    'Cuota 2 se realizará',
                    $actor,
                    'Vuelve a etapa 1. Hay que confirmar el tipo de cambio del día.'
                );
            } else {
                $provider->status = PagoProveedorSolicitudProveedor::STATUS_COMPLETED;
                $provider->save();
                $this->history->registrar(
                    PagoProveedorHistorial::ENTITY_REQUEST,
                    $requestId,
                    'Cuota 2 no se realizará',
                    $actor,
                    'Se cierra sin cobrar la comisión ni el segundo abono.'
                );
            }

            return $this->reload($requestId);
        });
    }

    /**
     * @param  array{id: int|null, nombre: string, area: string}  $actor
     */
    public function confirmExchangeRate(int $requestId, float $rate, array $actor): PagoProveedorSolicitud
    {
        return DB::transaction(function () use ($requestId, $rate, $actor) {
            $solicitud = PagoProveedorSolicitud::query()->with('proveedores')->lockForUpdate()->find($requestId);
            if (!$solicitud) {
                throw new PagoProveedorException('La solicitud no existe.', 404);
            }
            if ($rate <= 0) {
                throw new PagoProveedorException('El tipo de cambio debe ser mayor a 0.');
            }
            // El pago 2 con cambio de valor de carga tiene su propio paso de tipo de cambio.
            $waitsForPaymentTwo = fn (PagoProveedorSolicitudProveedor $provider) => !empty($provider->summary_json['pago2_tc_pendiente'] ?? null);
            $pending = $solicitud->proveedores->contains(fn (PagoProveedorSolicitudProveedor $provider) => $provider->exchange_rate_pending && !$waitsForPaymentTwo($provider));
            if (!$pending) {
                throw new PagoProveedorException('No hay una cuota 2 esperando tipo de cambio.');
            }
            $solicitud->exchange_rate = round($rate, 4);
            $solicitud->exchange_rate_confirmed = true;
            $solicitud->save();
            foreach ($solicitud->proveedores as $provider) {
                if (!$provider->exchange_rate_pending || $waitsForPaymentTwo($provider)) {
                    continue;
                }
                $provider->exchange_rate_pending = false;
                $provider->save();
                app(PagoProveedorCambioCargaService::class)->afterInstallmentRate($provider, $rate, $actor);
            }
            $this->history->registrar(
                PagoProveedorHistorial::ENTITY_REQUEST,
                $requestId,
                'Tipo de cambio de la cuota 2',
                $actor,
                (string) $solicitud->exchange_rate
            );

            return $this->reload($requestId);
        });
    }

    /**
     * Ventas corrige el valor de la carga después del pago 1 fraccionado en yuanes.
     * Lo ya pagado no se mueve: pasa a ser otro porcentaje del nuevo total y el resto queda para el pago 2.
     *
     * @param  array{id: int|null, nombre: string, area: string}  $actor
     */
    public function changeCargo(int $requestId, int $providerId, float $newYuan, array $actor): PagoProveedorSolicitud
    {
        return DB::transaction(function () use ($requestId, $providerId, $newYuan, $actor) {
            $provider = $this->find($requestId, $providerId);
            if (!$this->canChangeCargo($provider)) {
                throw new PagoProveedorException('El valor de carga ya no se puede cambiar: el pago 2 ya se registró o este proveedor no está fraccionado en yuanes.');
            }

            $newYuan = round($newYuan, 2);
            $oldYuan = $this->cargoYuan($provider);
            $paidYuan = $this->paidYuan($provider, $oldYuan);
            if ($oldYuan <= 0 || $paidYuan <= 0) {
                throw new PagoProveedorException('No hay un pago 1 en yuanes para recalcular el fraccionamiento.');
            }
            if (abs($newYuan - $oldYuan) < 0.005) {
                throw new PagoProveedorException('El valor de carga no cambió.');
            }
            if ($newYuan <= $paidYuan) {
                throw new PagoProveedorException('El nuevo valor de carga tiene que ser mayor que los ¥'.number_format($paidYuan, 2, '.', ',').' ya pagados.');
            }

            $paidUsd = $this->paidUsd($provider);
            $oldUsd = (float) $provider->cargo_value_usd;
            if ($paidUsd <= 0) {
                $paidUsd = round($oldUsd * ($paidYuan / $oldYuan), 2);
            }
            $newUsd = round($oldUsd * ($newYuan / $oldYuan), 2);
            if ($newUsd <= $paidUsd) {
                throw new PagoProveedorException('El nuevo valor de carga no cubre lo ya pagado al proveedor.');
            }

            $oldPercent = (float) $provider->first_share_percent;
            $percent1 = round($paidYuan / $newYuan * 100, 2);
            $percent2 = round(100 - $percent1, 2);
            $summary = is_array($provider->summary_json) ? $provider->summary_json : [];
            $payments = is_array($summary['pagos_proveedor'] ?? null) ? $summary['pagos_proveedor'] : [];
            $payments[0] = array_merge(is_array($payments[0] ?? null) ? $payments[0] : [], [
                'numero' => 1,
                'porcentaje' => $percent1,
                'carga' => $paidUsd,
                'yuan' => $paidYuan,
            ]);
            $payments[1] = array_merge(is_array($payments[1] ?? null) ? $payments[1] : [], [
                'numero' => 2,
                'porcentaje' => $percent2,
                'carga' => round($newUsd - $paidUsd, 2),
            ]);
            unset($payments[1]['yuan']);
            $summary['pagos_proveedor'] = array_values($payments);
            $summary['rmb'] = $newYuan;
            $summary['valor_carga_usd'] = $newUsd;

            $provider->cargo_value_usd = $newUsd;
            $provider->total_amount = round($newUsd + (float) $provider->bank_fee_amount + (float) $provider->admin_fee_amount, 2);
            $provider->first_share_percent = $percent1;
            $provider->second_share_percent = $percent2;
            $provider->summary_json = $summary;
            $provider->save();

            $this->history->registrar(
                PagoProveedorHistorial::ENTITY_REQUEST,
                $requestId,
                'Valor de carga actualizado',
                $actor,
                $provider->code_supplier
                    .' · ¥'.number_format($oldYuan, 2, '.', ',').' ('.$this->porcentajeTexto($oldPercent).'%)'
                    .' → ¥'.number_format($newYuan, 2, '.', ',')
                    .'. El pago 1 (¥'.number_format($paidYuan, 2, '.', ',').') queda en '.$this->porcentajeTexto($percent1).'%'
                    .'. El pago 2 queda en '.$this->porcentajeTexto($percent2).'% (¥'.number_format($newYuan - $paidYuan, 2, '.', ',').').'
            );

            return $this->reload($requestId);
        });
    }

    public function canChangeCargo(PagoProveedorSolicitudProveedor $provider): bool
    {
        if ($provider->currency !== PagoProveedorCotizacionProveedor::CURRENCY_RMB) {
            return false;
        }
        if ($provider->supplier_payment_mode !== PagoProveedorCotizacionProveedor::MODE_SPLIT) {
            return false;
        }
        if (in_array($provider->status, [PagoProveedorSolicitudProveedor::STATUS_COMPLETED, PagoProveedorSolicitudProveedor::STATUS_CANCELLED], true)) {
            return false;
        }
        if (in_array($provider->second_payment_choice, [PagoProveedorSolicitudProveedor::PAYMENT_CANCEL, PagoProveedorSolicitudProveedor::PAYMENT_REFUND], true)) {
            return false;
        }
        $provider->loadMissing('ejecuciones');
        $first = $provider->ejecuciones->contains(
            fn (PagoProveedorEjecucion $execution) => (int) $execution->supplier_payment === PagoProveedorSolicitudProveedor::FIRST_INSTALLMENT
        );
        $second = $provider->ejecuciones->contains(
            fn (PagoProveedorEjecucion $execution) => (int) $execution->supplier_payment > PagoProveedorSolicitudProveedor::FIRST_INSTALLMENT
        );

        return $first && !$second;
    }

    public function paidCargoYuan(PagoProveedorSolicitudProveedor $provider): float
    {
        $provider->loadMissing('ejecuciones');

        return $this->paidYuan($provider, $this->cargoYuan($provider));
    }

    public function decideSecondPayment(int $requestId, int $providerId, string $choice, ?string $reason, array $actor): PagoProveedorSolicitud
    {
        return DB::transaction(function () use ($requestId, $providerId, $choice, $reason, $actor) {
            $provider = $this->find($requestId, $providerId);
            if (!$this->awaitsPaymentChoice($provider)) {
                throw new PagoProveedorException('Este proveedor no está esperando la decisión del pago 2.');
            }
            if ($choice === PagoProveedorSolicitudProveedor::CHOICE_PROCEED) {
                $provider->second_payment_choice = $choice;
                $provider->decision_due_at = null;
                $provider->current_payment = 2;
                $provider->stage = PagoProveedorSolicitudProveedor::STAGE_EXECUTION;
                $provider->status = PagoProveedorSolicitudProveedor::STATUS_IN_PROGRESS;
                $provider->save();
                $this->history->registrar(
                    PagoProveedorHistorial::ENTITY_REQUEST,
                    $requestId,
                    'Pago 2 se realizará',
                    $actor,
                    'Vuelve a ejecución para que China registre el segundo pago.'
                );

                return $this->reload($requestId);
            }

            $note = trim((string) $reason);
            if ($note === '') {
                throw new PagoProveedorException('Indica el motivo para no realizar el pago 2.');
            }
            $provider->second_payment_choice = $choice;
            $provider->decision_due_at = null;
            $provider->save();
            $this->history->registrar(
                PagoProveedorHistorial::ENTITY_REQUEST,
                $requestId,
                $choice === PagoProveedorSolicitudProveedor::PAYMENT_REFUND ? 'Pago 2 anulado con reembolso' : 'Pago 2 anulado',
                $actor,
                $note
            );
            if ($choice === PagoProveedorSolicitudProveedor::PAYMENT_REFUND) {
                app(PagoProveedorReembolsoService::class)->ensurePaymentTwo($provider, $note, $actor);
            } else {
                $provider->load(['exchangeDeposits', 'refunds']);
                $this->tryComplete($provider);
            }

            return $this->reload($requestId);
        });
    }

    /**
     * @param  array{id: int|null, nombre: string, area: string}  $actor
     * @return array{solicitud: PagoProveedorSolicitud, pdf: array{filename: string, base64: string}}
     */
    public function sendBalance(int $requestId, int $providerId, array $actor): array
    {
        return DB::transaction(function () use ($requestId, $providerId, $actor) {
            $provider = PagoProveedorSolicitudProveedor::query()
                ->with(['solicitud', 'ejecuciones'])
                ->where('request_id', $requestId)
                ->lockForUpdate()
                ->find($providerId);
            if (!$provider) {
                throw new PagoProveedorException('El proveedor no existe.', 404);
            }
            if (!in_array($provider->exchange_result, [PagoProveedorEjecucion::RESULT_COLLECT, PagoProveedorEjecucion::RESULT_REFUND], true)) {
                throw new PagoProveedorException('Sin diferencia de cambio: no se envía balance al cliente.');
            }
            app(PagoProveedorMensajeService::class)->storeBalance($provider, $actor);
            $pdf = app(PagoProveedorPdfService::class)->balance($provider, $actor);

            return [
                'solicitud' => $provider->solicitud,
                'pdf' => $pdf,
            ];
        });
    }

    /**
     * Sales reviews the message before sending it (RN-103).
     *
     * @return array{texto: string, archivo: string}
     */
    public function balancePreview(int $requestId, int $providerId): array
    {
        $provider = $this->find($requestId, $providerId);
        $provider->loadMissing(['solicitud', 'ejecuciones']);
        $text = app(PagoProveedorMensajeService::class)->balanceText($provider);
        if ($text === null) {
            throw new PagoProveedorException('Sin diferencia de cambio: no se envía balance al cliente.');
        }

        return ['texto' => $text, 'archivo' => 'Balance_'.$provider->code_supplier.'.pdf'];
    }

    /**
     * @return array{filename: string, base64: string}
     */
    public function downloadBalance(int $requestId, int $providerId, array $actor): array
    {
        $provider = $this->find($requestId, $providerId);
        $provider->loadMissing('ejecuciones');

        return app(PagoProveedorPdfService::class)->balance($provider, $actor);
    }

    /**
     * @return array{cargo: float, admin: float, total: float, yuan: float|null}
     */
    public function paymentTwoRefund(PagoProveedorSolicitudProveedor $provider): array
    {
        $summary = is_array($provider->summary_json) ? $provider->summary_json : [];
        $payments = is_array($summary['pagos_proveedor'] ?? null) ? $summary['pagos_proveedor'] : [];
        $second = $payments[1] ?? [];
        $cargo = round((float) ($second['carga'] ?? 0), 2);
        // The admin fee is charged once per managed payment, so half of it belongs to payment 2 (RN-34, RN-124).
        $admin = round((float) ($summary['administrativa'] ?? 0) / 2, 2);
        $first = is_array($payments[0] ?? null) ? $payments[0] : [];
        $yuan = null;
        if (isset($summary['rmb'], $first['yuan']) && (float) $first['yuan'] > 0) {
            $yuan = round((float) $summary['rmb'] - (float) $first['yuan'], 2);
        }

        return [
            'cargo' => $cargo,
            'admin' => $admin,
            'total' => round($cargo + $admin, 2),
            'yuan' => $yuan,
        ];
    }

    public function registerExchangeVoucher(
        int $requestId,
        int $providerId,
        float $amount,
        string $paidOn,
        string $bank,
        string $operation,
        UploadedFile $voucher,
        array $actor
    ): PagoProveedorSolicitud {
        return DB::transaction(function () use ($requestId, $providerId, $amount, $paidOn, $bank, $operation, $voucher, $actor) {
            $provider = $this->find($requestId, $providerId);
            if ($provider->exchange_result !== PagoProveedorEjecucion::RESULT_COLLECT) {
                throw new PagoProveedorException('Este proveedor no tiene una diferencia de cambio por cobrar.');
            }
            if ($amount <= 0) {
                throw new PagoProveedorException('El importe de la diferencia tiene que ser mayor que cero.');
            }
            $extension = strtolower($voucher->getClientOriginalExtension() ?: 'pdf');
            $path = $this->storageFinalizeCdnPath($this->storageStoreUpload(
                $voucher,
                'pago-proveedor/vouchers',
                'diferencia-'.$provider->id.'-'.now()->format('YmdHis').'.'.$extension
            ));
            PagoProveedorAbono::query()->create([
                'request_id' => $requestId,
                'purpose' => PagoProveedorAbono::PURPOSE_EXCHANGE,
                'exchange_provider_id' => $provider->id,
                'amount' => round($amount, 2),
                'paid_on' => $paidOn,
                'operation_number' => trim($operation) !== '' ? trim($operation) : 'sin-numero',
                'bank' => $bank,
                'interbank' => false,
                'voucher_path' => $path,
                'voucher_name' => $voucher->getClientOriginalName(),
                'status' => PagoProveedorAbono::STATUS_IN_VALIDATION,
                'surplus' => 0,
                'repeated_operation' => false,
                'user_id' => $actor['id'],
            ]);
            $this->history->registrar(
                PagoProveedorHistorial::ENTITY_REQUEST,
                $requestId,
                'Voucher de diferencia de cambio',
                $actor,
                $provider->code_supplier.' · $'.number_format($amount, 2, '.', '')
            );

            return $this->reload($requestId);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function present(PagoProveedorSolicitudProveedor $provider): array
    {
        $provider->loadMissing(['ejecuciones', 'aplicaciones.abono', 'exchangeDeposits', 'refunds']);
        $items = $this->items($provider);
        $blocking = array_values(array_filter($items, fn (array $item) => $item['blocks'] && !$item['done']));
        $requirements = array_values(array_filter($items, fn (array $item) => $item['blocks']));
        $done = count(array_filter($requirements, fn (array $item) => $item['done']));
        $visible = (int) $provider->stage >= PagoProveedorSolicitudProveedor::STAGE_CONFIRMATION
            || $provider->status === PagoProveedorSolicitudProveedor::STATUS_COMPLETED
            || $provider->second_installment_choice !== null
            || $provider->second_payment_choice !== null;

        return [
            'verification' => $this->verification($provider),
            'executions' => $provider->ejecuciones->map(fn (PagoProveedorEjecucion $execution) => [
                'id' => $execution->id,
                'cargo_amount' => (float) $execution->cargo_amount,
                'executed_on' => optional($execution->executed_on)->toDateString(),
                'registered_at' => optional($execution->created_at)->toIso8601String(),
                'registered_by' => $this->userName($execution->user_id),
                'paid_yuan' => $execution->yuan_paid !== null ? (float) $execution->yuan_paid : null,
                'receipt_name' => $execution->receipt_name,
                'receipt_path' => $execution->receipt_path,
            ])->values()->all(),
            'confirmation' => [
                'visible' => $visible,
                'completed' => $provider->status === PagoProveedorSolicitudProveedor::STATUS_COMPLETED,
                'items' => $items,
                'done_count' => $done,
                'total' => count($requirements),
                'missing' => array_map(fn (array $item) => $item['label'], $blocking),
                'can_decide_installment' => $this->awaitsInstallmentChoice($provider),
                'can_decide_payment' => $this->awaitsPaymentChoice($provider),
                'second_installment_choice' => $provider->second_installment_choice,
                'second_payment_choice' => $provider->second_payment_choice,
                'can_register_exchange' => $provider->exchange_result === PagoProveedorEjecucion::RESULT_COLLECT && !$this->exchangeCovered($provider),
                'can_send_balance' => in_array($provider->exchange_result, [PagoProveedorEjecucion::RESULT_COLLECT, PagoProveedorEjecucion::RESULT_REFUND], true)
                    && !app(PagoProveedorMensajeService::class)->balanceStored($provider),
                'can_download_balance' => $provider->ejecuciones->isNotEmpty(),
                'balance_sent' => app(PagoProveedorMensajeService::class)->balanceStored($provider),
                'exchange_result' => $provider->exchange_result,
                'exchange_amount_usd' => round(abs((float) $provider->ejecuciones->sum('exchange_difference_usd')), 2),
                'exchange_covered' => $provider->exchange_result === PagoProveedorEjecucion::RESULT_COLLECT && $this->exchangeCovered($provider),
                'exchange_validating' => $provider->exchangeDeposits->contains(fn (PagoProveedorAbono $deposit) => $deposit->status === PagoProveedorAbono::STATUS_IN_VALIDATION),
                'can_request_refund' => $provider->refunds->contains(fn (PagoProveedorReembolso $refund) => $refund->status === PagoProveedorReembolso::STATUS_CONSULT),
                'exchange_due_usd' => $this->exchangeDue($provider),
                'payment_two_refund' => $this->awaitsPaymentChoice($provider) ? $this->paymentTwoRefund($provider) : null,
                'decision_due_at' => optional($provider->decision_due_at)->toIso8601String(),
                'decision_overdue' => $provider->decision_due_at ? $provider->decision_due_at->isPast() : false,
                'decision_due_text' => $provider->decision_due_at
                    ? ($provider->decision_due_at->isPast()
                        ? 'El plazo ya venció. Igual puedes elegir.'
                        : PagoProveedorPlazo::remainingText($provider->decision_due_at))
                    : null,
                'pending_refund' => $this->pendingRefundSummary($provider),
                'exchange_rate_pending' => (bool) $provider->exchange_rate_pending,
                'cambio_carga' => app(PagoProveedorCambioCargaService::class)->present($provider),
                'cambio_carga_tc' => app(PagoProveedorCambioCargaService::class)->ratePrefill($provider),
                'puede_cambiar_pago2' => app(PagoProveedorCambioCargaService::class)->canChange($provider, 'pago2'),
                'puede_cambiar_cuota2' => app(PagoProveedorCambioCargaService::class)->canChange($provider, 'cuota2'),
                'can_complete' => $this->canComplete($provider),
                'complete_label' => 'Marcar como Completado',
            ],
        ];
    }

    /**
     * @param  array{id: int|null, nombre: string, area: string}  $actor
     */
    public function complete(int $requestId, int $providerId, array $actor): PagoProveedorSolicitud
    {
        return DB::transaction(function () use ($requestId, $providerId, $actor) {
            $provider = $this->find($requestId, $providerId);
            if (!$this->canComplete($provider)) {
                $blocking = array_filter($this->items($provider), function (array $item) {
                    return $item['blocks'] && !$item['done'];
                });
                $labels = array_map(function (array $item) {
                    return $item['label'];
                }, $blocking);
                throw new PagoProveedorException(
                    $labels === []
                        ? 'Este proveedor ya no se puede marcar como completado.'
                        : 'Falta: '.implode(', ', $labels).'.'
                );
            }
            $provider->status = PagoProveedorSolicitudProveedor::STATUS_COMPLETED;
            $provider->save();
            $this->history->registrar(
                PagoProveedorHistorial::ENTITY_REQUEST,
                $requestId,
                'Completado',
                $actor,
                'Ventas marcó el proveedor como Completado.'
            );

            return $this->reload($requestId);
        });
    }

    private function canComplete(PagoProveedorSolicitudProveedor $provider): bool
    {
        if ($provider->status === PagoProveedorSolicitudProveedor::STATUS_COMPLETED) {
            return false;
        }
        if ((int) $provider->stage !== PagoProveedorSolicitudProveedor::STAGE_CONFIRMATION) {
            return false;
        }
        if ($this->awaitsInstallmentChoice($provider) || $this->awaitsPaymentChoice($provider)) {
            return false;
        }
        if ($this->hasOpenSurplus($provider)) {
            return false;
        }
        $blocking = array_filter($this->items($provider), function (array $item) {
            return $item['blocks'] && !$item['done'];
        });

        return $blocking === [];
    }

    private function tryComplete(PagoProveedorSolicitudProveedor $provider): void
    {
        if ($provider->status === PagoProveedorSolicitudProveedor::STATUS_COMPLETED) {
            return;
        }
        if ((int) $provider->stage !== PagoProveedorSolicitudProveedor::STAGE_CONFIRMATION) {
            return;
        }
        if ($this->hasOpenSurplus($provider)) {
            return;
        }
        $blocking = array_filter($this->items($provider), fn (array $item) => $item['blocks'] && !$item['done']);
        if ($blocking !== []) {
            return;
        }
        $provider->status = PagoProveedorSolicitudProveedor::STATUS_COMPLETED;
        $provider->save();
        $this->history->registrar(
            PagoProveedorHistorial::ENTITY_REQUEST,
            (int) $provider->request_id,
            'Completado',
            $this->systemActor(),
            'Automático: no quedaba nada pendiente.'
        );
    }

    private function armDeadline(PagoProveedorSolicitudProveedor $provider): void
    {
        $awaits = $this->awaitsInstallmentChoice($provider) || $this->awaitsPaymentChoice($provider);
        if (!$awaits || $provider->decision_due_at) {
            return;
        }
        $hours = max(1, (int) $this->configuration->value(PagoProveedorSolicitudProveedor::SETTING_DECISION_HOURS, 72));
        $provider->decision_due_at = now()->addHours($hours);
        $provider->save();
    }

    /**
     * @return array<int, array{key: string, label: string, done: bool, blocks: bool, owner: string}>
     */
    private function items(PagoProveedorSolicitudProveedor $provider): array
    {
        $paid = $provider->ejecuciones->isNotEmpty();
        $items = [[
            'key' => 'payment',
            'label' => 'Pago realizado',
            'done' => $paid,
            'blocks' => true,
            'owner' => PagoProveedorSolicitudProveedor::OWNER_OTHER,
        ]];
        if ($provider->currency === PagoProveedorCotizacionProveedor::CURRENCY_USD) {
            $items[] = [
                'key' => 'receipt',
                'label' => 'Constancia registrada',
                'done' => $paid,
                'blocks' => true,
                'owner' => PagoProveedorSolicitudProveedor::OWNER_OTHER,
            ];
            $items[] = [
                'key' => 'client_notice',
                'label' => 'Aviso al cliente por WhatsApp',
                'done' => app(PagoProveedorMensajeService::class)->noticeStored($provider),
                'blocks' => true,
                'owner' => PagoProveedorSolicitudProveedor::OWNER_OTHER,
            ];
        }
        if ($provider->currency === PagoProveedorCotizacionProveedor::CURRENCY_RMB) {
            $items[] = [
                'key' => 'client_notice',
                'label' => 'Pago informado al cliente',
                'done' => app(PagoProveedorMensajeService::class)->noticeStored($provider),
                'blocks' => false,
                'owner' => PagoProveedorSolicitudProveedor::OWNER_OTHER,
            ];
            $exchange = $this->exchangeItem($provider);
            if ($exchange) {
                $items[] = $exchange;
            }
        }
        if ($this->needsInstallmentChoice($provider) || $provider->second_installment_choice !== null) {
            $items[] = [
                'key' => 'installment',
                'label' => 'Decisión de la cuota 2',
                'done' => $provider->second_installment_choice !== null,
                'blocks' => $provider->second_installment_choice === null,
                'owner' => PagoProveedorSolicitudProveedor::OWNER_SALES,
            ];
        }
        if ($this->needsPaymentChoice($provider) || $provider->second_payment_choice !== null) {
            $items[] = [
                'key' => 'supplier_payment',
                'label' => 'Decisión del pago 2',
                'done' => $provider->second_payment_choice !== null,
                // Sin cuota 2 no hay dinero para el pago 2: al cerrar, ya no queda por decidir.
                'blocks' => $provider->second_payment_choice === null
                    && $provider->status !== PagoProveedorSolicitudProveedor::STATUS_COMPLETED,
                'owner' => PagoProveedorSolicitudProveedor::OWNER_SALES,
            ];
        }
        if ($provider->second_payment_choice === PagoProveedorSolicitudProveedor::PAYMENT_REFUND) {
            $paymentRefund = $provider->refunds->firstWhere('origin', PagoProveedorReembolso::ORIGIN_PAYMENT);
            $items[] = [
                'key' => 'payment_refund',
                'label' => 'Reembolso del pago 2',
                'done' => $paymentRefund && !$this->refundOpen($paymentRefund),
                'blocks' => true,
                'owner' => PagoProveedorSolicitudProveedor::OWNER_OTHER,
            ];
        }
        // Reembolso aproximado sin T.C. real todavía: la etapa no se cierra hasta tener el importe exacto.
        if (app(PagoProveedorCambioCargaService::class)->awaitsExactRefund($provider)) {
            $items[] = [
                'key' => 'cargo_change_refund',
                'label' => 'Devolución exacta por cambio de valor de carga',
                'done' => false,
                'blocks' => true,
                'owner' => PagoProveedorSolicitudProveedor::OWNER_OTHER,
            ];
        }
        $openRefund = $this->openRefund($provider);
        if ($openRefund && $provider->second_payment_choice !== PagoProveedorSolicitudProveedor::PAYMENT_REFUND) {
            $items[] = [
                'key' => 'refund',
                'label' => 'Reembolso pendiente',
                'done' => false,
                'blocks' => true,
                'owner' => PagoProveedorSolicitudProveedor::OWNER_OTHER,
            ];
        } elseif ($this->hasPendingSurplusRefund($provider)) {
            $items[] = [
                'key' => 'refund',
                'label' => 'Reembolso pendiente',
                'done' => false,
                'blocks' => true,
                'owner' => PagoProveedorSolicitudProveedor::OWNER_OTHER,
            ];
        }
        if ($provider->status === PagoProveedorSolicitudProveedor::STATUS_OBSERVED) {
            $items[] = [
                'key' => 'observed',
                'label' => 'Observación abierta',
                'done' => false,
                'blocks' => true,
                'owner' => PagoProveedorSolicitudProveedor::OWNER_SALES,
            ];
        }

        return $items;
    }

    /**
     * @return array<string, mixed>
     */
    private function verification(PagoProveedorSolicitudProveedor $provider): array
    {
        $verifyHours = max(1, (int) $this->configuration->value(PagoProveedorSolicitudProveedor::SETTING_VERIFY_HOURS, 2));
        $deposits = [];
        foreach ($provider->aplicaciones as $application) {
            $deposit = $application->abono;
            if (!$deposit || $deposit->status === PagoProveedorAbono::STATUS_CANCELLED) {
                continue;
            }
            $bank = (float) ($deposit->bank_amount ?? $deposit->amount);
            $recorded = $deposit->recorded_amount !== null && abs((float) $deposit->recorded_amount - $bank) >= PagoProveedorSolicitudProveedor::MONEY_EPSILON
                ? (float) $deposit->recorded_amount
                : null;
            $corrections = is_array($deposit->admin_corrections) ? $deposit->admin_corrections : [];
            $registrationError = $provider->approval_status === PagoProveedorSolicitudProveedor::APPROVAL_REGISTRATION_ERROR;
            $inValidation = $deposit->status === PagoProveedorAbono::STATUS_IN_VALIDATION;
            $deadline = $inValidation && $deposit->created_at ? $deposit->created_at->copy()->addHours($verifyHours) : null;
            $deposits[] = [
                'id' => $deposit->id,
                'number' => $deposit->numero(),
                'applied_amount' => (float) $application->amount,
                'recorded_amount' => $recorded,
                'corrections' => $corrections,
                'modified' => $recorded !== null || $corrections !== [],
                'shared' => $deposit->aplicaciones->count() > 1,
                'bank_label' => $deposit->bank === PagoProveedorAbono::BANK_INTERBANK ? 'Interbank' : 'BCP',
                'voucher_path' => $deposit->voucher_path,
                'can_edit' => $deposit->status === PagoProveedorAbono::STATUS_OBSERVED || $registrationError || $inValidation,
                'verified_at' => optional($deposit->verified_at)->toIso8601String(),
                'verified_by' => $this->userName($deposit->verified_by_user_id),
                'deadline_text' => $deadline ? ($deadline->isPast() ? 'plazo vencido' : PagoProveedorPlazo::remainingText($deadline)) : null,
                'deadline_overdue' => $deadline ? $deadline->isPast() : false,
                'observation' => $deposit->status === PagoProveedorAbono::STATUS_OBSERVED ? [
                    'reason' => app(PagoProveedorVerificacionService::class)->reasonLabel((string) $deposit->observation_reason),
                    'detail' => $deposit->observation_detail,
                    'deadline_text' => $deposit->observe_until ? PagoProveedorPlazo::remainingText($deposit->observe_until) : null,
                ] : null,
                'amount' => $bank,
                'status' => $deposit->status,
                'status_label' => match ($deposit->status) {
                    PagoProveedorAbono::STATUS_VALIDATED => 'Validado',
                    PagoProveedorAbono::STATUS_OBSERVED => 'Observado',
                    default => 'Por validar',
                },
                'paid_on' => optional($deposit->paid_on)->toDateString(),
                'operation_number' => $deposit->operation_number,
            ];
        }

        return [
            'deposits' => $deposits,
            'approval' => $this->approvalSummary($provider),
            'surpluses' => $this->surplusSummary($provider),
            'approval_status' => $provider->approval_status,
            'approval_label' => match ($provider->approval_status) {
                PagoProveedorSolicitudProveedor::APPROVAL_APPROVED => $provider->approval_mode === PagoProveedorSolicitudProveedor::APPROVAL_AUTOMATIC
                    ? 'Aprobación automática'
                    : 'Aprobado por Administración',
                PagoProveedorSolicitudProveedor::APPROVAL_TO_COLLECT => 'Por cobrar',
                PagoProveedorSolicitudProveedor::APPROVAL_PENDING => 'Pendiente de aprobación',
                default => (int) $provider->stage < PagoProveedorSolicitudProveedor::STAGE_VALIDATION ? 'Aún no llega' : 'En validación',
            },
        ];
    }

    /**
     * Lo que ve Ventas en la tarjeta «Aprobación de pago» (VW-12).
     *
     * @return array<string, mixed>
     */
    private function approvalSummary(PagoProveedorSolicitudProveedor $provider): array
    {
        $summary = [
            'automatic' => $provider->approval_mode === PagoProveedorSolicitudProveedor::APPROVAL_AUTOMATIC,
            'decided_at' => optional($provider->approved_at)->toIso8601String(),
            'decided_by' => $this->userName($provider->approved_by_user_id),
            'assumed_amount' => $provider->assumed_amount !== null ? (float) $provider->assumed_amount : null,
            'assumed_reason' => $provider->assumed_reason,
            'collect_amount' => $provider->collect_amount !== null ? (float) $provider->collect_amount : null,
            'deadline_text' => $provider->collect_until ? PagoProveedorPlazo::remainingText($provider->collect_until) : null,
            'note' => $provider->registration_error_note,
            'surplus' => round((float) $provider->aplicaciones->sum(fn ($application) => $application->abono && $application->abono->status !== PagoProveedorAbono::STATUS_CANCELLED && $this->carriesSurplus($provider, $application->abono) ? (float) $application->abono->surplus : 0.0), 2),
            'surplus_applied' => $provider->aplicaciones->contains(fn ($application) => $application->abono && $application->abono->surplus_decision === PagoProveedorAbono::EXCESS_APPLIED),
            'difference' => 0.0,
            'tolerance' => (float) $this->configuration->value(PagoProveedorSolicitudProveedor::SETTING_TOLERANCE, 1),
        ];
        if ($provider->approval_status === PagoProveedorSolicitudProveedor::APPROVAL_APPROVED
            || (int) $provider->stage > PagoProveedorSolicitudProveedor::STAGE_VALIDATION) {
            return ['state' => 'approved'] + $summary;
        }
        if ($provider->approval_status === PagoProveedorSolicitudProveedor::APPROVAL_TO_COLLECT) {
            // Ventas ya registró el voucher de la diferencia: se evalúa cuando Administración lo valide.
            $aprobacion = app(PagoProveedorAprobacionService::class);
            if ($aprobacion->compare($provider)['unverified'] > 0
                && $aprobacion->outstanding($provider) <= PagoProveedorSolicitudProveedor::MONEY_EPSILON) {
                return ['state' => 'waiting_verification'] + $summary;
            }

            return ['state' => 'to_collect'] + $summary;
        }
        if ($provider->approval_status === PagoProveedorSolicitudProveedor::APPROVAL_REGISTRATION_ERROR) {
            return ['state' => 'registration_error'] + $summary;
        }
        $comparison = app(PagoProveedorAprobacionService::class)->compare($provider);
        $summary['difference'] = (float) $comparison['difference'];
        $allValidated = $comparison['unverified'] === 0 && $comparison['observed'] === 0 && $comparison['has_validated'];
        $withinTolerance = abs($comparison['difference']) <= $comparison['tolerance'] + 0.001;
        $state = match (true) {
            $comparison['observed'] > 0 => 'waiting_money',
            $comparison['shared_pending'] => 'waiting_shared',
            $allValidated && !$comparison['data_ready'] => 'missing_data',
            $allValidated && !$withinTolerance => 'difference',
            $comparison['unverified'] > 0 => 'waiting_verification',
            default => 'evaluating',
        };

        return ['state' => $state] + $summary;
    }

    /**
     * Excedentes de los abonos de este proveedor y su reembolso (ES-60).
     *
     * @return array<int, array<string, mixed>>
     */
    private function surplusSummary(PagoProveedorSolicitudProveedor $provider): array
    {
        $provider->loadMissing('refunds');
        $hasInstallments = (int) $provider->current_installment < 2
            && $provider->client_payment_mode === PagoProveedorCotizacionProveedor::MODE_SPLIT;
        $rows = [];
        foreach ($provider->aplicaciones as $application) {
            $deposit = $application->abono;
            if (!$deposit || $deposit->status === PagoProveedorAbono::STATUS_CANCELLED || (float) $deposit->surplus <= 0 || !$deposit->surplus_decision) {
                continue;
            }
            if (!$this->carriesSurplus($provider, $deposit)) {
                continue;
            }
            $refund = $provider->refunds->first(fn (PagoProveedorReembolso $row) => (int) $row->deposit_id === (int) $deposit->id
                && $row->origin === PagoProveedorReembolso::ORIGIN_SURPLUS);
            $rows[] = [
                'deposit_id' => $deposit->id,
                'amount' => (float) ($refund->amount ?? $deposit->surplus),
                'decision' => $deposit->surplus_decision,
                'refund_status' => $refund?->status,
                'rejection' => $refund && $refund->status === PagoProveedorReembolso::STATUS_CONSULT ? $refund->reason : null,
                'voucher_path' => $refund?->voucher_path,
                'can_apply_installment' => $hasInstallments,
            ];
        }

        return $rows;
    }

    private function userName(?int $id): ?string
    {
        if (!$id) {
            return null;
        }
        if (!array_key_exists($id, $this->userNames)) {
            $user = \App\Models\Usuario::query()->find($id);
            $this->userNames[$id] = $user ? (string) ($user->getAttribute('No_Nombres_Apellidos') ?: $user->getAttribute('No_Usuario')) : null;
        }

        return $this->userNames[$id];
    }

    private function openRefund(PagoProveedorSolicitudProveedor $provider): ?PagoProveedorReembolso
    {
        $provider->loadMissing('refunds');

        return $provider->refunds->first(fn (PagoProveedorReembolso $refund) => $this->refundOpen($refund));
    }

    /**
     * Hay dinero de más de la cotización todavía sin resolver. La diferencia de cambio no cuenta.
     */
    private function hasOpenSurplus(PagoProveedorSolicitudProveedor $provider): bool
    {
        $provider->loadMissing('aplicaciones.abono');
        foreach ($provider->aplicaciones as $application) {
            $deposit = $application->abono;
            if (!$deposit || $deposit->status === PagoProveedorAbono::STATUS_CANCELLED) {
                continue;
            }
            if ($deposit->purpose === PagoProveedorAbono::PURPOSE_EXCHANGE) {
                continue;
            }
            if ((float) $deposit->surplus > 0.009 && $this->carriesSurplus($provider, $deposit)) {
                return true;
            }
        }

        return false;
    }

    /**
     * En un voucher compartido el excedente (y su reembolso) lo lleva un solo proveedor.
     */
    private function carriesSurplus(PagoProveedorSolicitudProveedor $provider, PagoProveedorAbono $deposit): bool
    {
        $deposit->loadMissing('aplicaciones');
        if ($deposit->aplicaciones->count() < 2) {
            return true;
        }

        return app(PagoProveedorReembolsoService::class)->surplusOwnerId($deposit) === (int) $provider->id;
    }

    private function hasPendingSurplusRefund(PagoProveedorSolicitudProveedor $provider): bool
    {
        $provider->loadMissing('refunds');

        return $provider->aplicaciones->contains(function ($application) use ($provider) {
            $deposit = $application->abono;
            if (!$deposit || $deposit->status === PagoProveedorAbono::STATUS_CANCELLED || $deposit->surplus_decision !== PagoProveedorAbono::EXCESS_REFUND) {
                return false;
            }
            if (!$this->carriesSurplus($provider, $deposit)) {
                return false;
            }

            return !$provider->refunds->contains(fn (PagoProveedorReembolso $refund) => (int) $refund->deposit_id === (int) $deposit->id && !$this->refundOpen($refund));
        });
    }

    /**
     * @return array{amount: float, status: string, status_label: string, origin_label: string, blocks_close: bool}|null
     */
    private function pendingRefundSummary(PagoProveedorSolicitudProveedor $provider): ?array
    {
        $refund = $this->openRefund($provider);
        if (!$refund) {
            if (!$this->hasPendingSurplusRefund($provider)) {
                return null;
            }
            $amount = 0.0;
            foreach ($provider->aplicaciones as $application) {
                $deposit = $application->abono;
                if ($deposit && $deposit->surplus_decision === PagoProveedorAbono::EXCESS_REFUND && $this->carriesSurplus($provider, $deposit)) {
                    $amount += (float) $deposit->surplus;
                }
            }

            return [
                'amount' => round($amount, 2),
                'status' => PagoProveedorReembolso::STATUS_REQUESTED,
                'status_label' => 'Solicitado',
                'origin_label' => 'Excedente del cliente',
                'blocks_close' => true,
            ];
        }

        $originLabel = match ($refund->origin) {
            PagoProveedorReembolso::ORIGIN_PAYMENT => 'Anulación del pago 2',
            PagoProveedorReembolso::ORIGIN_EXCHANGE => 'Diferencia de cambio',
            default => 'Excedente del cliente',
        };
        $statusLabel = match ($refund->status) {
            PagoProveedorReembolso::STATUS_CONSULT => 'Por consultar',
            PagoProveedorReembolso::STATUS_REQUESTED => 'Solicitado',
            default => $refund->status,
        };

        return [
            'amount' => round((float) $refund->amount, 2),
            'status' => $refund->status,
            'rejection' => $refund->status === PagoProveedorReembolso::STATUS_CONSULT ? $refund->reason : null,
            'status_label' => $statusLabel,
            'origin_label' => $originLabel,
            'blocks_close' => true,
        ];
    }

    private function refundOpen(PagoProveedorReembolso $refund): bool
    {
        return in_array($refund->status, PagoProveedorReembolso::OPEN_STATUSES, true);
    }

    /**
     * @return array{key: string, label: string, done: bool, blocks: bool, owner: string}|null
     */
    private function exchangeItem(PagoProveedorSolicitudProveedor $provider): ?array
    {
        $result = $provider->exchange_result;
        if (!in_array($result, [PagoProveedorEjecucion::RESULT_WITHIN, PagoProveedorEjecucion::RESULT_COLLECT, PagoProveedorEjecucion::RESULT_REFUND], true)) {
            return null;
        }
        $covered = $result === PagoProveedorEjecucion::RESULT_COLLECT && $this->exchangeCovered($provider);
        $exchangeRefund = $provider->refunds->firstWhere('origin', PagoProveedorReembolso::ORIGIN_EXCHANGE);
        $refundSettled = $exchangeRefund && !$this->refundOpen($exchangeRefund);
        $summary = is_array($provider->summary_json) ? $provider->summary_json : [];
        $incluida = !empty($summary['reembolso_cambio_pendiente']) || $provider->refunds->contains(function ($refund) {
            return is_array($refund->breakdown) && isset($refund->breakdown['cambio_carga']);
        });
        $label = match ($result) {
            PagoProveedorEjecucion::RESULT_COLLECT => $covered ? 'Diferencia de cambio cobrada' : 'Diferencia de cambio por cobrar',
            PagoProveedorEjecucion::RESULT_REFUND => 'Diferencia de cambio a favor del cliente',
            default => $incluida ? 'Incluida en el reembolso exacto del cambio de valor de carga' : 'Diferencia de cambio en tolerancia',
        };

        return [
            'key' => 'exchange',
            'label' => $label,
            'done' => $result === PagoProveedorEjecucion::RESULT_WITHIN || $covered || $refundSettled,
            'blocks' => $result !== PagoProveedorEjecucion::RESULT_WITHIN,
            'owner' => $result === PagoProveedorEjecucion::RESULT_COLLECT
                ? PagoProveedorSolicitudProveedor::OWNER_SALES
                : PagoProveedorSolicitudProveedor::OWNER_OTHER,
        ];
    }

    /**
     * #2271: diferencia de cambio que el cliente todavía debe (lo que falta cobrar), para el «Saldo pendiente» de la solicitud.
     */
    public function exchangeOutstanding(PagoProveedorSolicitudProveedor $provider): float
    {
        $due = $this->exchangeDue($provider);
        if ($due <= PagoProveedorSolicitudProveedor::MONEY_EPSILON || $this->exchangeCovered($provider)) {
            return 0.0;
        }
        $covered = 0.0;
        foreach ($provider->exchangeDeposits as $deposit) {
            if ($deposit->purpose === PagoProveedorAbono::PURPOSE_EXCHANGE && $deposit->status === PagoProveedorAbono::STATUS_VALIDATED) {
                $covered += (float) ($deposit->bank_amount ?? $deposit->amount);
            }
        }

        return round(max(0, $due - $covered), 2);
    }

    private function exchangeDue(PagoProveedorSolicitudProveedor $provider): float
    {
        $net = app(PagoProveedorCambioCargaService::class)->netToCollect($provider);
        if ($net !== null) {
            return $net;
        }
        $due = 0.0;
        foreach ($provider->ejecuciones as $execution) {
            if ($execution->exchange_result === PagoProveedorEjecucion::RESULT_COLLECT) {
                $due += abs((float) $execution->exchange_difference_usd);
            }
        }

        return round($due, 2);
    }

    private function exchangeCovered(PagoProveedorSolicitudProveedor $provider): bool
    {
        $due = $this->exchangeDue($provider);
        if ($due <= PagoProveedorSolicitudProveedor::MONEY_EPSILON) {
            return false;
        }
        $covered = 0.0;
        foreach ($provider->exchangeDeposits as $deposit) {
            if ($deposit->purpose !== PagoProveedorAbono::PURPOSE_EXCHANGE || $deposit->status !== PagoProveedorAbono::STATUS_VALIDATED) {
                continue;
            }
            $covered += (float) ($deposit->bank_amount ?? $deposit->amount);
        }
        $tolerance = (float) $this->configuration->value(PagoProveedorSolicitudProveedor::SETTING_TOLERANCE, 1);

        return $covered + $tolerance + PagoProveedorSolicitudProveedor::MONEY_EPSILON >= $due;
    }

    private function awaitsPaymentChoice(PagoProveedorSolicitudProveedor $provider): bool
    {
        return $this->needsPaymentChoice($provider)
            && (int) $provider->stage === PagoProveedorSolicitudProveedor::STAGE_CONFIRMATION
            && $provider->status !== PagoProveedorSolicitudProveedor::STATUS_COMPLETED
            && $provider->second_payment_choice === null;
    }

    private function needsPaymentChoice(PagoProveedorSolicitudProveedor $provider): bool
    {
        return $provider->currency === PagoProveedorCotizacionProveedor::CURRENCY_RMB
            && $provider->supplier_payment_mode === PagoProveedorCotizacionProveedor::MODE_SPLIT
            && (int) $provider->current_payment === PagoProveedorSolicitudProveedor::FIRST_INSTALLMENT;
    }

    private function awaitsInstallmentChoice(PagoProveedorSolicitudProveedor $provider): bool
    {
        return $this->needsInstallmentChoice($provider)
            && (int) $provider->stage === PagoProveedorSolicitudProveedor::STAGE_CONFIRMATION
            && $provider->status !== PagoProveedorSolicitudProveedor::STATUS_COMPLETED
            && $provider->second_installment_choice === null;
    }

    private function needsInstallmentChoice(PagoProveedorSolicitudProveedor $provider): bool
    {
        return $provider->client_payment_mode === PagoProveedorCotizacionProveedor::MODE_SPLIT
            && (int) $provider->current_installment === PagoProveedorSolicitudProveedor::FIRST_INSTALLMENT;
    }

    private function cargoYuan(PagoProveedorSolicitudProveedor $provider): float
    {
        $summary = is_array($provider->summary_json) ? $provider->summary_json : [];
        if (isset($summary['rmb']) && (float) $summary['rmb'] > 0) {
            return round((float) $summary['rmb'], 2);
        }
        $provider->loadMissing('solicitud');
        $rate = (float) ($provider->solicitud->exchange_rate ?? 0);

        return $rate > 0 ? round((float) $provider->cargo_value_usd * $rate, 2) : 0.0;
    }

    private function paidYuan(PagoProveedorSolicitudProveedor $provider, float $oldYuan): float
    {
        $paid = 0.0;
        foreach ($provider->ejecuciones as $execution) {
            if ((int) $execution->supplier_payment !== PagoProveedorSolicitudProveedor::FIRST_INSTALLMENT) {
                continue;
            }
            if ($execution->yuan_paid !== null && (float) $execution->yuan_paid > 0) {
                $paid += (float) $execution->yuan_paid;
            }
        }
        if ($paid > 0) {
            return round($paid, 2);
        }

        return round($oldYuan * (float) $provider->first_share_percent / 100, 2);
    }

    private function paidUsd(PagoProveedorSolicitudProveedor $provider): float
    {
        $paid = 0.0;
        foreach ($provider->ejecuciones as $execution) {
            if ((int) $execution->supplier_payment === PagoProveedorSolicitudProveedor::FIRST_INSTALLMENT) {
                $paid += (float) $execution->cargo_amount;
            }
        }

        return round($paid, 2);
    }

    private function porcentajeTexto(float $valor): string
    {
        $texto = rtrim(rtrim(number_format($valor, 2, '.', ''), '0'), '.');

        return $texto === '' ? '0' : $texto;
    }

    private function find(int $requestId, int $providerId): PagoProveedorSolicitudProveedor
    {
        $provider = PagoProveedorSolicitudProveedor::query()
            ->with(['ejecuciones', 'aplicaciones.abono'])
            ->where('request_id', $requestId)
            ->lockForUpdate()
            ->find($providerId);
        if (!$provider) {
            throw new PagoProveedorException('El proveedor no pertenece a esta solicitud.', 404);
        }

        return $provider;
    }

    private function reload(int $requestId): PagoProveedorSolicitud
    {
        $solicitud = PagoProveedorSolicitud::query()
            ->with(['proveedores.datos', 'proveedores.consolidatedProvider', 'proveedores.aplicaciones.abono', 'proveedores.ejecuciones', 'proveedores.exchangeDeposits', 'proveedores.refunds', 'abonos.aplicaciones', 'cotizacion'])
            ->find($requestId);
        if (!$solicitud) {
            throw new PagoProveedorException('La solicitud no existe.', 404);
        }

        return $solicitud;
    }

    /**
     * @return array{id: null, nombre: string, area: string}
     */
    private function systemActor(): array
    {
        return [
            'id' => null,
            'nombre' => 'Sistema',
            'area' => PagoProveedorHistorial::AREA_SYSTEM,
        ];
    }
}
