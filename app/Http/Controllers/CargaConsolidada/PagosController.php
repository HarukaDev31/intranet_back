<?php

namespace App\Http\Controllers\CargaConsolidada;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use App\Models\CargaConsolidada\Cotizacion;
use App\Models\CargaConsolidada\Pago;
use App\Models\CargaConsolidada\PagoConcept;
use App\Models\PedidoCurso;
use App\Models\PedidoCursoPago;
use App\Models\PedidoCursoPagoConcept;
use App\Models\Entidad;
use App\Models\Pais;
use App\Models\Moneda;
use App\Models\Usuario;
use App\Models\Distrito;
use App\Models\Provincia;
use App\Models\Departamento;
use App\Models\TipoDocumentoIdentidad;
use App\Models\Campana;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use App\Traits\UsesObjectStorage;
use App\Traits\WhatsappTrait;
use App\Services\CargaConsolidada\SeguimientoConsolidadoDriveService;

class PagosController extends Controller
{
    use UsesObjectStorage;
    use WhatsappTrait;
    /**
     * @OA\Get(
     *     path="/carga-consolidada/pagos",
     *     tags={"Pagos"},
     *     summary="Obtener consolidado de pagos",
     *     description="Obtiene el consolidado de pagos de cotizaciones con filtros opcionales",
     *     operationId="getConsolidadoPagos",
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(name="search", in="query", @OA\Schema(type="string")),
     *     @OA\Parameter(name="limit", in="query", @OA\Schema(type="integer", default=100)),
     *     @OA\Parameter(name="page", in="query", @OA\Schema(type="integer", default=1)),
     *     @OA\Parameter(name="idCotizacion", in="query", @OA\Schema(type="integer")),
     *     @OA\Parameter(name="Filtro_Fe_Inicio", in="query", @OA\Schema(type="string", format="date")),
     *     @OA\Parameter(name="Filtro_Fe_Fin", in="query", @OA\Schema(type="string", format="date")),
     *     @OA\Parameter(name="campana", in="query", @OA\Schema(type="string")),
     *     @OA\Response(response=200, description="Pagos obtenidos exitosamente")
     * )
     *
     * Obtener consolidado de pagos
     */
    public function getConsolidadoPagos(Request $request)
    {
        try {
            $search = $request->get('search', '');

            $perPage = $request->get('limit', 100);
            $page = $request->get('page', 1);

            // Filtros desde query param 'filters' (JSON: estado_inspeccion, estado_pago) o params directos
            $filtersJson = $request->get('filters');
            $filters = is_string($filtersJson) ? json_decode($filtersJson, true) : $filtersJson;
            $filters = is_array($filters) ? $filters : [];
            $estadoPagoFiltro = $filters['estado_pago'] ?? $request->get('estado_pago');
            $estadoInspeccionFiltro = $filters['estado_inspeccion'] ?? null;
            $extrasServiciosSubquery = '(
                SELECT IFNULL(SUM(s.importe), 0)
                FROM contenedor_consolidado_cotizacion_delivery_servicio s
                WHERE s.id_cotizacion = contenedor_consolidado_cotizacion.id
                AND UPPER(TRIM(s.tipo_servicio)) IN (\'MONTACARGA\', \'DELIVERY\', \'SANCIONES\', \'BQ\')
            )';

            $query = Cotizacion::with(['contenedor', 'pagos.concepto'])
                ->select([
                    'contenedor_consolidado_cotizacion.*',
                    'carga_consolidada_contenedor.id as id_consolidado',
                    'carga_consolidada_contenedor.carga as carga',
                    'carga_consolidada_contenedor.f_inicio as f_inicio',
                    'carga_consolidada_contenedor.parte as contenedor_parte',
                    DB::raw('(
                        SELECT COUNT(*)
                        FROM contenedor_consolidado_cotizacion_coordinacion_pagos as ccp
                        JOIN cotizacion_coordinacion_pagos_concept as ccpc ON ccp.id_concept = ccpc.id
                        WHERE ccp.id_cotizacion = contenedor_consolidado_cotizacion.id
                        AND (ccpc.name = "LOGISTICA" OR ccpc.name = "IMPUESTOS")
                    ) AS total_pagos'),
                    DB::raw('(
                        SELECT IFNULL(SUM(ccp.monto), 0)
                        FROM contenedor_consolidado_cotizacion_coordinacion_pagos as ccp
                        JOIN cotizacion_coordinacion_pagos_concept as ccpc ON ccp.id_concept = ccpc.id
                        WHERE ccp.id_cotizacion = contenedor_consolidado_cotizacion.id
                        AND (ccpc.name = "LOGISTICA" OR ccpc.name = "IMPUESTOS")
                    ) AS total_pagos_monto'),
                    DB::raw('(
                        SELECT JSON_ARRAYAGG(
                            JSON_OBJECT(
                                "id_pago", ccp2.id,
                                "monto", ccp2.monto,
                                "concepto", ccpc2.name,
                                "status", ccp2.status,
                                "payment_date", ccp2.payment_date,
                                "voucher_url", ccp2.voucher_url,
                                "banco", ccp2.banco
                            )
                        ) FROM contenedor_consolidado_cotizacion_coordinacion_pagos as ccp2
                        LEFT JOIN cotizacion_coordinacion_pagos_concept as ccpc2 ON ccp2.id_concept = ccpc2.id
                        WHERE ccp2.id_cotizacion = contenedor_consolidado_cotizacion.id
                        AND (ccp2.id_concept = ' . PagoConcept::CONCEPT_PAGO_LOGISTICA . '
                        OR ccp2.id_concept = ' . PagoConcept::CONCEPT_PAGO_IMPUESTOS . ')
                    ) as pagos_details'),
                    DB::raw($extrasServiciosSubquery . ' as servicios_extras_monto')
                ])
                ->join('carga_consolidada_contenedor', 'carga_consolidada_contenedor.id', '=', 'contenedor_consolidado_cotizacion.id_contenedor')
                ->whereNull('contenedor_consolidado_cotizacion.id_cliente_importacion');


            //if idCotizacion is not null, then add where id_cotizacion = $idCotizacion
            if ($request->filled('idCotizacion')) {
                $query->where('contenedor_consolidado_cotizacion.id', $request->idCotizacion);
            }

            // Filtros de fecha
            if ($request->filled('Filtro_Fe_Inicio')) {
                $query->where('contenedor_consolidado_cotizacion.fecha', '>=', $request->Filtro_Fe_Inicio);
            }

            if ($request->filled('Filtro_Fe_Fin')) {
                $query->where('contenedor_consolidado_cotizacion.fecha', '<=', $request->Filtro_Fe_Fin);
            }

            // Filtros opcionales adicionales
            if ($request->filled('estado')) {
                $query->where('contenedor_consolidado_cotizacion.estado', $request->estado);
            }

            // Filtro por contenedor: se expande a todos los contenedores con la misma
            // etiqueta visible (carga + parte + año) para no ocultar filas cuando el
            // mismo número de carga existe en otra empresa.
            if ($request->filled('id_contenedor')) {
                $query->whereIn('carga_consolidada_contenedor.id', $this->idsContenedoresMismaCarga((int) $request->id_contenedor));
            } elseif ($request->filled('campana') && $request->campana != '0') {
                $query->where('carga_consolidada_contenedor.carga', $request->campana);
            }

            $query->where('contenedor_consolidado_cotizacion.estado_cotizador', 'CONFIRMADO');

            // Aplicar búsqueda (nombre, documento, teléfono, carga)
            if (!empty($search)) {
                $query->where(function ($q) use ($search) {
                    $q->where('contenedor_consolidado_cotizacion.nombre', 'like', "%{$search}%")
                      ->orWhere('contenedor_consolidado_cotizacion.documento', 'like', "%{$search}%")
                      ->orWhere('contenedor_consolidado_cotizacion.telefono', 'like', "%{$search}%")
                      ->orWhere('carga_consolidada_contenedor.carga', 'like', "%{$search}%")
                      ->orWhereRaw("CONCAT(carga_consolidada_contenedor.carga, COALESCE(carga_consolidada_contenedor.parte, '')) LIKE ?", ["%{$search}%"])
                      ->orWhereExists(function ($subQuery) use ($search) {
                          // Buscar adelantos por monto o referencia
                          $subQuery->select(DB::raw(1))
                              ->from('contenedor_consolidado_cotizacion_coordinacion_pagos')
                              ->whereRaw('contenedor_consolidado_cotizacion_coordinacion_pagos.id_cotizacion = contenedor_consolidado_cotizacion.id')
                              ->where(function ($innerQuery) use ($search) {
                                  $innerQuery->where('monto', 'like', "%{$search}%")
                                             ->orWhere('banco', 'like', "%{$search}%")
                                             ->orWhere('voucher_url', 'like', "%{$search}%");
                              });
                      });
                });
            }

            // Filtros complejos
            $query->where(function ($q) {
                // Opción 1: Tiene pagos
                $q->whereExists(function ($subQuery) {
                    $subQuery->select(DB::raw(1))
                        ->from('contenedor_consolidado_cotizacion_coordinacion_pagos')
                        ->whereRaw('contenedor_consolidado_cotizacion_coordinacion_pagos.id_cotizacion = contenedor_consolidado_cotizacion.id')
                        ->whereIn('id_concept', [PagoConcept::CONCEPT_PAGO_LOGISTICA, PagoConcept::CONCEPT_PAGO_IMPUESTOS]);
                });

                // Opción 2: estado_cliente no es null Y contenedor completado
                $q->orWhere(function ($subQ) {
                    $subQ->whereNotNull('contenedor_consolidado_cotizacion.estado_cliente')
                        ->where('carga_consolidada_contenedor.estado_china', 'COMPLETADO');
                });
            });

            // Aplicar filtro de estado_pago antes de la paginación
            if ($request->filled('estado_pago') && $request->estado_pago != '0') {
                $estadoPagoFiltro = $request->estado_pago;
                
                if ($estadoPagoFiltro === 'PENDIENTE') {
                    // Para PENDIENTE: no tiene pagos
                    $query->whereNotExists(function ($noPagosQuery) {
                        $noPagosQuery->select(DB::raw(1))
                            ->from('contenedor_consolidado_cotizacion_coordinacion_pagos')
                            ->whereRaw('contenedor_consolidado_cotizacion_coordinacion_pagos.id_cotizacion = contenedor_consolidado_cotizacion.id')
                            ->whereIn('id_concept', [PagoConcept::CONCEPT_PAGO_LOGISTICA, PagoConcept::CONCEPT_PAGO_IMPUESTOS]);
                    });
                } elseif ($estadoPagoFiltro === 'PAGADO') {
                    // Para PAGADO: tiene pagos y monto pagado = monto a pagar
                    $query->whereExists(function ($pagosQuery) {
                        $pagosQuery->select(DB::raw(1))
                            ->from('contenedor_consolidado_cotizacion_coordinacion_pagos')
                            ->whereRaw('contenedor_consolidado_cotizacion_coordinacion_pagos.id_cotizacion = contenedor_consolidado_cotizacion.id')
                            ->whereIn('id_concept', [PagoConcept::CONCEPT_PAGO_LOGISTICA, PagoConcept::CONCEPT_PAGO_IMPUESTOS]);
                    });
                    
                    // Agregar condición para que el monto pagado sea = monto a pagar
                    $query->whereRaw('(
                        SELECT IFNULL(SUM(ccp.monto), 0)
                        FROM contenedor_consolidado_cotizacion_coordinacion_pagos as ccp
                        JOIN cotizacion_coordinacion_pagos_concept as ccpc ON ccp.id_concept = ccpc.id
                        WHERE ccp.id_cotizacion = contenedor_consolidado_cotizacion.id
                        AND (ccpc.name = "LOGISTICA" OR ccpc.name = "IMPUESTOS")
                    ) = CASE 
                        WHEN (contenedor_consolidado_cotizacion.logistica_final + contenedor_consolidado_cotizacion.impuestos_final) = 0 
                        THEN contenedor_consolidado_cotizacion.monto + ' . $extrasServiciosSubquery . '
                        ELSE (contenedor_consolidado_cotizacion.logistica_final + contenedor_consolidado_cotizacion.impuestos_final + ' . $extrasServiciosSubquery . ') 
                    END');
                } elseif ($estadoPagoFiltro === 'ADELANTO') {
                    // Para ADELANTO: tiene pagos pero monto pagado < monto a pagar
                    $query->whereExists(function ($pagosQuery) {
                        $pagosQuery->select(DB::raw(1))
                            ->from('contenedor_consolidado_cotizacion_coordinacion_pagos')
                            ->whereRaw('contenedor_consolidado_cotizacion_coordinacion_pagos.id_cotizacion = contenedor_consolidado_cotizacion.id')
                            ->whereIn('id_concept', [PagoConcept::CONCEPT_PAGO_LOGISTICA, PagoConcept::CONCEPT_PAGO_IMPUESTOS]);
                    });
                    
                    // Agregar condición para que el monto pagado sea < monto a pagar
                    $query->whereRaw('(
                        SELECT IFNULL(SUM(ccp.monto), 0)
                        FROM contenedor_consolidado_cotizacion_coordinacion_pagos as ccp
                        JOIN cotizacion_coordinacion_pagos_concept as ccpc ON ccp.id_concept = ccpc.id
                        WHERE ccp.id_cotizacion = contenedor_consolidado_cotizacion.id
                        AND (ccpc.name = "LOGISTICA" OR ccpc.name = "IMPUESTOS")
                    ) < CASE 
                        WHEN (contenedor_consolidado_cotizacion.logistica_final + contenedor_consolidado_cotizacion.impuestos_final) = 0 
                        THEN contenedor_consolidado_cotizacion.monto + ' . $extrasServiciosSubquery . '
                        ELSE (contenedor_consolidado_cotizacion.logistica_final + contenedor_consolidado_cotizacion.impuestos_final + ' . $extrasServiciosSubquery . ') 
                    END');
                } elseif ($estadoPagoFiltro === 'SOBREPAGO') {
                    // Para SOBREPAGO: tiene pagos y monto pagado > monto a pagar
                    $query->whereExists(function ($pagosQuery) {
                        $pagosQuery->select(DB::raw(1))
                            ->from('contenedor_consolidado_cotizacion_coordinacion_pagos')
                            ->whereRaw('contenedor_consolidado_cotizacion_coordinacion_pagos.id_cotizacion = contenedor_consolidado_cotizacion.id')
                            ->whereIn('id_concept', [PagoConcept::CONCEPT_PAGO_LOGISTICA, PagoConcept::CONCEPT_PAGO_IMPUESTOS]);
                    });
                    
                    // Agregar condición para que el monto pagado sea > monto a pagar
                    $query->whereRaw('(
                        SELECT IFNULL(SUM(ccp.monto), 0)
                        FROM contenedor_consolidado_cotizacion_coordinacion_pagos as ccp
                        JOIN cotizacion_coordinacion_pagos_concept as ccpc ON ccp.id_concept = ccpc.id
                        WHERE ccp.id_cotizacion = contenedor_consolidado_cotizacion.id
                        AND (ccpc.name = "LOGISTICA" OR ccpc.name = "IMPUESTOS")
                    ) > CASE 
                        WHEN (contenedor_consolidado_cotizacion.logistica_final + contenedor_consolidado_cotizacion.impuestos_final) = 0 
                        THEN contenedor_consolidado_cotizacion.monto + ' . $extrasServiciosSubquery . '
                        ELSE (contenedor_consolidado_cotizacion.logistica_final + contenedor_consolidado_cotizacion.impuestos_final + ' . $extrasServiciosSubquery . ') 
                    END');
                }
            }

            // Orden: adelantos_pendientes = COUNT de pagos LOGISTICA/IMPUESTOS con status PENDIENTE.
            $sortBy = strtolower(trim((string) $request->input('sort_by', '')));
            $sortDir = strtolower(trim((string) $request->input('sort_dir', 'desc'))) === 'asc' ? 'asc' : 'desc';
            if ($sortBy === 'adelantos_pendientes') {
                $pendingCount = '(SELECT COUNT(*) FROM contenedor_consolidado_cotizacion_coordinacion_pagos ccp JOIN cotizacion_coordinacion_pagos_concept ccpc ON ccp.id_concept = ccpc.id WHERE ccp.id_cotizacion = contenedor_consolidado_cotizacion.id AND (ccpc.name = "LOGISTICA" OR ccpc.name = "IMPUESTOS") AND ccp.status = "PENDIENTE")';
                $query->orderByRaw("{$pendingCount} {$sortDir}")->orderByDesc('contenedor_consolidado_cotizacion.id');
            } else {
                $query->orderByRaw('(SELECT MAX(ccp.id) FROM contenedor_consolidado_cotizacion_coordinacion_pagos ccp JOIN cotizacion_coordinacion_pagos_concept ccpc ON ccp.id_concept = ccpc.id WHERE ccp.id_cotizacion = contenedor_consolidado_cotizacion.id AND (ccpc.name = "LOGISTICA" OR ccpc.name = "IMPUESTOS")) IS NULL ASC, (SELECT MAX(ccp.id) FROM contenedor_consolidado_cotizacion_coordinacion_pagos ccp JOIN cotizacion_coordinacion_pagos_concept ccpc ON ccp.id_concept = ccpc.id WHERE ccp.id_cotizacion = contenedor_consolidado_cotizacion.id AND (ccpc.name = "LOGISTICA" OR ccpc.name = "IMPUESTOS")) DESC, contenedor_consolidado_cotizacion.id DESC');
            }

            // Total general de todos los registros que coinciden con los filtros
            $totalGeneral = (clone $query)->sum(DB::raw('CASE WHEN (contenedor_consolidado_cotizacion.logistica_final + contenedor_consolidado_cotizacion.impuestos_final) = 0 THEN contenedor_consolidado_cotizacion.monto + ' . $extrasServiciosSubquery . ' ELSE (contenedor_consolidado_cotizacion.logistica_final + contenedor_consolidado_cotizacion.impuestos_final + ' . $extrasServiciosSubquery . ') END'));

            // Obtener datos paginados
            $cotizaciones = $query->paginate($perPage, ['*'], 'page', $page);

            $cargasDisponibles = $this->getCargasDisponibles();

            $data = [];
            $index = ($page - 1) * $perPage + 1;

            foreach ($cotizaciones->items() as $cotizacion) {
                $baseAPagar = ($cotizacion->logistica_final + $cotizacion->impuestos_final) == 0
                    ? (float) $cotizacion->monto
                    : (float) ($cotizacion->logistica_final + $cotizacion->impuestos_final);
                $extrasServicios = (float) ($cotizacion->servicios_extras_monto ?? $cotizacion->servicios_extra_final ?? 0);
                $aPagar = $baseAPagar + $extrasServicios;

                // Determinar estado de pago
                $estadoPago = $this->determinarEstadoPago($cotizacion->total_pagos, $cotizacion->total_pagos_monto, $aPagar);

                $pagosDetalle = $this->procesarPagosDetalle($cotizacion->pagos_details);

                $parte = $cotizacion->getAttribute('contenedor_parte');
                $cargaDisplay = \App\Support\CargaConsolidada\CargaLabel::format($cotizacion->carga, $cotizacion->f_inicio, $parte);
                $data[] = [
                    'id' => $cotizacion->id,
                    'id_consolidado' => $cotizacion->id_consolidado,
                    'index' => $index,
                    'fecha' => Carbon::parse($cotizacion->fecha)->format('d-m-Y'),
                    'nombre' => $cotizacion->nombre,
                    'documento' => $cotizacion->documento,
                    'telefono' => $cotizacion->telefono,
                    'tipo' => "Consolidado",
                    'carga' => $cotizacion->carga,
                    'parte' => $parte,
                    'carga_display' => '#' . $cargaDisplay,
                    'estado_pago' => $estadoPago,
                    'monto_a_pagar' => $aPagar,
                    'monto_a_pagar_formateado' => number_format($aPagar, 2, '.', ''),
                    'total_pagado' => $cotizacion->total_pagos_monto,
                    'total_pagado_formateado' => number_format($cotizacion->total_pagos_monto, 2, '.', ''),
                    'pagos_detalle' => $pagosDetalle,
                    'note_administracion' => $cotizacion->note_administracion
                ];

                $index++;
            }

            return response()->json([
                'success' => true,
                'data' => $data,
                'pagination' => [
                    'current_page' => $cotizaciones->currentPage(),
                    'last_page' => $cotizaciones->lastPage(),
                    'per_page' => $cotizaciones->perPage(),
                    'total' => $cotizaciones->total(),
                    'from' => $cotizaciones->firstItem(),
                    'to' => $cotizaciones->lastItem(),
                ],
                'cargas_disponibles' => $cargasDisponibles,
                'headers' => [
                    ['label' => 'Subtotal pagina', 'value' => '$ ' . number_format(array_sum(array_column($data, 'monto_a_pagar')), 2, '.', ','), 'icon' => 'i-heroicons-banknotes'],
                    ['label' => 'Total general', 'value' => '$ ' . number_format((float) $totalGeneral, 2, '.', ','), 'icon' => 'i-heroicons-calculator'],
                ],
            ]);
        } catch (\Exception $e) {
            Log::error('PagosController getConsolidadoPagos: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al obtener consolidado de pagos',
                'error' => $e->getMessage()
            ], 500);
        }
    }
    /**
     * @OA\Get(
     *     path="/carga-consolidada/pagos/delivery",
     *     tags={"Pagos"},
     *     summary="Obtener pagos de delivery consolidados",
     *     description="Obtiene los pagos de delivery de una cotización específica",
     *     operationId="getConsolidadoDeliveryPagos",
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(name="idCotizacion", in="query", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Pagos obtenidos exitosamente"),
     *     @OA\Response(response=422, description="Validación fallida")
     * )
     */
    public function getConsolidadoDeliveryPagos(Request $request)
    {
        $request->validate([
            'idCotizacion' => 'required|integer',
        ]);
        
    }
    /**
     * Determinar estado de pago
     */
    private function determinarEstadoPago($totalPagos, $totalPagosMonto, $aPagar)
    {
  
        if ($totalPagos == 0) {
            return 'PENDIENTE';
        } else if (round($totalPagosMonto, 2) < round($aPagar, 2)) {
            return 'ADELANTO';
        } else if (round($totalPagosMonto, 2) == round($aPagar, 2)) {
            return 'PAGADO';
        } else if (round($totalPagosMonto, 2) > round($aPagar, 2)) {
            return 'SOBREPAGO';
        }
        return 'PENDIENTE';
    }

    /**
     * Sincroniza el campo estado_cotizacion_final de una cotización a partir de los pagos (LOGISTICA / IMPUESTOS).
     * $force = true  -> fuerza actualización incluso si estado actual es 'COBRANDO'
     */
    public function syncEstadoCotizacionFromPayments($idCotizacion, $force = false)
    {
        try {
            $cot = Cotizacion::find($idCotizacion);
            if (! $cot) {
                Log::warning("syncEstadoCotizacionFromPayments: cotizacion no encontrada: {$idCotizacion}");
                return ['success' => false, 'message' => 'Cotizacion no encontrada'];
            }

            // monto a pagar: preferir logistica_final + impuestos_final, si 0 usar monto, y sumar servicios extra.
            $montoAartBase = (float) (($cot->logistica_final ?? 0) + ($cot->impuestos_final ?? 0));
            if (round($montoAartBase, 2) == 0.0) {
                $montoAartBase = (float) ($cot->monto ?? 0);
            }
            $montoAart = $montoAartBase + (float) ($cot->servicios_extra_final ?? 0);

            // Sumar pagos (todos los registros, independientemente de su status) para conceptos LOGISTICA / IMPUESTOS
            $pagosQuery = Pago::where('id_cotizacion', $idCotizacion)
                ->whereIn('id_concept', [PagoConcept::CONCEPT_PAGO_LOGISTICA, PagoConcept::CONCEPT_PAGO_IMPUESTOS]);

            $totales = $pagosQuery->selectRaw('IFNULL(SUM(monto),0) as total_pagos_monto, COUNT(*) as pagos_count')->first();
            $totalPagado = (float) ($totales->total_pagos_monto ?? 0);

            // Determinar estado base según el flujo requerido:
            // - PENDIENTE: si no existe cotizacion_final_url
            // - COTIZADO: si existe cotizacion_final_url (por defecto)
            // - PAGADO: si suma pagos == monto a pagar
            // - SOBREPAGO: si suma pagos > monto a pagar
            if (empty($cot->cotizacion_final_url)) {
                $estado = 'PENDIENTE';
            } else {
                // existe cotizacion final -> consideramos COTIZADO por defecto
                $rTotal = round($totalPagado, 2);
                $rApar = round($montoAart, 2);
                Log::info("syncEstadoCotizacionFromPayments: idCotizacion={$idCotizacion}, totalPagado={$totalPagado}, montoAart={$montoAart}, rTotal={$rTotal}");

                if ($rTotal == 0) {
                    $estado = 'COTIZADO';
                } else {
                    if ($rTotal < $rApar) {
                        // pagos parciales: mantenemos COTIZADO
                        $estado = 'COTIZADO';
                    } elseif ($rTotal == $rApar) {
                        $estado = 'PAGADO';
                    } elseif ($rTotal > $rApar) {
                        $estado = 'SOBREPAGO';
                    }
                }
            }


            // Respetar estado COBRANDO a menos que se fuerce la sincronización.
            // Nuevo comportamiento: si el estado actual es COBRANDO, no sobrescribimos
            // a menos que el nuevo estado sea PAGADO o SOBREPAGO (o se use --force).
            if (! $force && $cot->estado_cotizacion_final === 'COBRANDO') {
                if ($estado !== 'PAGADO' && $estado !== 'SOBREPAGO') {
                    Log::info("syncEstadoCotizacionFromPayments: manteniendo COBRANDO para cotizacion {$idCotizacion}");
                    // Aunque no cambie estado_cotizacion_final, el Excel URGENCIA depende de los pagos.
                    $this->queueSeguimientoExcelSyncFromPago($cot);

                    return [
                        'success' => true,
                        'skipped' => true,
                        'reason' => 'estado COBRANDO se mantiene hasta PAGADO o SOBREPAGO',
                        'current_estado' => $cot->estado_cotizacion_final
                    ];
                }
                // Si el nuevo estado es PAGADO o SOBREPAGO, permitimos actualizar (caerá en la lógica de persistencia)
            }

            $prev = $cot->estado_cotizacion_final;
            if ($prev !== $estado) {
                $cot->estado_cotizacion_final = $estado;
                $cot->timestamps = false;
                $cot->save();
                // CotizacionObserver también encola sync; reforzamos por si el observer no aplica.
                $this->queueSeguimientoExcelSyncFromPago($cot);

                return [
                    'success' => true,
                    'updated' => true,
                    'previous' => $prev,
                    'new' => $estado,
                    'total_pagado' => $totalPagado,
                    'monto_a_pagar' => $montoAart
                ];
            }

            // Pago registrado/eliminado sin cambio de estado (p. ej. parcial): igual hay que refrescar URGENCIA.
            $this->queueSeguimientoExcelSyncFromPago($cot);

            return [
                'success' => true,
                'updated' => false,
                'previous' => $prev,
                'new' => $estado,
                'total_pagado' => $totalPagado,
                'monto_a_pagar' => $montoAart
            ];
        } catch (\Exception $e) {
            Log::error("syncEstadoCotizacionFromPayments error: " . $e->getMessage());
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * El bloque CONTACTAR CON URGENCIA del Excel usa existencia de pagos (LOGÍSTICA/IMPUESTOS).
     * Los inserts van por DB::table y a menudo no cambian estado_cotizacion_final → sin observer.
     *
     * @param Cotizacion $cot
     */
    private function queueSeguimientoExcelSyncFromPago(Cotizacion $cot): void
    {
        $idContenedor = (int) ($cot->id_contenedor ?? 0);
        if ($idContenedor <= 0) {
            return;
        }

        try {
            app(SeguimientoConsolidadoDriveService::class)->queueSyncIfLinked($idContenedor);
        } catch (\Exception $e) {
            Log::warning('No se pudo encolar sync Excel seguimiento tras pago', [
                'id_cotizacion' => $cot->id,
                'id_contenedor' => $idContenedor,
                'error' => $e->getMessage(),
            ]);
        }
    }



    /**
     * Procesar detalles de pagos
     */
    private function procesarPagosDetalle($pagosDetails)
    {
        $pagos = json_decode($pagosDetails, true);
        $pagosProcesados = [];

        if ($pagos) {
            usort($pagos, function ($a, $b) {
                return (int) ($b['id_pago'] ?? 0) - (int) ($a['id_pago'] ?? 0);
            });
            foreach ($pagos as $pago) {
                $pagosProcesados[] = [
                    'id_pago' => $pago['id_pago'],
                    'monto' => $pago['monto'],
                    'monto_formateado' => number_format($pago['monto'], 2, '.', ''),
                    'concepto' => $pago['concepto'],
                    'status' => $pago['status'],
                    'payment_date' => $pago['payment_date'],
                    'banco' => $pago['banco'],
                    'voucher_url' => $this->generateImageUrl($pago['voucher_url'])
                    
                ];
            }
        }

        return $pagosProcesados;
    }
    private function generateUrl($ruta)
    {
        return $this->generateImageUrl($ruta);
    }

    private function generateImageUrl($ruta)
    {
        if (empty($ruta)) {
            return null;
        }

        $ruta = trim((string) $ruta);

        // Si ya viene absoluta, solo normalizar/escapar caracteres problemáticos (ej: # en nombre de archivo)
        if (preg_match('/^https?:\/\//i', $ruta)) {
            return $this->encodeUrlPath($ruta);
        }

        // Normalizar rutas relativas típicas del storage de Laravel
        $ruta = str_replace('\\', '/', $ruta);
        $ruta = ltrim($ruta, '/');

        if (strpos($ruta, 'public/') === 0) {
            $ruta = substr($ruta, 7); // remove "public/"
        }
        if (strpos($ruta, 'storage/') === 0) {
            $ruta = substr($ruta, 8); // remove "storage/"
        }

        $url = $this->objectStorage()->url($ruta);
        if ($url === null || $url === '') {
            return null;
        }

        return $this->encodeUrlPath($url);
    }

    /**
     * Codifica de forma segura el path de una URL para soportar caracteres especiales
     * como "#" dentro de nombres de archivo.
     */
    private function encodeUrlPath(?string $url): ?string
    {
        if ($url === null || trim($url) === '') {
            return null;
        }
        $parts = parse_url($url);
        if ($parts === false) {
            return str_replace('#', '%23', $url);
        }

        $scheme = $parts['scheme'] ?? null;
        $host = $parts['host'] ?? null;
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        $user = $parts['user'] ?? null;
        $pass = $parts['pass'] ?? null;
        $auth = $user !== null ? $user . ($pass !== null ? ':' . $pass : '') . '@' : '';

        $path = $parts['path'] ?? '';
        $segments = array_map(
            static fn($segment) => rawurlencode(rawurldecode($segment)),
            explode('/', $path)
        );
        $encodedPath = implode('/', $segments);

        // Cuando el archivo contiene "#" sin codificar, parse_url lo coloca como fragment.
        // Lo reinyectamos al path codificado para que el recurso sea accesible.
        if (isset($parts['fragment']) && $parts['fragment'] !== '') {
            $encodedPath .= '%23' . rawurlencode(rawurldecode($parts['fragment']));
        }

        $query = isset($parts['query']) ? '?' . $parts['query'] : '';

        if ($scheme && $host) {
            return $scheme . '://' . $auth . $host . $port . $encodedPath . $query;
        }

        return $encodedPath . $query;
    }
    /**
     * Obtener campañas disponibles
     */
    private function getCampanasDisponibles()
    {

        // Obtener campañas y devolver nombre + año generado desde Fe_Inicio (Mes Año)
        $meses_es = [
            1 => 'Enero',
            2 => 'Febrero',
            3 => 'Marzo',
            4 => 'Abril',
            5 => 'Mayo',
            6 => 'Junio',
            7 => 'Julio',
            8 => 'Agosto',
            9 => 'Septiembre',
            10 => 'Octubre',
            11 => 'Noviembre',
            12 => 'Diciembre'
        ];

        //crear consulta donde se obtengan todas las campañas disponibles de la consulta que no tenga Fe_Borrado
        return Campana::select('ID_Campana', 'Fe_Inicio', 'Fe_Fin')->whereNull('Fe_Borrado')->get()->map(function ($c) use ($meses_es) {
            $date = $c->Fe_Inicio ?? $c->Fe_Fin;
            if ($date) {
                try {
                    $dt = Carbon::parse($date);
                    $mes = (int) $dt->format('n');
                    $anio = $dt->format('Y');
                    $nombre = ($meses_es[$mes] ?? 'Mes') . ' ' . $anio;
                } catch (\Exception $e) {
                    $nombre = "Campaña " . $c->ID_Campana;
                    Log::error('Error al parsear fecha de campaña: ' . $e->getMessage());
                }
            } else {
                $nombre = "Campaña " . $c->ID_Campana;
            }

            return [
                'id' => $c->ID_Campana,
                'nombre' => $nombre
            ];
        })->values();
    }

    /**
     * Obtener cargas disponibles de la empresa (organización) del usuario del JWT.
     */
    private function getCargasDisponibles()
    {
        try {
            $query = DB::table('carga_consolidada_contenedor as cc')
                ->select('cc.id', 'cc.carga', 'cc.f_inicio', 'cc.parte')
                ->where('cc.empresa', '!=', '1')
                // Solo consolidados que realmente aparecen en la tabla.
                ->whereExists(function ($q) {
                    $q->select(DB::raw(1))
                        ->from('contenedor_consolidado_cotizacion as cot')
                        ->whereColumn('cot.id_contenedor', 'cc.id')
                        ->whereNull('cot.deleted_at')
                        ->whereNull('cot.id_cliente_importacion')
                        ->where('cot.estado_cotizador', 'CONFIRMADO');
                })
                ->orderByRaw('COALESCE(YEAR(cc.f_inicio), 2025) ASC, CAST(cc.carga AS UNSIGNED) ASC, cc.parte ASC');

            $this->aplicarOrganizacionesUsuario($query, 'cc.organizacion_id');

            $cargas = $query->get();

            // Una sola opción por etiqueta visible (#2-2026, #19A-2026, ...).
            $opciones = [];
            foreach ($cargas as $c) {
                $label = '#' . \App\Support\CargaConsolidada\CargaLabel::format($c->carga, $c->f_inicio, $c->parte ?? null);
                if (isset($opciones[$label])) {
                    continue;
                }
                $opciones[$label] = [
                    'value' => (string) $c->id,
                    'label' => $label,
                ];
            }

            return array_values($opciones);
        } catch (\Exception $e) {
            Log::error('Error en getCargasDisponibles: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Ids de contenedores que comparten la misma etiqueta visible de carga
     * (número + parte + año). El filtro por id se expande con esto para que
     * "#2-2026" devuelva el consolidado completo aunque el número se repita
     * entre empresas.
     *
     * @return array<int, int>
     */
    private function idsContenedoresMismaCarga(int $id)
    {
        $refQuery = DB::table('carga_consolidada_contenedor')->where('id', $id);
        $this->aplicarOrganizacionesUsuario($refQuery, 'organizacion_id');

        $ref = $refQuery->first(['carga', 'parte', 'f_inicio']);

        if (!$ref) {
            return [];
        }

        $parte = trim((string) $ref->parte);
        $anio = !empty($ref->f_inicio) ? (int) date('Y', strtotime((string) $ref->f_inicio)) : (int) date('Y');

        $grupo = DB::table('carga_consolidada_contenedor')->where('carga', $ref->carga);
        $this->aplicarOrganizacionesUsuario($grupo, 'organizacion_id');

        return $grupo
            ->where(function ($q) use ($parte) {
                if ($parte === '') {
                    $q->whereNull('parte')->orWhere('parte', '');
                } else {
                    $q->where('parte', $parte);
                }
            })
            ->whereRaw('COALESCE(YEAR(f_inicio), ?) = ?', [$anio, $anio])
            ->pluck('id')
            ->map(fn ($v) => (int) $v)
            ->all();
    }

    /**
     * Restringe una consulta a las organizaciones del usuario autenticado (JWT).
     * Misma regla que OrganizacionScope; las queries con DB::table() no lo aplican solas.
     *
     * @param  \Illuminate\Database\Query\Builder  $query
     * @return \Illuminate\Database\Query\Builder
     */
    private function aplicarOrganizacionesUsuario($query, string $columna)
    {
        $usuario = Auth::guard('api')->user();

        if ($usuario instanceof Usuario) {
            $query->whereIn($columna, $usuario->organizacionesPermitidas());
        }

        return $query;
    }

    /**
     * Obtener pagos de coordinación
     */
    private function getPagosCoordination($idCotizacion)
    {
        try {
            $pagos = Pago::with('concepto')
                ->where('id_cotizacion', $idCotizacion)
                ->whereIn('id_concept', [PagoConcept::CONCEPT_PAGO_LOGISTICA, PagoConcept::CONCEPT_PAGO_IMPUESTOS])
                ->orderBy('id', 'desc')
                ->get();
            foreach ($pagos as $pago) {
                $pago->voucher_url = $this->generateImageUrl($pago->voucher_url);
            }
            return $pagos;
        } catch (\Exception $e) {
            Log::error('Error en getPagosCoordination: ' . $e->getMessage());
            return [
                'status' => "error",
                'message' => 'Error al obtener los pagos: ' . $e->getMessage()
            ];
        }
    }
    private function getPagosCoordinationDelivery($idCotizacion)
    {
        try {
            $pagos = Pago::with('concepto')
                ->where('id_cotizacion', $idCotizacion)
                ->whereIn('id_concept', [PagoConcept::CONCEPT_PAGO_DELIVERY])
                ->orderBy('id', 'desc')
                ->get();
            foreach ($pagos as $pago) {
                $pago->voucher_url = $this->generateImageUrl($pago->voucher_url);
            }
            return $pagos;
        } catch (\Exception $e) {
            Log::error('Error en getPagosCoordinationDelivery: ' . $e->getMessage());
            return [
                'status' => "error",
                'message' => 'Error al obtener los pagos: ' . $e->getMessage()
            ];
        }
    }
    /**
     * @OA\Put(
     *     path="/carga-consolidada/pagos/coordinacion/{idPago}",
     *     tags={"Pagos"},
     *     summary="Actualizar pago de coordinación",
     *     description="Actualiza un pago de coordinación específico",
     *     operationId="actualizarPagoCoordinacion",
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(
     *         name="idPago",
     *         in="path",
     *         required=true,
     *         @OA\Schema(type="integer")
     *     ),
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             required={"status"},
     *             @OA\Property(property="status", type="string"),
     *             @OA\Property(property="monto", type="number"),
     *             @OA\Property(property="payment_date", type="string", format="date")
     *         )
     *     ),
     *     @OA\Response(response=200, description="Pago actualizado exitosamente"),
     *     @OA\Response(response=404, description="Pago no encontrado"),
     *     @OA\Response(response=500, description="Error interno")
     * )
     */
    public function actualizarPagoCoordinacion(Request $request, $idPago)
    {
        $request->validate([
            'status' => 'required|string',
            'monto' => 'nullable|numeric',
            'payment_date' => 'nullable|date',
        ]);

        try {
            DB::beginTransaction();

            $pago = Pago::find($idPago);
            if (! $pago) {
                return response()->json(['success' => false, 'message' => 'Pago no encontrado'], 404);
            }

            // Guardar cambios permitidos
            $pago->status = $request->input('status');
            if ($request->filled('monto')) {
                $pago->monto = $request->input('monto');
            }
            if ($request->filled('payment_date')) {
                $pago->payment_date = $request->input('payment_date');
            }
            $pago->timestamps = false;
            $pago->save();

            // Recalcular totales para la cotización asociada (solo conceptos LOGISTICA / IMPUESTOS)
            $cotizacionId = $pago->id_cotizacion;
            $totales = Pago::where('id_cotizacion', $cotizacionId)
                ->whereIn('id_concept', [PagoConcept::CONCEPT_PAGO_LOGISTICA, PagoConcept::CONCEPT_PAGO_IMPUESTOS])
                ->selectRaw('COUNT(*) as pagos_count, IFNULL(SUM(monto),0) as total_pagos_monto')
                ->first();

            DB::commit();
            try {
                // find() queda tipado como Pago|Collection; la columna no se lee como propiedad.
                $conceptoId = (int) data_get($pago, 'id_concept');
                $keys = $conceptoId === PagoConcept::CONCEPT_PAGO_DELIVERY
                    ? ['delivery']
                    : ['consolidado'];
                \App\Services\Verificacion\VerificacionContadoresBroadcaster::emit($keys);
            } catch (\Exception $e) {
                Log::warning('No se pudo emitir contadores de verificación tras actualizar pago: ' . $e->getMessage());
            }
            // Después de commit, sincronizar el estado de la cotización asociado
            try {
                $this->syncEstadoCotizacionFromPayments($cotizacionId, false);
            } catch (\Exception $e) {
                Log::error('Error sincronizando estado cotizacion tras actualizar pago: ' . $e->getMessage());
            }

            try {
                app(\App\Services\CargaConsolidada\PromoteInspeccionadoToReservadoService::class)
                    ->promoteIfEligible((int) $cotizacionId);
            } catch (\Exception $e) {
                Log::error('Error promoviendo INSPECCIONADO→RESERVADO (calculadora inicial) tras actualizar pago coordinación: ' . $e->getMessage());
            }

            // Enviar WhatsApp al cliente si el pago fue CONFIRMADO
            if ($request->input('status') === 'CONFIRMADO') {
                try {
                    $pago->load('concepto', 'cotizacion.contenedor');
                    $cotizacion = $pago->cotizacion;
                    $conceptoName = $pago->concepto ? $pago->concepto->name : 'Pago';
                    $montoFormateado = number_format((float) $pago->monto, 2, '.', ',');
                    $esDelivery = $conceptoName === 'DELIVERY';
                    $moneda = $esDelivery ? 'S/' : '$';
                    $telefono = $cotizacion ? preg_replace('/\s+/', '', $cotizacion->telefono) . '@c.us' : '';
                    $nombre = $cotizacion ? $cotizacion->nombre : '';

                    $message = "Hola {$nombre}, somos del area de contabilidad de Pro Business.\n";
                    $message .= "Le informamos que su pago ha sido registrado exitosamente:\n";
                    $message .= "Monto: {$moneda} {$montoFormateado}\n";
                    $message .= "Servicio: {$conceptoName}";
                    if (!$esDelivery && $cotizacion && $cotizacion->contenedor) {
                        $message .= "\nConsolidado: #{$cotizacion->contenedor->carga}";
                    }

                   
                } catch (\Exception $e) {
                    Log::error('Error enviando WhatsApp confirmacion pago: ' . $e->getMessage());
                }
            }

            return response()->json([
                'success' => true,
                'message' => 'Pago actualizado correctamente',
                'pago' => $pago,
                'totales_cotizacion' => [
                    'pagos_count' => (int) ($totales->pagos_count ?? 0),
                    'total_pagos_monto' => (float) ($totales->total_pagos_monto ?? 0),
                ],
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error("Error actualizarPagoCoordinacion: " . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al actualizar el pago: ' . $e->getMessage()
            ], 500);
        }
    }
    /**
     * @OA\Put(
     *     path="/carga-consolidada/pagos/nota/{idCotizacion}",
     *     tags={"Pagos"},
     *     summary="Actualizar nota de cotización consolidado",
     *     description="Actualiza la nota de administración de una cotización",
     *     operationId="updateNotaConsolidado",
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(
     *         name="idCotizacion",
     *         in="path",
     *         required=true,
     *         @OA\Schema(type="integer")
     *     ),
     *     @OA\RequestBody(
     *         @OA\JsonContent(
     *             @OA\Property(property="note_administracion", type="string", maxLength=255)
     *         )
     *     ),
     *     @OA\Response(response=200, description="Nota actualizada exitosamente"),
     *     @OA\Response(response=404, description="Cotización no encontrada")
     * )
     *
     * Actualizar la nota de administración de una cotización
     */
    public function updateNotaConsolidado(Request $request, $idCotizacion)
    {
        $request->validate([
            'note_administracion' => 'nullable|string|max:255',
        ]);

        try {
            $cotizacion = Cotizacion::find($idCotizacion);
            if (!$cotizacion) {
                return response()->json(['success' => false, 'message' => 'Cotización no encontrada'], 404);
            }

            $cotizacion->note_administracion = $request->input('note_administracion');
            $cotizacion->save();

            return response()->json(['success' => true, 'message' => 'Nota de administración actualizada correctamente']);
        } catch (\Exception $e) {
            Log::error("Error actualizarNotaAdministracion: " . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Error al actualizar la nota de administración: ' . $e->getMessage()], 500);
        }
    }

    /**
     * @OA\Get(
     *     path="/carga-consolidada/pagos/{idCotizacion}/detalles",
     *     tags={"Pagos"},
     *     summary="Obtener detalles de pagos consolidados",
     *     description="Obtiene los detalles de los pagos de una cotización",
     *     operationId="getDetailsPagosConsolidado",
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(
     *         name="idCotizacion",
     *         in="path",
     *         required=true,
     *         @OA\Schema(type="integer")
     *     ),
     *     @OA\Response(response=200, description="Detalles obtenidos exitosamente"),
     *     @OA\Response(response=500, description="Error interno")
     * )
     *
     * Obtener detalles de pagos consolidados
     */
    public function getDetailsPagosConsolidado($idCotizacion)
    {
        try {
            $details = $this->getPagosCoordination($idCotizacion);

            $cotizacion = Cotizacion::select('note_administracion', 'nombre', 'cotizacion_file_url', 'cotizacion_final_url', 'monto', 'logistica_final', 'impuestos_final', 'servicios_extra_final')
                ->where('id', $idCotizacion)
                ->first();

            // Calcular monto a pagar usando la misma lógica del método principal
            $baseAPagar = ($cotizacion->logistica_final + $cotizacion->impuestos_final) == 0
                ? (float) $cotizacion->monto
                : (float) ($cotizacion->logistica_final + $cotizacion->impuestos_final);
            $aPagar = $baseAPagar + (float) ($cotizacion->servicios_extra_final ?? 0);

            // Calcular total pagado sumando todos los pagos
            $totalPagado = $details->sum('monto');
            return response()->json([
                'success' => true,
                'data' => $details,
                'nota' => $cotizacion->note_administracion ?? '',
                'cliente' => $cotizacion->nombre ?? '',
                'cotizacion_inicial_url' => $this->generateUrl($cotizacion->cotizacion_file_url ?? ''),
                'cotizacion_final_url' => $this->generateUrl($cotizacion->cotizacion_final_url ?? ''),
                'total_a_pagar' => $aPagar,
                'total_a_pagar_formateado' => number_format($aPagar, 2, '.', ''),
                'total_pagado' => $totalPagado,
                'total_pagado_formateado' => number_format($totalPagado, 2, '.', '')
            ]);
        } catch (\Exception $e) {
            Log::error('Error en getDetailsPagosConsolidado: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al obtener los detalles de los pagos consolidados: ' . $e->getMessage()
            ], 500);
        }
    }
    /**
     * @OA\Get(
     *     path="/carga-consolidada/pagos/{idCotizacion}/detalles-delivery",
     *     tags={"Pagos"},
     *     summary="Obtener detalles de pagos de delivery consolidados",
     *     description="Obtiene los detalles de los pagos de delivery de una cotización",
     *     operationId="getDetailsPagosConsolidadoDelivery",
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(
     *         name="idCotizacion",
     *         in="path",
     *         required=true,
     *         @OA\Schema(type="integer")
     *     ),
     *     @OA\Response(response=200, description="Detalles obtenidos exitosamente"),
     *     @OA\Response(response=500, description="Error interno")
     * )
     */
    public function getDetailsPagosConsolidadoDelivery($idCotizacion)
    {
        try {
            $details = $this->getPagosCoordinationDelivery($idCotizacion);

            $cotizacion = Cotizacion::select('note_administracion','total_pago_delivery', 'nombre', 'cotizacion_file_url', 'cotizacion_final_url', 'monto', 'logistica_final', 'impuestos_final')
                ->where('id', $idCotizacion)
                ->first();

            // Calcular monto a pagar usando la misma lógica del método principal
            $aPagar = ($cotizacion->total_pago_delivery);

            // Calcular total pagado sumando todos los pagos
            $totalPagado = $details->sum('monto');

            return response()->json([
                'success' => true,
                'data' => $details,
                'nota' => $cotizacion->note_administracion ?? '',
                'cliente' => $cotizacion->nombre ?? '',
                'cotizacion_inicial_url' => $this->generateUrl($cotizacion->cotizacion_file_url ?? ''),
                'cotizacion_final_url' => $this->generateUrl($cotizacion->cotizacion_final_url ?? ''),
                'total_a_pagar' => $aPagar,
                'total_a_pagar_formateado' => number_format($aPagar, 2, '.', ''),
                'total_pagado' => $totalPagado,
                'total_pagado_formateado' => number_format($totalPagado, 2, '.', '')
            ]);
        } catch (\Exception $e) {
            Log::error('Error en getDetailsPagosConsolidado: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al obtener los detalles de los pagos consolidados: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * @OA\Get(
     *     path="/carga-consolidada/pagos/cursos",
     *     tags={"Pagos"},
     *     summary="Obtener pagos de cursos",
     *     description="Obtiene los pagos de cursos con filtros opcionales",
     *     operationId="getCursosPagos",
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(name="search", in="query", @OA\Schema(type="string")),
     *     @OA\Parameter(name="limit", in="query", @OA\Schema(type="integer", default=10)),
     *     @OA\Parameter(name="page", in="query", @OA\Schema(type="integer", default=1)),
     *     @OA\Parameter(name="idPedido", in="query", @OA\Schema(type="integer")),
     *     @OA\Parameter(name="Filtro_Fe_Inicio", in="query", @OA\Schema(type="string", format="date")),
     *     @OA\Parameter(name="Filtro_Fe_Fin", in="query", @OA\Schema(type="string", format="date")),
     *     @OA\Parameter(name="campana", in="query", @OA\Schema(type="string")),
     *     @OA\Parameter(name="estado_pago", in="query", @OA\Schema(type="string")),
     *     @OA\Response(response=200, description="Pagos de cursos obtenidos exitosamente"),
     *     @OA\Response(response=500, description="Error interno")
     * )
     *
     * Obtener pagos de cursos
     */
    public function getCursosPagos(Request $request)
    {
        try {
            $search = $request->get('search', '');
            $perPage = $request->get('limit', 10);
            $page = $request->get('page', 1);

            $query = PedidoCurso::with(['entidad', 'pais', 'moneda', 'usuario'])
                ->select([
                    'pedido_curso.*',
                    'entidad.Fe_Nacimiento',
                    'entidad.Nu_Como_Entero_Empresa',
                    'entidad.No_Otros_Como_Entero_Empresa',
                    'distrito.No_Distrito',
                    'provincia.No_Provincia',
                    'departamento.No_Departamento',
                    'tipo_documento_identidad.No_Tipo_Documento_Identidad_Breve',
                    'pais.No_Pais',
                    'entidad.Nu_Tipo_Sexo',
                    'entidad.No_Entidad',
                    'entidad.Nu_Documento_Identidad',
                    'entidad.Nu_Celular_Entidad',
                    'entidad.Txt_Email_Entidad',
                    'entidad.Nu_Edad',
                    'moneda.No_Signo',
                    'usuario.ID_Usuario',
                    'usuario.No_Usuario',
                    'usuario.No_Password',
                    DB::raw('(
                        SELECT COUNT(*)
                        FROM pedido_curso_pagos as cccp
                        JOIN pedido_curso_pagos_concept ccp ON cccp.id_concept = ccp.id
                        WHERE cccp.id_pedido_curso = pedido_curso.ID_Pedido_Curso
                        AND (ccp.name = "ADELANTO")
                    ) AS pagos_count'),
                    DB::raw('(
                        SELECT IFNULL(SUM(cccp.monto), 0)
                        FROM pedido_curso_pagos as cccp
                        JOIN pedido_curso_pagos_concept ccp ON cccp.id_concept = ccp.id
                        WHERE cccp.id_pedido_curso = pedido_curso.ID_Pedido_Curso
                        AND (ccp.name = "ADELANTO")
                    ) AS total_pagos'),
                    DB::raw('(SELECT JSON_ARRAYAGG(
                        JSON_OBJECT(
                            "id_pago", cccp2.id,
                            "monto", cccp2.monto,
                            "status", cccp2.status,
                            "payment_date", cccp2.payment_date,
                            "voucher_url", cccp2.voucher_url,
                            "banco", cccp2.banco
                        )   
                    ) FROM pedido_curso_pagos as cccp2
                    WHERE cccp2.id_pedido_curso = pedido_curso.ID_Pedido_Curso 
                    AND cccp2.id_concept = ' . PedidoCursoPagoConcept::CONCEPT_PAGO_ADELANTO_CURSO . '   
                    ) as pagos_details')
                ])
                ->join('pais', 'pais.ID_Pais', '=', 'pedido_curso.ID_Pais')
                ->leftJoin('entidad', 'entidad.ID_Entidad', '=', 'pedido_curso.ID_Entidad')
                ->leftJoin('tipo_documento_identidad', 'tipo_documento_identidad.ID_Tipo_Documento_Identidad', '=', 'entidad.ID_Tipo_Documento_Identidad')
                ->leftJoin('moneda', 'moneda.ID_Moneda', '=', 'pedido_curso.ID_Moneda')
                ->leftJoin('usuario', 'usuario.ID_Entidad', '=', 'entidad.ID_Entidad')
                ->leftJoin('distrito', 'distrito.ID_Distrito', '=', 'entidad.ID_Distrito')
                ->leftJoin('provincia', 'provincia.ID_Provincia', '=', 'entidad.ID_Provincia')
                ->leftJoin('departamento', 'departamento.ID_Departamento', '=', 'entidad.ID_Departamento');

            // Filtro por empresa del usuario autenticado

            // Filtro para cursos que tienen pagos de adelanto
            $query->whereExists(function ($subQuery) {
                $subQuery->select(DB::raw(1))
                    ->from('pedido_curso_pagos')
                    ->whereRaw('pedido_curso_pagos.id_pedido_curso = pedido_curso.ID_Pedido_Curso')
                    ->where('id_concept', PedidoCursoPagoConcept::CONCEPT_PAGO_ADELANTO_CURSO);
            });

            //filtrar por busqueda
            if ($search) {
                $query->where(function ($q) use ($search) {
                    $q->where('entidad.No_Entidad', 'LIKE', "%{$search}%")
                      ->orWhere('entidad.Nu_Documento_Identidad', 'LIKE', "%{$search}%")
                      ->orWhere('entidad.Nu_Celular_Entidad', 'LIKE', "%{$search}%")
                      ->orWhere('pedido_curso.ID_Campana', 'LIKE', "%{$search}%")
                      ->orWhereExists(function ($subQuery) use ($search) {
                          // Buscar adelantos por monto o referencia
                          $subQuery->select(DB::raw(1))
                              ->from('pedido_curso_pagos')
                              ->whereRaw('pedido_curso_pagos.id_pedido_curso = pedido_curso.ID_Pedido_Curso')
                              ->where(function ($innerQuery) use ($search) {
                                  $innerQuery->where('monto', 'like', "%{$search}%")
                                             ->orWhere('banco', 'like', "%{$search}%")
                                             ->orWhere('voucher_url', 'like', "%{$search}%");
                              })
                              ->where('id_concept', PedidoCursoPagoConcept::CONCEPT_PAGO_ADELANTO_CURSO);
                      });
                });
            }
            //if idPedido is not null, then add where id_pedido = $idPedido
            if ($request->filled('idPedido')) {
                $query->where('pedido_curso.ID_Pedido_Curso', $request->idPedido);
            }
            // Filtros de fecha
            if ($request->filled('Filtro_Fe_Inicio')) {
                $query->where('pedido_curso.Fe_Emision', '>=', $request->Filtro_Fe_Inicio);
            }

            if ($request->filled('Filtro_Fe_Fin')) {
                $query->where('pedido_curso.Fe_Emision', '<=', $request->Filtro_Fe_Fin);
            }

            // Filtro por campaña
            if ($request->filled('campana') && $request->campana != '0') {
                $query->where('pedido_curso.ID_Campana', $request->campana);
            }

            // Aplicar filtro de estado_pago antes de la paginación
            if ($request->filled('estado_pago') && $request->estado_pago != '0') {
                $estadoPagoFiltro = $request->estado_pago;
                
                if ($estadoPagoFiltro === 'PENDIENTE') {
                    // Para PENDIENTE: no tiene pagos
                    $query->whereNotExists(function ($noPagosQuery) {
                        $noPagosQuery->select(DB::raw(1))
                            ->from('pedido_curso_pagos')
                            ->whereRaw('pedido_curso_pagos.id_pedido_curso = pedido_curso.ID_Pedido_Curso')
                            ->where('id_concept', PedidoCursoPagoConcept::CONCEPT_PAGO_ADELANTO_CURSO);
                    });
                } elseif ($estadoPagoFiltro === 'PAGADO') {
                    // Para PAGADO: tiene pagos y monto pagado = monto a pagar
                    $query->whereExists(function ($pagosQuery) {
                        $pagosQuery->select(DB::raw(1))
                            ->from('pedido_curso_pagos')
                            ->whereRaw('pedido_curso_pagos.id_pedido_curso = pedido_curso.ID_Pedido_Curso')
                            ->where('id_concept', PedidoCursoPagoConcept::CONCEPT_PAGO_ADELANTO_CURSO);
                    });
                    
                    // Agregar condición para que el monto pagado sea = monto a pagar
                    $query->whereRaw('(
                        SELECT IFNULL(SUM(cccp.monto), 0)
                        FROM pedido_curso_pagos as cccp
                        JOIN pedido_curso_pagos_concept ccp ON cccp.id_concept = ccp.id
                        WHERE cccp.id_pedido_curso = pedido_curso.ID_Pedido_Curso
                        AND (ccp.name = "ADELANTO")
                    ) = CASE 
                        WHEN (pedido_curso.logistica_final + pedido_curso.impuestos_final) = 0 
                        THEN pedido_curso.Ss_Total 
                        ELSE (pedido_curso.logistica_final + pedido_curso.impuestos_final) 
                    END');
                } elseif ($estadoPagoFiltro === 'ADELANTO') {
                    // Para ADELANTO: tiene pagos pero monto pagado < monto a pagar
                    $query->whereExists(function ($pagosQuery) {
                        $pagosQuery->select(DB::raw(1))
                            ->from('pedido_curso_pagos')
                            ->whereRaw('pedido_curso_pagos.id_pedido_curso = pedido_curso.ID_Pedido_Curso')
                            ->where('id_concept', PedidoCursoPagoConcept::CONCEPT_PAGO_ADELANTO_CURSO);
                    });
                    
                    // Agregar condición para que el monto pagado sea < monto a pagar
                    $query->whereRaw('(
                        SELECT IFNULL(SUM(cccp.monto), 0)
                        FROM pedido_curso_pagos as cccp
                        JOIN pedido_curso_pagos_concept ccp ON cccp.id_concept = ccp.id
                        WHERE cccp.id_pedido_curso = pedido_curso.ID_Pedido_Curso
                        AND (ccp.name = "ADELANTO")
                    ) < CASE 
                        WHEN (pedido_curso.logistica_final + pedido_curso.impuestos_final) = 0 
                        THEN pedido_curso.Ss_Total 
                        ELSE (pedido_curso.logistica_final + pedido_curso.impuestos_final) 
                    END');
                } elseif ($estadoPagoFiltro === 'SOBREPAGO') {
                    // Para SOBREPAGO: tiene pagos y monto pagado > monto a pagar
                    $query->whereExists(function ($pagosQuery) {
                        $pagosQuery->select(DB::raw(1))
                            ->from('pedido_curso_pagos')
                            ->whereRaw('pedido_curso_pagos.id_pedido_curso = pedido_curso.ID_Pedido_Curso')
                            ->where('id_concept', PedidoCursoPagoConcept::CONCEPT_PAGO_ADELANTO_CURSO);
                    });
                    
                    // Agregar condición para que el monto pagado sea > monto a pagar
                    $query->whereRaw('(
                        SELECT IFNULL(SUM(cccp.monto), 0)
                        FROM pedido_curso_pagos as cccp
                        JOIN pedido_curso_pagos_concept ccp ON cccp.id_concept = ccp.id
                        WHERE cccp.id_pedido_curso = pedido_curso.ID_Pedido_Curso
                        AND (ccp.name = "ADELANTO")
                    ) > CASE 
                        WHEN (pedido_curso.logistica_final + pedido_curso.impuestos_final) = 0 
                        THEN pedido_curso.Ss_Total 
                        ELSE (pedido_curso.logistica_final + pedido_curso.impuestos_final) 
                    END');
                }
            }

            // Orden: adelantos_pendientes = COUNT de pagos ADELANTO con status PENDIENTE.
            $sortBy = strtolower(trim((string) $request->input('sort_by', '')));
            $sortDir = strtolower(trim((string) $request->input('sort_dir', 'desc'))) === 'asc' ? 'asc' : 'desc';
            $adelantoConceptId = PedidoCursoPagoConcept::CONCEPT_PAGO_ADELANTO_CURSO;
            if ($sortBy === 'adelantos_pendientes') {
                $pendingCount = "(SELECT COUNT(*) FROM pedido_curso_pagos cccp WHERE cccp.id_pedido_curso = pedido_curso.ID_Pedido_Curso AND cccp.id_concept = {$adelantoConceptId} AND cccp.status = 'PENDIENTE')";
                $query->orderByRaw("{$pendingCount} {$sortDir}")->orderByDesc('pedido_curso.ID_Pedido_Curso');
            } else {
                $query->orderByRaw("(SELECT MAX(cccp.id) FROM pedido_curso_pagos cccp WHERE cccp.id_pedido_curso = pedido_curso.ID_Pedido_Curso AND cccp.id_concept = {$adelantoConceptId}) IS NULL ASC, (SELECT MAX(cccp.id) FROM pedido_curso_pagos cccp WHERE cccp.id_pedido_curso = pedido_curso.ID_Pedido_Curso AND cccp.id_concept = {$adelantoConceptId}) DESC, pedido_curso.ID_Pedido_Curso DESC");
            }

            // Total general de todos los registros que coinciden con los filtros
            $totalGeneral = (clone $query)->sum(DB::raw('pedido_curso.Ss_Total'));

            // Obtener datos paginados
            $cursos = $query->paginate($perPage, ['*'], 'page', $page);

            // Obtener campañas disponibles
            $campanasDisponibles = $this->getCampanasDisponibles();

            $data = [];
            $index = ($page - 1) * $perPage + 1;

            foreach ($cursos->items() as $curso) {
                $logistica = (float) ($curso->logistica_final ?? 0);
                $impuestos = (float) ($curso->impuestos_final ?? 0);
                $aPagar = ($logistica + $impuestos) == 0.0
                    ? (float) ($curso->Ss_Total ?? 0)
                    : ($logistica + $impuestos);
                $totalPagado = (float) ($curso->total_pagos ?? 0);

                // Determinar estado de pago
                $estadoPago = $this->determinarEstadoPago((int) ($curso->pagos_count ?? 0), $totalPagado, $aPagar);

                $pagosDetalle = $this->procesarPagosDetalleCurso($curso->pagos_details);

                $fechaRegistro = null;
                if (!empty($curso->Fe_Registro)) {
                    try {
                        $fechaRegistro = Carbon::parse($curso->Fe_Registro)->format('d-m-Y');
                    } catch (\Throwable $e) {
                        $fechaRegistro = null;
                    }
                }

                $data[] = [
                    'id' => $curso->ID_Pedido_Curso,
                    'index' => $index,
                    'fecha_registro' => $fechaRegistro,
                    'nombre' => $curso->No_Entidad,
                    'telefono' => $curso->Nu_Celular_Entidad,
                    'tipo' => "Curso",
                    'campana' => $this->obtenerNombreCampana($curso->ID_Campana),
                    'estado_pago' => $estadoPago,

                    'monto_a_pagar' => $aPagar,
                    'monto_a_pagar_formateado' => number_format($aPagar, 2, '.', ''),
                    'total_pagado' => $totalPagado,
                    'total_pagado_formateado' => number_format($totalPagado, 2, '.', ''),
                    'pagos_detalle' => $pagosDetalle,
                    'note_administracion' => $curso->note_administracion
                ];

                $index++;
            }

            return response()->json([
                'success' => true,
                'data' => $data,
                'pagination' => [
                    'current_page' => $cursos->currentPage(),
                    'last_page' => $cursos->lastPage(),
                    'per_page' => $cursos->perPage(),
                    'total' => $cursos->total(),
                    'from' => $cursos->firstItem(),
                    'to' => $cursos->lastItem(),
                ],
                'campanas_disponibles' => $campanasDisponibles,
                'headers' => [
                    ['label' => 'Subtotal pagina', 'value' => 'S/ ' . number_format(array_sum(array_column($data, 'monto_a_pagar')), 2, '.', ','), 'icon' => 'i-heroicons-banknotes'],
                    ['label' => 'Total general', 'value' => 'S/ ' . number_format((float) $totalGeneral, 2, '.', ','), 'icon' => 'i-heroicons-calculator'],
                ],
            ]);
        } catch (\Exception $e) {
            Log::error('PagosController getCursosPagos: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al obtener pagos de cursos',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Procesar detalles de pagos de curso
     */
    private function procesarPagosDetalleCurso($pagosDetails)
    {
        $pagos = json_decode($pagosDetails, true);
        $pagosProcesados = [];

        if ($pagos) {
            usort($pagos, function ($a, $b) {
                return (int) ($b['id_pago'] ?? 0) - (int) ($a['id_pago'] ?? 0);
            });
            foreach ($pagos as $pago) {
                $monto = (float) ($pago['monto'] ?? 0);
                $pagosProcesados[] = [
                    'id' => $pago['id_pago'] ?? null,
                    'monto' => $monto,
                    'monto_formateado' => number_format($monto, 2, '.', ''),
                    'status' => $pago['status'] ?? null,
                    'payment_date' => $pago['payment_date'] ?? null,
                    'banco' => $pago['banco'] ?? null,
                    'voucher_url' => $this->generateImageUrl($pago['voucher_url'] ?? null)
                ];
            }
        }

        return $pagosProcesados;
    }

    /**
     * Obtener nombre de campaña
     */
    private function obtenerNombreCampana($idCampana)
    {
        if (! $idCampana) {
            return "";
        }

        $campana = Campana::select('Fe_Inicio', 'Fe_Fin')->find($idCampana);

        if (! $campana) {
            return "Campaña " . $idCampana;
        }

        $date = $campana->Fe_Inicio ?? $campana->Fe_Fin;
        if (! $date) {
            return "Campaña " . $idCampana;
        }

        try {
            $dt = Carbon::parse($date);
        } catch (\Exception $e) {
            return "Campaña " . $idCampana;
        }

        $meses_es = [
            1 => 'Enero',
            2 => 'Febrero',
            3 => 'Marzo',
            4 => 'Abril',
            5 => 'Mayo',
            6 => 'Junio',
            7 => 'Julio',
            8 => 'Agosto',
            9 => 'Septiembre',
            10 => 'Octubre',
            11 => 'Noviembre',
            12 => 'Diciembre'
        ];

        $mes = (int) $dt->format('n');
        $anio = $dt->format('Y');

        return ($meses_es[$mes] ?? 'Mes') . ' ' . $anio;
    }

    /**
     * @OA\Get(
     *     path="/carga-consolidada/pagos/cursos/{idPedidoCurso}/detalles",
     *     tags={"Pagos"},
     *     summary="Obtener detalles de pagos de curso",
     *     description="Obtiene los detalles de los pagos de un pedido de curso",
     *     operationId="getDetailsPagosCurso",
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(
     *         name="idPedidoCurso",
     *         in="path",
     *         required=true,
     *         @OA\Schema(type="integer")
     *     ),
     *     @OA\Response(response=200, description="Detalles obtenidos exitosamente"),
     *     @OA\Response(response=404, description="Pedido de curso no encontrado"),
     *     @OA\Response(response=500, description="Error interno")
     * )
     *
     * Obtener detalles de pagos de curso
     */
    public function getDetailsPagosCurso($idPedidoCurso)
    {
        try {
            $pedidoCurso = PedidoCurso::findOrFail($idPedidoCurso);

            $pagos = PedidoCursoPago::with('concepto')
                ->where('id_pedido_curso', $idPedidoCurso)
                ->where('id_concept', PedidoCursoPagoConcept::CONCEPT_PAGO_ADELANTO_CURSO)
                ->orderBy('id', 'desc')
                ->get();
            foreach ($pagos as $pago) {
                $pago->voucher_url = $this->generateImageUrl($pago->voucher_url);
            }
            $nombre = $pedidoCurso->ID_Entidad;
            $entidad = Entidad::findOrFail($pedidoCurso->ID_Entidad);
            $nombre = $entidad->No_Entidad;
            // Calcular monto a pagar usando la misma lógica del método principal
            $aPagar = ($pedidoCurso->logistica_final + $pedidoCurso->impuestos_final) == 0 ?
                $pedidoCurso->Ss_Total : ($pedidoCurso->logistica_final + $pedidoCurso->impuestos_final);

            // Calcular total pagado sumando todos los pagos
            $totalPagado = $pagos->sum('monto');

            return response()->json([
                'success' => true,
                'data' => $pagos,
                'nombre' => $nombre,
                'nota' => $pedidoCurso->note_administracion ?? '',
                'total_a_pagar' => $aPagar,
                'total_a_pagar_formateado' => number_format($aPagar, 2, '.', ''),
                'total_pagado' => $totalPagado,
                'total_pagado_formateado' => number_format($totalPagado, 2, '.', '')
            ]);
        } catch (\Exception $e) {
            Log::error('Error en getDetailsPagosCurso: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al obtener los detalles de los pagos del curso: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * @OA\Put(
     *     path="/carga-consolidada/pagos/cursos/{idPedidoCurso}/status",
     *     tags={"Pagos"},
     *     summary="Actualizar estado de curso",
     *     description="Actualiza el estado de un pago de curso",
     *     operationId="updateStatusCurso",
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(
     *         name="idPedidoCurso",
     *         in="path",
     *         required=true,
     *         @OA\Schema(type="integer")
     *     ),
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             required={"status"},
     *             @OA\Property(property="status", type="string")
     *         )
     *     ),
     *     @OA\Response(response=200, description="Estado actualizado exitosamente"),
     *     @OA\Response(response=404, description="Pedido de curso no encontrado")
     * )
     *
     * Actualizar pagos de curso
     */
    public function updateStatusCurso(Request $request, $idPedidoCurso)
    {
        $request->validate([
            'status' => 'required|string',
        ]);

        try {
            $pedidoCurso = PedidoCursoPago::findOrFail($idPedidoCurso);
            $pedidoCurso->status = $request->input('status');
            $pedidoCurso->timestamps = false;
            $pedidoCurso->save();

            try {
                \App\Services\Verificacion\VerificacionContadoresBroadcaster::emit(['cursos']);
            } catch (\Exception $e) {
                Log::warning('No se pudo emitir contadores de verificación tras pago de curso: ' . $e->getMessage());
            }

            if ($request->input('status') === 'CONFIRMADO') {
                try {
                    $pedidoCurso->load('concepto', 'pedidoCurso');
                    $curso = $pedidoCurso->pedidoCurso;
                    $conceptoName = $pedidoCurso->concepto ? $pedidoCurso->concepto->name : 'Pago';
                    $montoFormateado = number_format((float) $pedidoCurso->monto, 2, '.', ',');
                    $nombre = $curso ? $curso->No_Entidad : '';
                    $telefono = $curso ? preg_replace('/\s+/', '', $curso->Nu_Celular_Entidad) . '@c.us' : '';

                    $message = "Hola {$nombre}, somos del area de contabilidad de Pro Business.\n";
                    $message .= "Le informamos que su pago ha sido registrado exitosamente:\n";
                    $message .= "Monto: S/ {$montoFormateado}\n";
                    $message .= "Servicio: {$conceptoName}";

                   
                } catch (\Exception $e) {
                    Log::error('Error enviando WhatsApp confirmacion pago curso: ' . $e->getMessage());
                }
            }

            return response()->json(['success' => true, 'message' => 'Estado del curso actualizado correctamente']);
        } catch (\Exception $e) {
            Log::error('Error en updateStatusCurso: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Error al actualizar el estado del curso: ' . $e->getMessage()], 500);
        }
    }

    /**
     * @OA\Put(
     *     path="/carga-consolidada/pagos/cursos/{idPedidoCurso}/nota",
     *     tags={"Pagos"},
     *     summary="Actualizar nota de curso",
     *     description="Actualiza la nota de administración de un pedido de curso",
     *     operationId="updateNotaCurso",
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(
     *         name="idPedidoCurso",
     *         in="path",
     *         required=true,
     *         @OA\Schema(type="integer")
     *     ),
     *     @OA\RequestBody(
     *         @OA\JsonContent(
     *             @OA\Property(property="note_administracion", type="string", maxLength=255)
     *         )
     *     ),
     *     @OA\Response(response=200, description="Nota actualizada exitosamente"),
     *     @OA\Response(response=404, description="Pedido de curso no encontrado")
     * )
     *
     * Actualizar nota de curso
     */
    public function updateNotaCurso(Request $request, $idPedidoCurso)
    {
        $request->validate([
            'note_administracion' => 'nullable|string|max:255',
        ]);

        try {
            $pedido = PedidoCurso::findOrFail($idPedidoCurso);
            $pedido->note_administracion = $request->input('note_administracion');
            $pedido->timestamps = false;
            $pedido->save();

            return response()->json(['success' => true, 'message' => 'Nota de cotización actualizada correctamente']);
        } catch (\Exception $e) {
            Log::error('Error en updateNotaConsolidado: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Error al actualizar la nota de cotización: ' . $e->getMessage()], 500);
        }
    }
}
