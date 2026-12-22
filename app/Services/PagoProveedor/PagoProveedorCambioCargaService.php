<?php

namespace App\Services\PagoProveedor;

use App\Exceptions\PagoProveedorException;
use App\Models\PagoProveedor\PagoProveedorCambioCarga;
use App\Models\PagoProveedor\PagoProveedorCotizacionProveedor;
use App\Models\PagoProveedor\PagoProveedorEjecucion;
use App\Models\PagoProveedor\PagoProveedorHistorial;
use App\Models\PagoProveedor\PagoProveedorReembolso;
use App\Models\PagoProveedor\PagoProveedorSolicitud;
use App\Models\PagoProveedor\PagoProveedorSolicitudProveedor;
use App\Traits\FileTrait;
use App\Traits\UsesObjectStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

class PagoProveedorCambioCargaService
{
    use FileTrait;
    use UsesObjectStorage;

    public function __construct(
        private readonly PagoProveedorHistorialService $history,
        private readonly PagoProveedorConfiguracionService $configuration,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function preview(int $requestId, int $providerId, string $kind, ?float $nuevo, ?float $tc): array
    {
        $provider = $this->find($requestId, $providerId);
        $this->assertCanChange($provider, $kind);
        $input = $this->input($provider, $kind, $nuevo, $tc);
        $calc = $kind === PagoProveedorCambioCarga::KIND_INSTALLMENT
            ? $this->calculator()->cuota2($input)
            : $this->calculator()->pago2($input);
        $calc['contexto'] = $this->context($provider, $kind, $input);
        if (!empty($calc['ok'])) {
            $calc['filas'] = $this->filasDetalle($kind, $input, $calc);
        }

        return $calc;
    }

    /**
     * @param  array{id: int|null, nombre: string, area: string}  $actor
     */
    public function apply(int $requestId, int $providerId, string $kind, float $nuevo, ?float $tc, string $motivo, ?string $motivoTexto, UploadedFile $proforma, array $actor): PagoProveedorSolicitud
    {
        return DB::transaction(function () use ($requestId, $providerId, $kind, $nuevo, $tc, $motivo, $motivoTexto, $proforma, $actor) {
            $provider = $this->find($requestId, $providerId, true);
            $this->assertCanChange($provider, $kind);
            $this->assertMotivo($motivo, $motivoTexto);
            $preview = $this->preview($requestId, $providerId, $kind, $nuevo, $tc);
            if (empty($preview['ok'])) {
                throw new PagoProveedorException((string) ($preview['message'] ?? 'No se puede guardar el cambio.'));
            }

            // Datos de partida: un T.C. confirmado después se recalcula contra ellos, no contra los montos ya reescritos.
            $preview['base'] = $this->input($provider, $kind, $nuevo, $tc);

            $version = (int) PagoProveedorCambioCarga::query()->where('request_provider_id', $provider->id)->max('version');
            $version = $version > 0 ? $version + 1 : 2;
            $code = (string) ($provider->code_supplier ?: 'PROVEEDOR');
            $ext = strtolower($proforma->getClientOriginalExtension() ?: 'pdf');
            $uploaded = $proforma->getClientOriginalName();
            $oldName = $provider->proforma_name ?: ('proforma_v1_'.$code.'.'.$this->extensionOf((string) $provider->proforma_name));
            if ($version === 2 && $provider->proforma_name && !str_starts_with((string) $provider->proforma_name, 'proforma_v1_')) {
                $oldName = 'proforma_v1_'.$code.'.'.$this->extensionOf((string) $provider->proforma_name);
                $provider->proforma_name = $oldName;
            }
            $newName = 'proforma_v'.$version.'_'.$code.'.'.$ext;
            $path = $this->storageFinalizeCdnPath($this->storageStoreUpload(
                $proforma,
                'pago-proveedor/proformas',
                'proforma-'.$provider->id.'-v'.$version.'.'.$ext
            ));

            $row = PagoProveedorCambioCarga::query()->create([
                'request_id' => $requestId,
                'request_provider_id' => $provider->id,
                'kind' => $kind,
                'version' => $version,
                'valor_antes' => $preview['valor_antes'],
                'valor_nuevo' => $preview['valor_nuevo'],
                'moneda' => $preview['moneda'],
                'tipo_cambio' => $preview['tc_hoy'],
                'motivo' => $motivo,
                'motivo_texto' => $motivo === PagoProveedorCambioCarga::MOTIVO_OTROS ? mb_substr(trim((string) $motivoTexto), 0, 150) : null,
                'proforma_anterior_path' => $provider->proforma_path,
                'proforma_anterior_nombre' => $oldName,
                'proforma_nueva_path' => $path,
                'proforma_nueva_nombre' => $newName,
                'proforma_subida_nombre' => $uploaded,
                'resultado' => $preview['tipo'],
                'monto' => $preview['monto'],
                'detalle_json' => $preview,
                'aviso_pendiente' => true,
                'aviso_enviado' => false,
                'aviso_plantilla' => $this->plantillaInicial($kind, (string) $preview['tipo']),
                'user_id' => $actor['id'],
                'user_name' => $actor['nombre'],
            ]);

            $provider->proforma_path = $path;
            $provider->proforma_name = $newName;
            if ($kind === PagoProveedorCambioCarga::KIND_INSTALLMENT) {
                $this->applyInstallment($provider, $preview, $row, $actor);
            } else {
                $this->applyPayment($provider, $preview, $row, $actor);
            }

            return $this->reload($requestId);
        });
    }

    /**
     * @param  array{id: int|null, nombre: string, area: string}  $actor
     */
    public function confirmPaymentRate(int $requestId, int $providerId, float $rate, array $actor): PagoProveedorSolicitud
    {
        return DB::transaction(function () use ($requestId, $providerId, $rate, $actor) {
            if ($rate <= 0) {
                throw new PagoProveedorException('El tipo de cambio debe ser mayor a 0.');
            }
            $provider = $this->find($requestId, $providerId, true);
            $summary = is_array($provider->summary_json) ? $provider->summary_json : [];
            if (empty($summary['pago2_tc_pendiente'])) {
                throw new PagoProveedorException('No hay un tipo de cambio del pago 2 por confirmar.');
            }
            $change = $this->latest($provider);
            if (!$change) {
                throw new PagoProveedorException('No hay un cambio de valor de carga.');
            }
            $beforeRate = (float) ($change->tipo_cambio_confirmado ?: $change->tipo_cambio);
            $beforeTotal = (float) $change->monto;
            $summary['pago2_tc_pendiente'] = false;
            $provider->summary_json = $summary;
            $provider->exchange_rate_pending = false;

            if (abs($rate - $beforeRate) > 0.00005) {
                $base = $change->detalle_json['base'] ?? null;
                $input = is_array($base) ? $base : $this->input($provider, PagoProveedorCambioCarga::KIND_PAYMENT, (float) $change->valor_nuevo, $rate);
                $input['tc_hoy'] = $rate;
                $input['recalculo'] = true;
                $preview = $this->calculator()->pago2($input);
                if (empty($preview['ok'])) {
                    throw new PagoProveedorException((string) ($preview['message'] ?? 'No se pudo recalcular el pago 2.'));
                }
                $preview['filas'] = $this->filasDetalle(PagoProveedorCambioCarga::KIND_PAYMENT, $input, $preview);
                $preview['base'] = $input;
                $this->writePaymentAmounts($provider, $preview);
                if ($preview['tipo'] !== PagoProveedorCambioCargaCalculo::RESULT_COLLECT) {
                    // Con el T.C. confirmado ya no hay nada que cobrar: el pago 2 pasa a ejecución.
                    $this->sendToExecution($provider, (float) $preview['monto']);
                }
                $change->tipo_cambio_confirmado = round($rate, 4);
                $change->monto = $preview['monto'];
                $change->detalle_json = $preview;
                $change->resultado = $preview['tipo'];
                if (!$change->aviso_enviado) {
                    $change->aviso_plantilla = $this->plantillaInicial(PagoProveedorCambioCarga::KIND_PAYMENT, (string) $preview['tipo']);
                    $change->aviso_pendiente = true;
                } else {
                    $change->aviso_plantilla = '7';
                    $change->aviso_pendiente = true;
                    $detail = $change->detalle_json;
                    $detail['total_antes_dep'] = $beforeTotal;
                    $detail['tc_nuevo'] = round($rate, 4);
                    $change->detalle_json = $detail;
                }
                $change->save();
                $this->history->registrar(
                    PagoProveedorHistorial::ENTITY_REQUEST,
                    $requestId,
                    'Tipo de cambio del pago 2',
                    $actor,
                    '1 USD = '.round($rate, 4).' RMB. '.($preview['tipo'] === PagoProveedorCambioCargaCalculo::RESULT_COLLECT ? 'Total a depositar $' : 'Reembolso aproximado $').number_format((float) $preview['monto'], 2, '.', '')
                );
            } else {
                $change->tipo_cambio_confirmado = round($rate, 4);
                $change->save();
                $provider->save();
                $this->history->registrar(PagoProveedorHistorial::ENTITY_REQUEST, $requestId, 'Tipo de cambio del pago 2', $actor, 'Confirmado 1 USD = '.round($rate, 4).' RMB');
            }

            return $this->reload($requestId);
        });
    }

    /**
     * Recalcula la cuota 2 cuando Ventas confirma un tipo de cambio distinto al del cambio de valor.
     *
     * @param  array{id: int|null, nombre: string, area: string}  $actor
     */
    public function afterInstallmentRate(PagoProveedorSolicitudProveedor $provider, float $rate, array $actor): void
    {
        $change = $this->latest($provider);
        if (!$change || $change->kind !== PagoProveedorCambioCarga::KIND_INSTALLMENT || $change->resultado === PagoProveedorCambioCargaCalculo::RESULT_CANCEL) {
            return;
        }
        $before = (float) ($change->tipo_cambio_confirmado ?: $change->tipo_cambio);
        $beforeTotal = (float) $change->monto;
        $change->tipo_cambio_confirmado = round($rate, 4);
        if ($before > 0 && abs($rate - $before) > 0.00005) {
            $base = $change->detalle_json['base'] ?? null;
            $input = is_array($base) ? $base : $this->input($provider, PagoProveedorCambioCarga::KIND_INSTALLMENT, (float) $change->valor_nuevo, $rate);
            $input['tc_hoy'] = $rate;
            $input['recalculo'] = true;
            $preview = $this->calculator()->cuota2($input);
            if (!empty($preview['ok'])) {
                $preview['filas'] = $this->filasDetalle(PagoProveedorCambioCarga::KIND_INSTALLMENT, $input, $preview);
                $preview['base'] = $input;
                $this->writeInstallmentAmounts($provider, $preview);
                $change->monto = $preview['total_nuevo'];
                $detail = $preview;
                $detail['total_antes_dep'] = $beforeTotal;
                $detail['tc_nuevo'] = round($rate, 4);
                $change->detalle_json = $detail;
                $change->aviso_plantilla = $change->aviso_enviado ? '8' : '4';
                $change->aviso_pendiente = true;
                $this->history->registrar(
                    PagoProveedorHistorial::ENTITY_REQUEST,
                    (int) $provider->request_id,
                    'Tipo de cambio de la cuota 2 actualizado',
                    $actor,
                    'La cuota 2 pasa de $'.number_format($beforeTotal, 2, '.', '').' a $'.number_format((float) $preview['total_nuevo'], 2, '.', '')
                );
            }
        }
        $change->save();
    }

    public function settleAfterPayment(PagoProveedorSolicitudProveedor $provider, PagoProveedorEjecucion $execution, array $actor): void
    {
        $change = $this->latest($provider);
        if (!$change || $change->kind !== PagoProveedorCambioCarga::KIND_PAYMENT) {
            return;
        }
        if ($change->resultado !== PagoProveedorCambioCargaCalculo::RESULT_REFUND || $change->reembolso_exacto !== null) {
            return;
        }
        if ((int) $execution->supplier_payment !== 2) {
            return;
        }
        $tolerance = (float) $this->configuration->value(PagoProveedorSolicitudProveedor::SETTING_TOLERANCE, 1);
        $exact = $this->calculator()->reembolsoExacto((float) $change->monto, (float) $execution->exchange_difference_usd, $tolerance);
        $change->reembolso_exacto = $exact['firmado'];
        $change->aviso_exacto_pendiente = true;
        $change->save();

        $this->keepOnlyOtherPaymentsDifference($provider, $exact['a_cobrar']);

        if (!$exact['a_cobrar'] && $exact['exacto'] > 0.005) {
            PagoProveedorReembolso::query()->create([
                'request_id' => $provider->request_id,
                'request_provider_id' => $provider->id,
                'origin' => PagoProveedorReembolso::ORIGIN_PAYMENT,
                'status' => PagoProveedorReembolso::STATUS_REQUESTED,
                'amount' => $exact['exacto'],
                'breakdown' => ['cambio_carga' => $exact['exacto'], 'aproximado' => (float) $change->monto],
                'reason' => 'Devolución exacta por cambio de valor de carga',
                'requested_at' => now(),
            ]);
        }
        $this->history->registrar(
            PagoProveedorHistorial::ENTITY_REQUEST,
            (int) $provider->request_id,
            'Devolución exacta por cambio de valor de carga',
            $actor,
            '$'.number_format((float) $exact['exacto'], 2, '.', '')
        );
    }

    /**
     * @return array{texto: string, imagen_base64: string|null, imagen_nombre: string|null, plantilla: string|null, cuentas: bool}
     */
    public function messagePreview(int $requestId, int $providerId, bool $exact = false): array
    {
        $provider = $this->find($requestId, $providerId);
        $change = $this->latest($provider);
        if (!$change) {
            throw new PagoProveedorException('No hay un cambio de valor de carga.');
        }
        $provider->loadMissing('solicitud');
        $texto = $exact ? $this->textoExacto($provider, $change) : $this->texto($provider, $change);
        $png = $exact ? null : $this->imagen($provider, $change);

        return [
            'texto' => $texto,
            'imagen_base64' => $png ? base64_encode($png) : null,
            'imagen_nombre' => $png ? 'Detalle_cambio_valor_carga_'.$provider->code_supplier.'.png' : null,
            'plantilla' => $exact ? '6' : $change->aviso_plantilla,
            'cuentas' => in_array($change->aviso_plantilla, ['1', '7'], true) && !$exact,
        ];
    }

    /**
     * @param  array{id: int|null, nombre: string, area: string}  $actor
     */
    public function markSent(int $requestId, int $providerId, array $actor, bool $exact = false): PagoProveedorSolicitud
    {
        $provider = $this->find($requestId, $providerId);
        $change = $this->latest($provider);
        if (!$change) {
            throw new PagoProveedorException('No hay un cambio de valor de carga.');
        }
        $this->sendToClient($provider, $change, $requestId, $providerId, $exact);
        if ($exact) {
            $change->aviso_exacto_pendiente = false;
        } else {
            $change->aviso_pendiente = false;
            $change->aviso_enviado = true;
        }
        $change->save();
        $this->history->registrar(
            PagoProveedorHistorial::ENTITY_REQUEST,
            $requestId,
            'Aviso del cambio de valor de carga de '.$provider->code_supplier.' enviado al cliente por WhatsApp',
            $actor
        );

        return $this->reload($requestId);
    }

    private function sendToClient(PagoProveedorSolicitudProveedor $provider, PagoProveedorCambioCarga $change, int $requestId, int $providerId, bool $exact): void
    {
        $provider->loadMissing('solicitud');
        $to = trim((string) $provider->solicitud->client_whatsapp);
        if ($to === '') {
            throw new PagoProveedorException('Falta el WhatsApp del cliente.');
        }
        if ($exact && $change->reembolso_exacto === null) {
            throw new PagoProveedorException('Todavía no hay una devolución exacta por avisar.');
        }
        $message = $this->messagePreview($requestId, $providerId, $exact);
        $whatsapp = app(PagoProveedorCotizacionWhatsappService::class);
        $context = 'cambio de valor de carga solicitud '.$requestId;
        // La imagen de las cuentas va antes del texto; el detalle, después.
        if ($message['cuentas']) {
            $whatsapp->enviarImagenCliente($to, resource_path('pago-proveedor/cuentas-bancarias.jpg'), $context);
        }
        $whatsapp->enviarTextoCliente($to, $message['texto'], $context);
        if ($message['imagen_base64'] !== null) {
            $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.preg_replace('/[^A-Za-z0-9_.-]+/', '_', (string) $message['imagen_nombre']);
            file_put_contents($path, base64_decode($message['imagen_base64']));
            try {
                $whatsapp->enviarImagenCliente($to, $path, $context, 'image/png');
            } finally {
                @unlink($path);
            }
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function present(PagoProveedorSolicitudProveedor $provider): array
    {
        if (!\Illuminate\Support\Facades\Schema::hasTable('pago_proveedor_cambios_carga')) {
            return [];
        }
        $rows = PagoProveedorCambioCarga::query()
            ->where('request_provider_id', $provider->id)
            ->orderByDesc('id')
            ->get();
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id' => $row->id,
                'kind' => $row->kind,
                'kind_label' => $row->kind === PagoProveedorCambioCarga::KIND_INSTALLMENT ? 'Cuota 2' : 'Pago 2',
                'fecha' => optional($row->created_at)->toIso8601String(),
                'usuario' => $row->user_name,
                'valor_antes' => $row->valor_antes,
                'valor_nuevo' => $row->valor_nuevo,
                'moneda' => $row->moneda,
                'tipo_cambio' => $row->tipo_cambio_confirmado ?: $row->tipo_cambio,
                'tipo_cambio_actualizado' => $row->tipo_cambio_confirmado && $row->tipo_cambio && abs($row->tipo_cambio_confirmado - $row->tipo_cambio) > 0.00005,
                'motivo' => $row->motivoLabel(),
                'proforma_anterior' => $row->proforma_anterior_nombre,
                'proforma_nueva' => $row->proforma_nueva_nombre,
                'proforma_subida' => $row->proforma_subida_nombre,
                'resultado' => $row->resultado,
                'monto' => $row->monto,
                'reembolso_exacto' => $row->reembolso_exacto,
                'estado' => $this->estadoLabel($provider, $row),
                'aviso_pendiente' => (bool) $row->aviso_pendiente,
                'aviso_enviado' => (bool) $row->aviso_enviado,
                'aviso_exacto_pendiente' => (bool) $row->aviso_exacto_pendiente,
                'detalle' => $row->detalle_json,
                'puede_cambiar' => $this->canChange($provider, $row->kind),
            ];
        }

        return $out;
    }

    public function ratePrefill(PagoProveedorSolicitudProveedor $provider): ?array
    {
        $change = $this->latest($provider);
        if (!$change || !$change->tipo_cambio) {
            return null;
        }
        $summary = is_array($provider->summary_json) ? $provider->summary_json : [];

        return [
            'tipo_cambio' => (float) ($change->tipo_cambio_confirmado ?: $change->tipo_cambio),
            'fecha' => optional($change->created_at)->timezone('America/Lima')->format('d/m/Y'),
            'pago2_pendiente' => !empty($summary['pago2_tc_pendiente']),
            'tc_pago1' => (float) ($summary['tc_pago1'] ?? 0),
        ];
    }

    public function canChange(PagoProveedorSolicitudProveedor $provider, string $kind): bool
    {
        try {
            $this->assertCanChange($provider, $kind);

            return true;
        } catch (PagoProveedorException) {
            return false;
        }
    }

    private function applyPayment(PagoProveedorSolicitudProveedor $provider, array $preview, PagoProveedorCambioCarga $row, array $actor): void
    {
        $this->writePaymentAmounts($provider, $preview);
        $summary = is_array($provider->summary_json) ? $provider->summary_json : [];
        $summary['tc_pago1'] = (float) ($provider->solicitud->exchange_rate ?? 0);
        $provider->second_payment_choice = PagoProveedorSolicitudProveedor::CHOICE_PROCEED;
        $provider->decision_due_at = null;

        if ($preview['tipo'] === PagoProveedorCambioCargaCalculo::RESULT_CANCEL) {
            $provider->second_payment_choice = PagoProveedorSolicitudProveedor::PAYMENT_REFUND;
            $provider->summary_json = $summary;
            $provider->save();
            $this->requestCancelledPaymentRefund($provider, $preview, $actor);
        } elseif ($preview['tipo'] === PagoProveedorCambioCargaCalculo::RESULT_COLLECT) {
            $summary['pago2_tc_pendiente'] = $provider->currency === PagoProveedorCotizacionProveedor::CURRENCY_RMB;
            $summary['cambio_cobro'] = $preview['monto'];
            $provider->summary_json = $summary;
            $provider->current_payment = 2;
            $provider->stage = PagoProveedorSolicitudProveedor::STAGE_DATA;
            $provider->status = PagoProveedorSolicitudProveedor::STATUS_IN_PROGRESS;
            $this->clearApproval($provider);
            $provider->exchange_rate_pending = !empty($summary['pago2_tc_pendiente']);
            $provider->save();
        } else {
            $summary['reembolso_aproximado'] = $preview['monto'];
            $summary['reembolso_cambio_pendiente'] = true;
            $provider->summary_json = $summary;
            $provider->current_payment = 2;
            $provider->stage = PagoProveedorSolicitudProveedor::STAGE_EXECUTION;
            $provider->status = PagoProveedorSolicitudProveedor::STATUS_IN_PROGRESS;
            $provider->save();
        }

        $this->history->registrar(
            PagoProveedorHistorial::ENTITY_REQUEST,
            (int) $provider->request_id,
            'Valor de carga de '.$provider->code_supplier.' modificado',
            $actor,
            $this->historyLine($row, $preview)
        );
    }

    private function applyInstallment(PagoProveedorSolicitudProveedor $provider, array $preview, PagoProveedorCambioCarga $row, array $actor): void
    {
        $provider->second_installment_choice = $preview['tipo'] === PagoProveedorCambioCargaCalculo::RESULT_CANCEL
            ? PagoProveedorSolicitudProveedor::CHOICE_CANCEL
            : PagoProveedorSolicitudProveedor::CHOICE_PROCEED;
        $provider->decision_due_at = null;
        if ($preview['tipo'] === PagoProveedorCambioCargaCalculo::RESULT_CANCEL) {
            $provider->status = PagoProveedorSolicitudProveedor::STATUS_COMPLETED;
            $provider->save();
        } else {
            $this->writeInstallmentAmounts($provider, $preview);
            $provider->current_installment = 2;
            $provider->stage = PagoProveedorSolicitudProveedor::STAGE_DATA;
            $provider->status = PagoProveedorSolicitudProveedor::STATUS_IN_PROGRESS;
            $this->clearApproval($provider);
            $provider->exchange_rate_pending = $provider->currency === PagoProveedorCotizacionProveedor::CURRENCY_RMB;
            $provider->save();
        }
        $this->history->registrar(
            PagoProveedorHistorial::ENTITY_REQUEST,
            (int) $provider->request_id,
            'Valor de carga de '.$provider->code_supplier.' modificado',
            $actor,
            $this->historyLine($row, $preview)
        );
    }

    private function clearApproval(PagoProveedorSolicitudProveedor $provider): void
    {
        $provider->approval_status = null;
        $provider->approval_mode = null;
        $provider->approved_at = null;
        $provider->approved_by_user_id = null;
    }

    private function sendToExecution(PagoProveedorSolicitudProveedor $provider, float $approximate): void
    {
        $summary = is_array($provider->summary_json) ? $provider->summary_json : [];
        $summary['reembolso_aproximado'] = $approximate;
        $summary['reembolso_cambio_pendiente'] = true;
        unset($summary['cambio_cobro']);
        $provider->summary_json = $summary;
        $provider->stage = PagoProveedorSolicitudProveedor::STAGE_EXECUTION;
        $provider->approval_status = PagoProveedorSolicitudProveedor::APPROVAL_APPROVED;
        $provider->approval_mode = PagoProveedorSolicitudProveedor::APPROVAL_MANUAL;
        $provider->save();
    }

    /**
     * Pago 2 en cero (caso 3): se devuelve lo depositado para el pago 2, la segunda administrativa
     * y la diferencia de tramo bancario si la hay.
     *
     * @param  array<string, mixed>  $preview
     * @param  array{id: int|null, nombre: string, area: string}  $actor
     */
    private function requestCancelledPaymentRefund(PagoProveedorSolicitudProveedor $provider, array $preview, array $actor): void
    {
        $amount = round((float) $preview['monto'], 2);
        if ($amount <= 0.005) {
            return;
        }
        PagoProveedorReembolso::query()->create([
            'request_id' => $provider->request_id,
            'request_provider_id' => $provider->id,
            'origin' => PagoProveedorReembolso::ORIGIN_PAYMENT,
            'status' => PagoProveedorReembolso::STATUS_REQUESTED,
            'amount' => $amount,
            'breakdown' => [
                'cargo' => (float) $preview['pago2_usd_antes'],
                'admin' => round(-(float) $preview['diff_admin'], 2),
                'bancaria' => round(-(float) $preview['diff_bancaria'], 2),
            ],
            'reason' => 'Valor de carga igual a lo ya pagado',
            'requested_at' => now(),
        ]);
        $this->history->registrar(PagoProveedorHistorial::ENTITY_REQUEST, (int) $provider->request_id, 'Reembolso solicitado', $actor, 'Pago 2 $'.number_format($amount, 2, '.', ''));
    }

    /**
     * Deshace la devolución exacta cuando Operaciones China edita o deshace el pago 2.
     */
    public function unsettle(PagoProveedorSolicitudProveedor $provider): void
    {
        $change = $this->latest($provider);
        if (!$change || $change->kind !== PagoProveedorCambioCarga::KIND_PAYMENT || $change->reembolso_exacto === null) {
            return;
        }
        $refunds = $provider->refunds()->where('origin', PagoProveedorReembolso::ORIGIN_PAYMENT)->get();
        foreach ($refunds as $refund) {
            if (!is_array($refund->breakdown) || !isset($refund->breakdown['cambio_carga'])) {
                continue;
            }
            if ($refund->status !== PagoProveedorReembolso::STATUS_REQUESTED) {
                throw new PagoProveedorException('La devolución del cambio de valor de carga ya fue atendida: este pago no se puede modificar.');
            }
            $refund->delete();
        }
        $change->reembolso_exacto = null;
        $change->aviso_exacto_pendiente = false;
        $change->save();
        $provider->unsetRelation('refunds');
    }

    /**
     * La diferencia de cambio del pago 2 queda dentro de la devolución exacta; la de los otros pagos sigue aparte.
     */
    private function keepOnlyOtherPaymentsDifference(PagoProveedorSolicitudProveedor $provider, bool $exactToCollect): void
    {
        $provider->refunds()
            ->where('origin', PagoProveedorReembolso::ORIGIN_EXCHANGE)
            ->where('status', PagoProveedorReembolso::STATUS_CONSULT)
            ->delete();
        $provider->load('ejecuciones');
        $others = $provider->ejecuciones->filter(fn ($execution) => (int) $execution->supplier_payment !== 2);
        $refund = round((float) $others->where('exchange_result', PagoProveedorEjecucion::RESULT_REFUND)->sum(fn ($execution) => abs((float) $execution->exchange_difference_usd)), 2);
        $alreadyRequested = $provider->refunds()->where('origin', PagoProveedorReembolso::ORIGIN_EXCHANGE)->exists();
        if ($refund > 0.005 && !$alreadyRequested) {
            PagoProveedorReembolso::query()->create([
                'request_id' => $provider->request_id,
                'request_provider_id' => $provider->id,
                'origin' => PagoProveedorReembolso::ORIGIN_EXCHANGE,
                'status' => PagoProveedorReembolso::STATUS_CONSULT,
                'amount' => $refund,
                'breakdown' => ['difference_usd' => $refund],
            ]);
        }
        if ($exactToCollect || $others->contains('exchange_result', PagoProveedorEjecucion::RESULT_COLLECT)) {
            $provider->exchange_result = PagoProveedorEjecucion::RESULT_COLLECT;
        } else {
            $provider->exchange_result = $refund > 0.005 ? PagoProveedorEjecucion::RESULT_REFUND : PagoProveedorEjecucion::RESULT_WITHIN;
        }
        $provider->save();
        $provider->unsetRelation('refunds');
    }

    public function awaitsExactRefund(PagoProveedorSolicitudProveedor $provider): bool
    {
        $change = $this->latest($provider);
        if (!$change || $change->kind !== PagoProveedorCambioCarga::KIND_PAYMENT) {
            return false;
        }
        $provider->loadMissing('ejecuciones');

        return $change->resultado === PagoProveedorCambioCargaCalculo::RESULT_REFUND
            && $change->reembolso_exacto === null
            && $provider->ejecuciones->contains(fn ($execution) => (int) $execution->supplier_payment === 2 && $execution->rate_pending);
    }

    /**
     * Total a cobrar por tipo de cambio cuando la devolución exacta ya absorbió la diferencia del pago 2.
     */
    public function netToCollect(PagoProveedorSolicitudProveedor $provider): ?float
    {
        $change = $this->settledChange($provider);
        if (!$change) {
            return null;
        }
        $others = (float) $provider->ejecuciones
            ->filter(fn ($execution) => (int) $execution->supplier_payment !== 2 && $execution->exchange_result === PagoProveedorEjecucion::RESULT_COLLECT)
            ->sum(fn ($execution) => abs((float) $execution->exchange_difference_usd));

        return round($others + max(0, -(float) $change->reembolso_exacto), 2);
    }

    /**
     * Cambio de pago 2 con la devolución exacta ya calculada.
     */
    public function settledChange(PagoProveedorSolicitudProveedor $provider): ?PagoProveedorCambioCarga
    {
        $change = $this->latest($provider);

        return $change && $change->kind === PagoProveedorCambioCarga::KIND_PAYMENT && $change->reembolso_exacto !== null ? $change : null;
    }

    private function writePaymentAmounts(PagoProveedorSolicitudProveedor $provider, array $preview): void
    {
        $summary = is_array($provider->summary_json) ? $provider->summary_json : [];
        $payments = is_array($summary['pagos_proveedor'] ?? null) ? $summary['pagos_proveedor'] : [[], []];
        $payments[0]['yuan'] = $preview['pago1'];
        $payments[0]['carga'] = $preview['pago1_usd'];
        $payments[0]['porcentaje'] = $preview['pct1'];
        $payments[1] = $payments[1] ?? [];
        $payments[1]['yuan'] = $preview['pago2'];
        $payments[1]['carga'] = $preview['pago2_usd'];
        $payments[1]['porcentaje'] = $preview['pct2'];
        $payments[1]['numero'] = 2;
        $summary['pagos_proveedor'] = $payments;
        $summary['rmb'] = $preview['valor_nuevo'];
        $cuotas = is_array($summary['cuotas'] ?? null) ? $summary['cuotas'] : [];
        if ($cuotas !== []) {
            $paid = 0.0;
            foreach ($provider->aplicaciones as $aplicacion) {
                $paid += (float) $aplicacion->amount;
            }
            $cuotas[0]['carga'] = $preview['valor_usd'];
            $cuotas[0]['bancaria'] = $preview['bancaria_nueva'];
            $cuotas[0]['administrativa'] = $preview['admin_nueva'];
            $cuotas[0]['total'] = round($paid + ($preview['tipo'] === PagoProveedorCambioCargaCalculo::RESULT_COLLECT ? $preview['monto'] : 0), 2);
            if ($preview['tipo'] !== PagoProveedorCambioCargaCalculo::RESULT_COLLECT) {
                $cuotas[0]['total'] = round((float) ($cuotas[0]['total'] ?? $paid), 2);
                // El cliente ya depositó el total original: el requerido no baja aunque el valor baje.
                $cuotas[0]['total'] = round(max($paid, (float) ($summary['cuotas'][0]['total'] ?? $paid)), 2);
            }
            $summary['cuotas'] = $cuotas;
        }
        $provider->summary_json = $summary;
        $provider->cargo_value_usd = $preview['valor_usd'];
        $provider->bank_fee_amount = $preview['bancaria_nueva'];
        $provider->admin_fee_amount = $preview['admin_nueva'];
        $provider->first_share_percent = $preview['pct1'];
        $provider->second_share_percent = $preview['pct2'];
        $provider->save();
    }

    private function writeInstallmentAmounts(PagoProveedorSolicitudProveedor $provider, array $preview): void
    {
        $summary = is_array($provider->summary_json) ? $provider->summary_json : [];
        $cuotas = is_array($summary['cuotas'] ?? null) ? $summary['cuotas'] : [];
        if (!isset($cuotas[0])) {
            $cuotas[0] = [];
        }
        $cuotas[0]['fija'] = true;
        $cuotas[1] = [
            'numero' => 2,
            'porcentaje' => $preview['pct2'],
            'carga' => $preview['cuota2_usd'],
            'bancaria' => $preview['bancaria_nueva'],
            'administrativa' => $preview['admin_nueva'],
            'total' => $preview['total_nuevo'],
            'yuan' => $preview['cuota2'],
        ];
        $cuotas[0]['yuan'] = $preview['cuota1'];
        $cuotas[0]['porcentaje'] = $preview['pct1'];
        $summary['cuotas'] = $cuotas;
        $summary['rmb'] = $preview['moneda'] === 'RMB' ? $preview['valor_nuevo'] : ($summary['rmb'] ?? null);
        $provider->summary_json = $summary;
        $provider->cargo_value_usd = $preview['valor_usd'];
        $provider->first_share_percent = $preview['pct1'];
        $provider->second_share_percent = $preview['pct2'];
        $provider->bank_fee_amount = round((float) ($cuotas[0]['bancaria'] ?? 0) + $preview['bancaria_nueva'], 2);
        $provider->save();
    }

    /**
     * @return array<string, mixed>
     */
    private function input(PagoProveedorSolicitudProveedor $provider, string $kind, ?float $nuevo, ?float $tc): array
    {
        $provider->loadMissing(['solicitud', 'solicitud.proveedores', 'aplicaciones']);
        $summary = is_array($provider->summary_json) ? $provider->summary_json : [];
        $rmb = $provider->currency === PagoProveedorCotizacionProveedor::CURRENCY_RMB;
        $rate = (float) ($provider->solicitud->exchange_rate ?? 0);
        $valorAntes = $rmb ? (float) ($summary['rmb'] ?? 0) : (float) $provider->cargo_value_usd;
        if ($valorAntes <= 0 && $rmb && $rate > 0) {
            $valorAntes = round((float) $provider->cargo_value_usd * $rate, 2);
        }
        $payments = is_array($summary['pagos_proveedor'] ?? null) ? $summary['pagos_proveedor'] : [];
        $cuotas = is_array($summary['cuotas'] ?? null) ? $summary['cuotas'] : [];

        if ($kind === PagoProveedorCambioCarga::KIND_INSTALLMENT) {
            $c1 = $cuotas[0] ?? [];
            $c2 = $cuotas[1] ?? [];
            $cuota1Usd = (float) ($c1['carga'] ?? 0);
            $cuota1 = $rmb ? (float) ($c1['yuan'] ?? ($rate > 0 ? round($cuota1Usd * $rate, 2) : 0)) : $cuota1Usd;

            return [
                'moneda' => $provider->currency,
                'valor_antes' => $valorAntes,
                'valor_nuevo' => $nuevo ?? 0,
                'cuota1' => $cuota1,
                'cuota1_usd' => $cuota1Usd,
                'cuota2_usd_antes' => (float) ($c2['carga'] ?? 0),
                'tc_hoy' => $tc ?? 0,
                'tc_cotizacion' => $rate,
                'bancaria_cuota2_antes' => (float) ($c2['bancaria'] ?? 0),
                'admin_cuota2' => (float) ($c2['administrativa'] ?? 0),
                'cobra_bancaria' => (bool) $provider->charges_bank_fee,
                'total_cuota2_antes' => (float) ($c2['total'] ?? 0),
            ];
        }

        $p1 = $payments[0] ?? [];
        $p2 = $payments[1] ?? [];
        $pago1Usd = (float) ($p1['carga'] ?? 0);
        $pago1 = isset($p1['yuan']) ? (float) $p1['yuan'] : ($rmb ? PagoProveedorYuanService::yuanDelPago($valorAntes, $payments, 1) : $pago1Usd);
        $envio = $this->envio($provider);

        return [
            'moneda' => $provider->currency,
            'valor_antes' => $valorAntes,
            'valor_nuevo' => $nuevo ?? 0,
            'pago1' => $pago1,
            'pago1_usd' => $pago1Usd,
            'pago2_usd_antes' => (float) ($p2['carga'] ?? 0),
            'valor_usd_antes' => (float) $provider->cargo_value_usd,
            'tc_hoy' => $tc ?? 0,
            'tc_cotizacion' => $rate,
            'bancaria_antes' => (float) $provider->bank_fee_amount,
            'admin_antes' => (float) $provider->admin_fee_amount,
            'cobra_bancaria' => (bool) $provider->charges_bank_fee,
            'cobra_admin' => (bool) $provider->charges_admin_fee,
            'bancaria_incluida' => $provider->bank_fee_on_position !== null && (int) $provider->bank_fee_on_position !== (int) $provider->position,
            'envio_usd' => $envio['ahora'],
            'envio_usd_antes' => $envio['antes'],
        ];
    }

    /**
     * @return array{antes: float|null, ahora: float|null}
     */
    private function envio(PagoProveedorSolicitudProveedor $provider): array
    {
        if ($provider->currency !== PagoProveedorCotizacionProveedor::CURRENCY_RMB || !$provider->charges_bank_fee) {
            return ['antes' => null, 'ahora' => null];
        }
        $sum = 0.0;
        $count = 0;
        foreach ($provider->solicitud->proveedores ?? [] as $other) {
            if ($other->currency !== PagoProveedorCotizacionProveedor::CURRENCY_RMB || !$other->charges_bank_fee) {
                continue;
            }
            if ($other->status === PagoProveedorSolicitudProveedor::STATUS_CANCELLED) {
                continue;
            }
            $sum += (float) $other->cargo_value_usd;
            $count++;
        }

        return $count >= 2 ? ['antes' => round($sum, 2), 'ahora' => round($sum, 2)] : ['antes' => null, 'ahora' => null];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function context(PagoProveedorSolicitudProveedor $provider, string $kind, array $input): array
    {
        $summary = is_array($provider->summary_json) ? $provider->summary_json : [];
        $rmb = $provider->currency === 'RMB';
        $valorActual = $rmb ? ($summary['rmb'] ?? null) : $provider->cargo_value_usd;
        $out = [
            'kind' => $kind,
            'codigo' => $provider->code_supplier,
            'moneda' => $provider->currency,
            'valor_actual' => $valorActual,
            'valor_usd' => $provider->cargo_value_usd,
            'reparto' => $provider->first_share_percent.' % – '.$provider->second_share_percent.' %',
            'puede' => $this->canChange($provider, $kind),
        ];

        if ($kind === PagoProveedorCambioCarga::KIND_INSTALLMENT) {
            $cuota1 = (float) ($input['cuota1'] ?? 0);
            $cuota1Usd = (float) ($input['cuota1_usd'] ?? 0);
            $cuota2Usd = (float) ($input['cuota2_usd_antes'] ?? 0);
            $cuota2 = $rmb && $valorActual ? round((float) $valorActual - $cuota1, 2) : $cuota2Usd;
            $out['cuota1'] = $cuota1;
            $out['cuota1_usd'] = $cuota1Usd;
            $out['cuota2'] = $cuota2;
            $out['cuota2_usd'] = $cuota2Usd;
            $out['pct1'] = $provider->first_share_percent;
            $out['pct2'] = $provider->second_share_percent;

            return $out;
        }

        $pago1 = (float) ($input['pago1'] ?? 0);
        $pago1Usd = (float) ($input['pago1_usd'] ?? 0);
        $pago2Usd = (float) ($input['pago2_usd_antes'] ?? 0);
        $pago2 = $rmb && $valorActual ? round((float) $valorActual - $pago1, 2) : $pago2Usd;
        $out['pago1'] = $pago1;
        $out['pago1_usd'] = $pago1Usd;
        $out['pago2'] = $pago2;
        $out['pago2_usd'] = $pago2Usd;
        $out['pct1'] = $provider->first_share_percent;
        $out['pct2'] = $provider->second_share_percent;

        return $out;
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $calc
     * @return array<int, array<string, mixed>>
     */
    private function filasDetalle(string $kind, array $input, array $calc): array
    {
        $rmb = strtoupper((string) ($calc['moneda'] ?? 'USD')) === 'RMB';
        $antes = (float) ($calc['valor_antes'] ?? 0);

        if ($kind === PagoProveedorCambioCarga::KIND_INSTALLMENT) {
            $cuota1 = (float) ($calc['cuota1'] ?? 0);
            $cuota1Usd = (float) ($calc['cuota1_usd'] ?? 0);
            $cuota2Antes = $rmb ? round($antes - $cuota1, 2) : (float) ($calc['cuota2_usd_antes'] ?? 0);
            $pct1Antes = $antes > 0 ? round($cuota1 * 100 / $antes, 1) : 0;
            $pct2Antes = $antes > 0 ? round($cuota2Antes * 100 / $antes, 1) : 0;
            $comisionAntes = round((float) ($calc['bancaria_antes'] ?? 0) + (float) ($calc['admin_antes'] ?? 0), 2);
            $comisionAhora = round((float) ($calc['bancaria_nueva'] ?? 0) + (float) ($calc['admin_nueva'] ?? 0), 2);
            $tcAntes = (float) ($input['tc_cotizacion'] ?? 0);
            $tcAhora = (float) ($calc['tc_hoy'] ?? 0);

            return [
                $this->fila('Cuota 1 · valor de carga', 'ya pagada · no cambia', $cuota1, $cuota1Usd, $pct1Antes, $cuota1, $cuota1Usd, (float) ($calc['pct1'] ?? 0), true, $rmb, $tcAntes, $tcAntes),
                $this->fila('Cuota 1 · comisiones', 'ya pagadas · no cambian', $comisionAntes, $comisionAntes, null, $comisionAntes, $comisionAntes, null, true, false, 0, 0),
                $this->fila('Cuota 2 · valor de carga', null, $cuota2Antes, (float) ($calc['cuota2_usd_antes'] ?? 0), $pct2Antes, (float) ($calc['cuota2'] ?? 0), (float) ($calc['cuota2_usd'] ?? 0), (float) ($calc['pct2'] ?? 0), false, $rmb, $tcAntes, $tcAhora),
                $this->fila('Cuota 2 · comisiones', 'Bancaria $'.number_format((float) ($calc['bancaria_nueva'] ?? 0), 2).' · Administrativa $'.number_format((float) ($calc['admin_nueva'] ?? 0), 2), $comisionAntes, $comisionAntes, null, $comisionAhora, $comisionAhora, null, false, false, 0, 0),
                $this->fila('Total de la cuota 2', null, (float) ($calc['total_antes'] ?? 0), (float) ($calc['total_antes'] ?? 0), null, (float) ($calc['total_nuevo'] ?? 0), (float) ($calc['total_nuevo'] ?? 0), null, false, false, 0, 0),
            ];
        }

        $pago1 = (float) ($calc['pago1'] ?? 0);
        $pago1Usd = (float) ($calc['pago1_usd'] ?? 0);
        $pago2Antes = $rmb ? round($antes - $pago1, 2) : (float) ($calc['pago2_usd_antes'] ?? 0);
        $pct1Antes = $antes > 0 ? round($pago1 * 100 / $antes, 1) : 0;
        $pct2Antes = $antes > 0 ? round($pago2Antes * 100 / $antes, 1) : 0;
        $comisionAntes = round((float) ($calc['bancaria_antes'] ?? 0) + (float) ($calc['admin_antes'] ?? 0), 2);
        $comisionAhora = round((float) ($calc['bancaria_nueva'] ?? 0) + (float) ($calc['admin_nueva'] ?? 0), 2);
        $totalAntes = round($pago1Usd + (float) ($calc['pago2_usd_antes'] ?? 0) + $comisionAntes, 2);
        $totalAhora = round($pago1Usd + (float) ($calc['pago2_usd'] ?? 0) + $comisionAhora, 2);
        $notaBancaria = abs((float) ($calc['diff_bancaria'] ?? 0)) > 0.005
            ? 'La comisión bancaria cambia de tramo'
            : null;
        $tcAntes = (float) ($input['tc_cotizacion'] ?? 0);
        $tcAhora = (float) ($calc['tc_hoy'] ?? 0);

        return [
            $this->fila('Pago 1 · ya realizado', 'no cambia', $pago1, $pago1Usd, $pct1Antes, $pago1, $pago1Usd, (float) ($calc['pct1'] ?? 0), true, $rmb, $tcAntes, $tcAntes),
            $this->fila('Pago 2 · pendiente', $rmb ? 'con el T.C. de hoy' : null, $pago2Antes, (float) ($calc['pago2_usd_antes'] ?? 0), $pct2Antes, (float) ($calc['pago2'] ?? 0), (float) ($calc['pago2_usd'] ?? 0), (float) ($calc['pct2'] ?? 0), false, $rmb, $tcAntes, $tcAhora),
            $this->fila('Comisiones', trim('Bancaria $'.number_format((float) ($calc['bancaria_nueva'] ?? 0), 2).' · Administrativa $'.number_format((float) ($calc['admin_nueva'] ?? 0), 2).($notaBancaria ? ' · '.$notaBancaria : '')), $comisionAntes, $comisionAntes, null, $comisionAhora, $comisionAhora, null, false, false, 0, 0),
            $this->fila('Total', null, $totalAntes, $totalAntes, null, $totalAhora, $totalAhora, null, false, false, 0, 0),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function fila(string $label, ?string $sub, float $antes, float $antesUsd, ?float $antesPct, float $ahora, float $ahoraUsd, ?float $ahoraPct, bool $gris, bool $rmb, float $antesTc, float $ahoraTc): array
    {
        return [
            'label' => $label,
            'sub' => $sub,
            'antes' => $antes,
            'antes_usd' => $antesUsd,
            'antes_pct' => $antesPct,
            'antes_tc' => $antesTc > 0 ? $antesTc : null,
            'ahora' => $ahora,
            'ahora_usd' => $ahoraUsd,
            'ahora_pct' => $ahoraPct,
            'ahora_tc' => $ahoraTc > 0 ? $ahoraTc : null,
            'gris' => $gris,
            'rmb' => $rmb,
        ];
    }

    private function assertCanChange(PagoProveedorSolicitudProveedor $provider, string $kind): void
    {
        if ($provider->status === PagoProveedorSolicitudProveedor::STATUS_CANCELLED) {
            throw new PagoProveedorException('Este proveedor está anulado.');
        }
        if ($kind === PagoProveedorCambioCarga::KIND_PAYMENT) {
            if ($provider->supplier_payment_mode !== PagoProveedorCotizacionProveedor::MODE_SPLIT) {
                throw new PagoProveedorException('Este proveedor no tiene pago 2.');
            }
            $provider->loadMissing('ejecuciones');
            $paidTwo = $provider->ejecuciones->contains(fn ($e) => (int) $e->supplier_payment === 2);
            if ($paidTwo) {
                throw new PagoProveedorException('El pago 2 ya se ejecutó: el valor de carga ya no se puede cambiar.');
            }
            $waiting = (int) $provider->stage === PagoProveedorSolicitudProveedor::STAGE_CONFIRMATION && $provider->second_payment_choice === null;
            $after = $provider->second_payment_choice === PagoProveedorSolicitudProveedor::CHOICE_PROCEED;
            if (!$waiting && !$after) {
                throw new PagoProveedorException('El valor de carga solo se puede cambiar antes de ejecutar el pago 2.');
            }

            return;
        }
        if ($provider->client_payment_mode !== PagoProveedorCotizacionProveedor::MODE_SPLIT) {
            throw new PagoProveedorException('Este proveedor no tiene cuota 2.');
        }
        if ((int) $provider->current_installment >= 2) {
            $provider->loadMissing('aplicaciones.abono');
            $hasDeposit = $provider->aplicaciones->contains(function ($aplicacion) {
                return $aplicacion->abono && $aplicacion->abono->status !== 'anulado' && (int) ($aplicacion->installment ?? 2) >= 2;
            });
            // Si la cuota 2 ya tiene abono, no se cambia.
            if ($hasDeposit && (int) $provider->stage !== PagoProveedorSolicitudProveedor::STAGE_DATA) {
                throw new PagoProveedorException('La cuota 2 ya empezó: el valor de carga ya no se puede cambiar.');
            }
        }
        $waiting = (int) $provider->stage === PagoProveedorSolicitudProveedor::STAGE_CONFIRMATION && $provider->second_installment_choice === null;
        $started = $provider->second_installment_choice === PagoProveedorSolicitudProveedor::CHOICE_PROCEED && (int) $provider->current_installment >= 2;
        if (!$waiting && !$started) {
            throw new PagoProveedorException('El valor de carga solo se puede cambiar antes de cobrar la cuota 2.');
        }
    }

    private function assertMotivo(string $motivo, ?string $texto): void
    {
        $ok = [
            PagoProveedorCambioCarga::MOTIVO_AGREGO,
            PagoProveedorCambioCarga::MOTIVO_ELIMINO,
            PagoProveedorCambioCarga::MOTIVO_PRECIO,
            PagoProveedorCambioCarga::MOTIVO_OTROS,
        ];
        if (!in_array($motivo, $ok, true)) {
            throw new PagoProveedorException('Elige el motivo del cambio.');
        }
        if ($motivo === PagoProveedorCambioCarga::MOTIVO_OTROS && trim((string) $texto) === '') {
            throw new PagoProveedorException('Escribe el motivo.');
        }
        if ($motivo === PagoProveedorCambioCarga::MOTIVO_OTROS && mb_strlen(trim((string) $texto)) > 150) {
            throw new PagoProveedorException('El motivo admite hasta 150 caracteres.');
        }
    }

    private function plantillaInicial(string $kind, string $tipo): string
    {
        if ($kind === PagoProveedorCambioCarga::KIND_INSTALLMENT) {
            return $tipo === PagoProveedorCambioCargaCalculo::RESULT_CANCEL ? '5' : '4';
        }

        return match ($tipo) {
            PagoProveedorCambioCargaCalculo::RESULT_COLLECT => '1',
            PagoProveedorCambioCargaCalculo::RESULT_CANCEL => '3',
            default => '2',
        };
    }

    private function texto(PagoProveedorSolicitudProveedor $provider, PagoProveedorCambioCarga $change): string
    {
        $nombre = $this->primerNombre((string) ($provider->solicitud->client_name ?? ''));
        $prov = $this->proveedorLabel($provider);
        $antes = $this->montoMoneda((float) $change->valor_antes, $change->moneda);
        $despues = $this->montoMoneda((float) $change->valor_nuevo, $change->moneda);
        $total = '$'.number_format((float) $change->monto, 2, '.', ',');
        $detalle = is_array($change->detalle_json) ? $change->detalle_json : [];
        $plantilla = (string) $change->aviso_plantilla;

        return match ($plantilla) {
            '1' => "Hola, {$nombre} 🙋🏻‍♀️\nActualizamos el valor de carga de tu proveedor según la nueva proforma. Para completar el segundo pago, te compartimos nuestras cuentas bancarias. 👆🏻\n✅ Proveedor: *{$prov}*\n📦 Valor de carga: ~{$antes}~ → *{$despues}*\n💰 *Total a depositar: {$total}*\n📎 En la imagen te compartimos el detalle.\n👉 Validaremos tu depósito y realizaremos el segundo pago a tu proveedor.",
            '2' => "Hola, {$nombre} 🙋🏻‍♀️\nActualizamos el valor de carga de tu proveedor según la nueva proforma. Con el nuevo monto, tienes una diferencia a tu favor.\n✅ Proveedor: *{$prov}*\n📦 Valor de carga: ~{$antes}~ → *{$despues}*\n💰 *Devolución aproximada: {$total}*\n📎 En la imagen te compartimos el detalle.\n📝 Para realizar el reembolso, envíanos:\n▪ Banco\n▪ N.° de cuenta o CCI\n▪ Nombre del titular\n👉 El segundo pago a tu proveedor sigue su curso. Con el tipo de cambio de ese pago te confirmaremos el importe exacto.",
            '3' => "Hola, {$nombre} 🙋🏻‍♀️\nActualizamos el valor de carga de tu proveedor según la nueva proforma. Con el nuevo monto, el pago a tu proveedor quedó completo con el primer pago, así que no se realizará un segundo pago.\n✅ Proveedor: *{$prov}*\n📦 Valor de carga: ~{$antes}~ → *{$despues}*\n💰 *Total a reembolsar: {$total}*\n📎 En la imagen te compartimos el detalle.\n📝 Para realizar el reembolso, envíanos:\n▪ Banco\n▪ N.° de cuenta o CCI\n▪ Nombre del titular",
            '4' => $this->textoCuota($nombre, $prov, $antes, $despues, $detalle, $change),
            '5' => "Hola, {$nombre} 🙋🏻‍♀️\nActualizamos el valor de carga de tu proveedor según la nueva proforma. Con el nuevo monto, tu pago quedó completo con la cuota 1, así que ya no tendrás que pagar la cuota 2.\n✅ Proveedor: *{$prov}*\n📦 Valor de carga: ~{$antes}~ → *{$despues}*\n➡ *Cuota 2: no aplica*\n📎 En la imagen te compartimos el detalle.\n👉 Tu pedido sigue su curso sin pagos pendientes con nosotros.",
            '7' => $this->textoTcPago2($nombre, $prov, $detalle, $change),
            '8' => $this->textoTcCuota($nombre, $prov, $detalle, $change),
            default => "Hola, {$nombre} 🙋🏻‍♀️\nActualizamos el valor de carga de tu proveedor.",
        };
    }

    private function textoCuota(string $nombre, string $prov, string $antes, string $despues, array $detalle, PagoProveedorCambioCarga $change): string
    {
        $antesTotal = '$'.number_format((float) ($detalle['total_antes'] ?? 0), 2, '.', ',');
        $ahora = '$'.number_format((float) $change->monto, 2, '.', ',').($change->moneda === 'RMB' ? ' (aprox.)' : '');
        $rate = (float) ($change->tipo_cambio_confirmado ?: $change->tipo_cambio);
        $tc = $change->moneda === 'RMB' && $rate > 0
            ? "\n➡ Tipo de cambio: 1 USD = ".$this->tasa($rate).' RMB (hoy)'
            : '';

        return "Hola, {$nombre} 🙋🏻‍♀️\nActualizamos el valor de carga de tu proveedor según la nueva proforma.\n✅ Proveedor: *{$prov}*\n📦 Valor de carga: ~{$antes}~ → *{$despues}*\n➡ Cuota 2 (antes): ~{$antesTotal}~\n➡ Cuota 2 (actualizado): *{$ahora}*{$tc}\n📎 En la imagen te compartimos el detalle.";
    }

    private function textoTcPago2(string $nombre, string $prov, array $detalle, PagoProveedorCambioCarga $change): string
    {
        $tc = $this->tasa((float) ($detalle['tc_nuevo'] ?? $change->tipo_cambio_confirmado));
        $antes = '$'.number_format((float) ($detalle['total_antes_dep'] ?? 0), 2, '.', ',');
        $ahora = '$'.number_format((float) $change->monto, 2, '.', ',');

        return "Hola, {$nombre} 🙋🏻‍♀️\nActualizamos el monto a depositar con el tipo de cambio de hoy. 👆🏻\n✅ Proveedor: *{$prov}*\n➡ Tipo de cambio: 1 USD = {$tc} RMB (hoy)\n\n➡ Total a depositar (antes): ~{$antes}~\n➡ Total a depositar (actualizado): *{$ahora}*\n📎 En la imagen te compartimos el detalle.\n👉 Validaremos tu depósito y realizaremos el segundo pago a tu proveedor.";
    }

    private function textoTcCuota(string $nombre, string $prov, array $detalle, PagoProveedorCambioCarga $change): string
    {
        $tc = $this->tasa((float) ($detalle['tc_nuevo'] ?? $change->tipo_cambio_confirmado));
        $antes = '$'.number_format((float) ($detalle['total_antes_dep'] ?? 0), 2, '.', ',');
        $ahora = '$'.number_format((float) $change->monto, 2, '.', ',');

        return "Hola, {$nombre} 🙋🏻‍♀️\nActualizamos el monto de tu cuota 2 con el tipo de cambio de hoy.\n✅ Proveedor: *{$prov}*\n➡ Tipo de cambio: 1 USD = {$tc} RMB (hoy)\n\n➡ Cuota 2 (antes): ~{$antes}~\n➡ Cuota 2 (actualizado): *{$ahora}*\n📎 En la imagen te compartimos el detalle.";
    }

    private function textoExacto(PagoProveedorSolicitudProveedor $provider, PagoProveedorCambioCarga $change): string
    {
        $nombre = $this->primerNombre((string) ($provider->solicitud->client_name ?? ''));
        $monto = '$'.number_format(abs((float) $change->reembolso_exacto), 2, '.', ',');
        if ((float) $change->reembolso_exacto < -0.005) {
            return "Hola, {$nombre} 🙋🏻‍♀️\n💰 Ya pagamos a tu proveedor y, con el tipo de cambio aplicado, queda una diferencia a pagar de *{$monto}*.";
        }

        return "Hola, {$nombre} 🙋🏻‍♀️\n💰 Ya pagamos a tu proveedor y, con el tipo de cambio aplicado, tu devolución es de *{$monto}*.";
    }

    private function imagen(PagoProveedorSolicitudProveedor $provider, PagoProveedorCambioCarga $change): string
    {
        $provider->loadMissing('solicitud');

        return (new PagoProveedorCambioCargaImagen())->png(
            $change,
            (string) ($provider->solicitud->client_name ?? ''),
            $this->proveedorLabel($provider)
        );
    }

    private function estadoLabel(PagoProveedorSolicitudProveedor $provider, PagoProveedorCambioCarga $row): string
    {
        if ($row->kind === PagoProveedorCambioCarga::KIND_INSTALLMENT) {
            return (int) $provider->current_installment >= 2 && (int) $provider->stage >= 2 ? 'Cobrada' : 'Por cobrar';
        }
        if ($row->resultado === PagoProveedorCambioCargaCalculo::RESULT_COLLECT) {
            return (int) $provider->stage >= 2 ? 'Depósito validado' : 'Depósito pendiente';
        }
        if ($row->reembolso_exacto !== null) {
            $provider->loadMissing('refunds');
            $open = $provider->refunds->contains(fn ($r) => $r->status === PagoProveedorReembolso::STATUS_REQUESTED);

            return $open ? 'Reembolso por aprobar' : 'Reembolso aprobado';
        }
        if ($row->resultado === PagoProveedorCambioCargaCalculo::RESULT_REFUND) {
            return 'Se confirma al pagar China';
        }

        return 'Reembolso por aprobar';
    }

    private function historyLine(PagoProveedorCambioCarga $row, array $preview): string
    {
        $sym = $row->moneda === 'RMB' ? '¥' : '$';
        $tc = $row->tipo_cambio ? ' (pago 2 a T.C. '.$this->tasa((float) $row->tipo_cambio).')' : '';

        return $sym.number_format((float) $row->valor_antes, 2, '.', ',').' → '.$sym.number_format((float) $row->valor_nuevo, 2, '.', ',').$tc.' · '.$row->motivoLabel().' · '.$row->proforma_nueva_nombre;
    }

    private function latest(PagoProveedorSolicitudProveedor $provider): ?PagoProveedorCambioCarga
    {
        if (!\Illuminate\Support\Facades\Schema::hasTable('pago_proveedor_cambios_carga')) {
            return null;
        }

        return PagoProveedorCambioCarga::query()->where('request_provider_id', $provider->id)->orderByDesc('id')->first();
    }

    private function calculator(): PagoProveedorCambioCargaCalculo
    {
        return new PagoProveedorCambioCargaCalculo($this->configuration->tariff());
    }

    private function find(int $requestId, int $providerId, bool $lock = false): PagoProveedorSolicitudProveedor
    {
        $query = PagoProveedorSolicitudProveedor::query()->with(['solicitud.proveedores', 'aplicaciones.abono', 'ejecuciones', 'refunds'])->where('request_id', $requestId);
        if ($lock) {
            $query->lockForUpdate();
        }
        $provider = $query->find($providerId);
        if (!$provider) {
            throw new PagoProveedorException('El proveedor no existe.', 404);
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

    private function extensionOf(string $name): string
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        return $ext !== '' ? $ext : 'pdf';
    }

    private function primerNombre(string $nombre): string
    {
        $nombre = trim($nombre);
        $part = preg_split('/\s+/', $nombre) ?: [];

        return $part[0] !== '' ? $part[0] : 'cliente';
    }

    private function proveedorLabel(PagoProveedorSolicitudProveedor $provider): string
    {
        $code = (string) $provider->code_supplier;
        $itemName = trim((string) $provider->getAttribute('pro'.'duct'));

        return $itemName !== '' ? $code.' | '.$itemName : $code;
    }

    private function montoMoneda(float $value, string $moneda): string
    {
        return ($moneda === 'RMB' ? '¥' : '$').number_format($value, 2, '.', ',');
    }

    private function tasa(float $rate): string
    {
        return rtrim(rtrim(number_format($rate, 4, '.', ''), '0'), '.');
    }
}
