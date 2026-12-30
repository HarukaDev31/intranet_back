<?php

namespace App\Http\Controllers\Clientes;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\CargaConsolidada\Cotizacion;
use App\Models\CargaConsolidada\Contenedor;
use App\Models\DeliveryAgency;
use App\Models\CargaConsolidada\ConsolidadoDeliveryFormProvince;
use App\Models\CargaConsolidada\ConsolidadoDeliveryFormLima;
use App\Services\Clientes\CotizacionDelCliente;
use App\Traits\WhatsappTrait;
use App\Support\WhatsApp\CoordinacionWhatsappPayload;
use App\Jobs\SendDeliveryConfirmationWhatsAppLimaJob;
use App\Jobs\SendDeliveryConfirmationWhatsAppProvinceJob;
use Tymon\JWTAuth\Facades\JWTAuth;
use App\Models\User;
use App\Models\UserBusiness;
use App\Models\UsuarioDatosFacturacion;
use App\Helpers\UsuarioDatosFacturacionHelper;
use App\Helpers\UserLookupHelper;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class DeliveryController extends Controller
{
    use WhatsappTrait;

    /**
     * @OA\Get(
     *     path="/external/delivery/clientes/{idConsolidado}",
     *     tags={"Delivery"},
     *     summary="Obtener clientes de un consolidado para delivery",
     *     description="Obtiene las cotizaciones confirmadas de un consolidado que requieren formulario de delivery",
     *     operationId="getClientesConsolidado",
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(
     *         name="idConsolidado",
     *         in="path",
     *         description="ID del contenedor consolidado",
     *         required=true,
     *         @OA\Schema(type="integer")
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Cotizaciones obtenidas exitosamente",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=true),
     *             @OA\Property(property="data", type="array", @OA\Items(type="object",
     *                 @OA\Property(property="value", type="string"),
     *                 @OA\Property(property="label", type="string")
     *             )),
     *             @OA\Property(property="carga", type="string")
     *         )
     *     ),
     *     @OA\Response(response=404, description="Carga no encontrada")
     * )
     */
    public function getClientesConsolidado($idConsolidado)
    {
        try {
            // Obtener cotizaciones que:
            // 1. No tienen formulario registrado, O
            // 2. Tienen formulario de Lima pero sin horario asignado (id_range_date es null)
            $cotizacionesModels = Cotizacion::where('id_contenedor', $idConsolidado)
                ->whereNull('id_cliente_importacion')
                ->where('estado_cotizador', 'CONFIRMADO')
                ->whereNotNull('estado_cliente')
                ->cotizacionesEnPasoClientes()
                ->where(function ($query) {
                    // No tienen formulario registrado
                    $query->whereNull('delivery_form_registered_at')
                        // O tienen formulario de Lima pero sin horario asignado
                        ->orWhereExists(function ($subQuery) {
                            $subQuery->select(DB::raw(1))
                                ->from('consolidado_delivery_form_lima')
                                ->whereColumn('consolidado_delivery_form_lima.id_cotizacion', 'contenedor_consolidado_cotizacion.id')
                                ->whereNull('consolidado_delivery_form_lima.id_range_date');
                        });
                })
                ->get();

            // Solo las cotizaciones del cliente autenticado: nunca las de otros importadores del consolidado.
            $user = $this->usuarioPortal();
            $cotizacionesModels = $cotizacionesModels
                ->filter(fn (Cotizacion $cotizacion) => CotizacionDelCliente::pertenece($cotizacion, $user))
                ->values();

            $contenedor = Contenedor::find($idConsolidado);
            if (!$contenedor) {
                return response()->json(['error' => 'Carga no encontrada'], 404);
            }
            $carga = $contenedor->carga;

            // Proveedores embarcados (LOADED), agrupados por UUID de cotización para anidar en cada fila de data
            $mercanciasPorCotizacion = [];
            $filasProveedor = DB::table('contenedor_consolidado_cotizacion_proveedores as CP')
                ->join('contenedor_consolidado_cotizacion as CC', 'CC.id', '=', 'CP.id_cotizacion')
                ->where('CC.id_contenedor', $idConsolidado)
                ->whereIn('CC.id', $cotizacionesModels->pluck('id'))
                ->whereNull('CC.deleted_at')
                ->whereNotNull('CC.estado_cliente')
                ->whereNull('CC.id_cliente_importacion')
                ->where('CC.estado_cotizador', 'CONFIRMADO')
                ->whereRaw("UPPER(TRIM(COALESCE(CP.estados_proveedor, ''))) = 'LOADED'")
                ->orderBy('CP.id')
                ->select([
                    'CC.uuid as cotizacion_uuid',
                    'CP.supplier',
                    DB::raw('(COALESCE(CP.qty_box_china, 0) + COALESCE(CP.qty_pallet_china, 0)) as bultos'),
                    'CP.products',
                ])
                ->get();

            foreach ($filasProveedor as $row) {
                $uuid = (string) ($row->cotizacion_uuid ?? '');
                if (!isset($mercanciasPorCotizacion[$uuid])) {
                    $mercanciasPorCotizacion[$uuid] = [];
                }
                $mercanciasPorCotizacion[$uuid][] = [
                    'proveedor' => (string) ($row->supplier ?? ''),
                    'bultos' => (float) ($row->bultos ?? 0),
                    'producto' => (string) ($row->products ?? ''),
                ];
            }

            $cotizaciones = $cotizacionesModels->map(function ($cotizacion) use ($mercanciasPorCotizacion) {
                $uuid = (string) $cotizacion->uuid;

                return [
                    'value' => $uuid,
                    'label' => $cotizacion->nombre,
                    'mercancias' => $mercanciasPorCotizacion[$uuid] ?? [],
                ];
            })->values()->all();

            $response = [
                'data' => $cotizaciones,
                'carga' => $carga,
                'success' => true,
                'message' => 'Cotizaciones obtenidas correctamente',
            ];
            return response()->json($response);
        } catch (\Exception $e) {
            return response()->json(['message' => $e->getMessage(), 'success' => false], 500);
        }
    }

    /**
     * Último registro de datos de facturación (tabla usuario_datos_facturacion).
     * El usuario externo (portal) se resuelve solo por contacto en la cotización (correo, teléfono, documento).
     * id_usuario en la cotización es el usuario interno que gestionó la fila, no el cliente.
     * Query requerido: id_cotizacion o uuid (cotización).
     * Query opcional: destino=Lima|Provincia (si no hay coincidencia, se devuelve el último sin filtrar).
     */
    public function getUsuarioDatosFacturacion(Request $request)
    {
        try {
          
            $idUser = JWTAuth::user()->id;
            if (!$idUser) {
                return response()->json([
                    'success' => false,
                    'message' => 'No se encontró el usuario.',
                ], 404);
            }
            $user = User::find($idUser);
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'No se encontró el usuario.',
                ], 404);
            }

            $destino = $request->query('destino');

            $query = UsuarioDatosFacturacion::query()->where('id_user', $idUser);

            if ($destino && in_array($destino, ['Lima', 'Provincia'], true)) {
                $query->where('destino', $destino);
            }

            $row = $query->orderByDesc('id')->first();

            if (!$row && $destino && in_array($destino, ['Lima', 'Provincia'], true)) {
                $row = UsuarioDatosFacturacion::where('id_user', $idUser)
                    ->orderByDesc('id')
                    ->first();
            }

            $ultimo = UsuarioDatosFacturacion::where('id_user', $idUser)
                ->orderByDesc('id')
                ->first();

            $typeForm = UsuarioDatosFacturacionHelper::getLatestTypeFormForUserId($idUser);

            if (!$row) {
                return response()->json([
                    'success' => true,
                    'data' => null,
                    'type_form' => $typeForm,
                    'ultimo_destino' => $ultimo ? $ultimo->destino : null,
                    'message' => 'Sin datos de facturación previos',
                ]);
            }

            return response()->json([
                'success' => true,
                'type_form' => $typeForm,
                'ultimo_destino' => $ultimo ? $ultimo->destino : null,
                'data' => [
                    'nombre_completo' => $row->nombre_completo,
                    'dni' => $row->dni,
                    'ruc' => $row->ruc,
                    'razon_social' => $row->razon_social,
                    'domicilio_fiscal' => $row->domicilio_fiscal,
                    'destino' => $row->destino,
                ],
            ]);
        } catch (\Exception $e) {
            Log::error('getUsuarioDatosFacturacion', ['error' => $e->getMessage()]);

            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Clona el último registro de usuario_datos_facturacion con destino Lima
     * (solicitud de aviso cuando no hay horarios en formulario de entrega).
     */
    public function solicitarNotificacionHorariosLima(Request $request)
    {
        try {
            $idUser = JWTAuth::user()->id;
            if (!$idUser) {
                return response()->json([
                    'success' => false,
                    'message' => 'No se encontró el usuario.',
                ], 404);
            }

            $ultimo = UsuarioDatosFacturacion::where('id_user', $idUser)
                ->orderByDesc('id')
                ->first();

            if (!$ultimo) {
                return response()->json([
                    'success' => false,
                    'message' => 'No hay datos de facturación previos.',
                ], 404);
            }

            if (strcasecmp((string) $ultimo->destino, 'Provincia') !== 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'El último registro no corresponde a Provincia.',
                ], 422);
            }

            $clone = $ultimo->replicate();
            $clone->destino = 'Lima';
            $clone->updated_from = 'form_entrega';
            $clone->save();

            return response()->json([
                'success' => true,
                'message' => 'Registramos tu solicitud. Te avisaremos cuando haya horarios disponibles para Lima.',
                'data' => [
                    'id' => $clone->id,
                    'destino' => $clone->destino,
                ],
            ]);
        } catch (\Exception $e) {
            Log::error('solicitarNotificacionHorariosLima', ['error' => $e->getMessage()]);

            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * @OA\Get(
     *     path="/clientes/delivery/formulario-lima/{cotizacionUuid}",
     *     tags={"Delivery Externo"},
     *     summary="Obtener formulario de Lima guardado",
     *     description="Obtiene el estado del formulario de delivery de Lima guardado para una cotización",
     *     operationId="getFormularioLimaByCotizacion",
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(name="cotizacionUuid", in="path", required=true, @OA\Schema(type="string")),
     *     @OA\Response(response=200, description="Formulario obtenido exitosamente"),
     *     @OA\Response(response=404, description="Cotización o formulario no encontrado"),
     *     @OA\Response(response=400, description="Formulario ya tiene horario asignado")
     * )
     *
     * Obtiene el estado del formulario de delivery de Lima guardado para una cotización
     * Devuelve el formulario sin horario (sin fechaEntrega ni horarioSeleccionado)
     */
    public function getFormularioLimaByCotizacion($cotizacionUuid)
    {
        try {
            // Buscar la cotización por UUID
            $cotizacion = Cotizacion::where('uuid', $cotizacionUuid)->first();

            if (!$cotizacion || !CotizacionDelCliente::pertenece($cotizacion, $this->usuarioPortal())) {
                return response()->json([
                    'message' => 'Cotización no encontrada',
                    'success' => false
                ], 404);
            }

            // Buscar el formulario de delivery de Lima asociado
            $deliveryForm = ConsolidadoDeliveryFormLima::where('id_cotizacion', $cotizacion->id)
                ->first();

            if (!$deliveryForm) {
                return response()->json([
                    'message' => 'No se encontró formulario guardado',
                    'success' => false,
                    'data' => null
                ], 404);
            }

            // Solo devolver el formulario si NO tiene horario asignado (id_range_date es null)
            if ($deliveryForm->id_range_date !== null) {
                return response()->json([
                    'message' => 'El formulario ya tiene un horario asignado',
                    'success' => false,
                    'data' => null
                ], 400);
            }

            // Mapear los datos del formulario al formato esperado por el frontend
            $formData = [
                'nombreCompleto' => $deliveryForm->pick_name ?? '',
                'dni' => $deliveryForm->pick_doc ?? '',
                'importador' => [
                    'label' => $cotizacion->nombre ?? '',
                    'value' => $cotizacion->uuid ?? ''
                ],
                'tipoComprobante' => [
                    'label' => $deliveryForm->voucher_doc_type ?? 'BOLETA',
                    'value' => $deliveryForm->voucher_doc_type ?? 'BOLETA'
                ],
                'tiposProductos' => $deliveryForm->productos ?? '',
                'clienteDni' => $deliveryForm->voucher_doc_type === 'BOLETA' ? $deliveryForm->voucher_doc : '',
                'clienteNombre' => $deliveryForm->voucher_doc_type === 'BOLETA' ? $deliveryForm->voucher_name : '',
                'clienteCorreo' => $deliveryForm->voucher_email ?? '',
                'clienteRuc' => $deliveryForm->voucher_doc_type === 'FACTURA' ? $deliveryForm->voucher_doc : '',
                'clienteRazonSocial' => $deliveryForm->voucher_doc_type === 'FACTURA' ? $deliveryForm->voucher_name : '',
                'celularPersonaRecoge' => $deliveryForm->pick_phone ?? '',
                'facturacionDistrito' => $this->splitDomicilioFiscal($deliveryForm->domicilio_fiscal)['distrito'],
                'facturacionDireccionFiscal' => $this->splitDomicilioFiscal($deliveryForm->domicilio_fiscal)['direccion'],
                'choferNombre' => $deliveryForm->drver_name ?? '',
                'choferDni' => $deliveryForm->driver_doc ?? '',
                'choferLicencia' => $deliveryForm->driver_license ?? '',
                'choferPlaca' => $deliveryForm->driver_plate ?? '',
                'direccionDestino' => $deliveryForm->final_destination_place ?? '',
                'distritoDestino' => $deliveryForm->final_destination_district ?? '',
                // No incluir fechaEntrega ni horarioSeleccionado
            ];

            return response()->json([
                'message' => 'Formulario obtenido correctamente',
                'success' => true,
                'data' => [
                    'formData' => $formData,
                    'currentStep' => 4, // Siempre devolver en el paso 4 (selección de fecha)
                    'timestamp' => $deliveryForm->updated_at->timestamp * 1000
                ]
            ], 200);
        } catch (\Exception $e) {
            Log::error('Error obteniendo formulario de Lima por cotización', [
                'cotizacion_uuid' => $cotizacionUuid,
                'error' => $e->getMessage()
            ]);
            return response()->json([
                'message' => 'Error al obtener el formulario',
                'success' => false,
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * @OA\Get(
     *     path="/clientes/delivery/agencies",
     *     tags={"Delivery Externo"},
     *     summary="Obtener agencias de delivery",
     *     description="Obtiene lista de agencias de delivery disponibles para envíos a provincia",
     *     operationId="getAgenciesExternal",
     *     security={{"bearerAuth":{}}},
     *     @OA\Response(response=200, description="Agencias obtenidas exitosamente")
     * )
     */
    public function getAgencies()
    {
        $agencies = DeliveryAgency::all();
        $agencies = $agencies->map(function ($agency) {
            return [
                'value' => $agency->id,
                'label' => $agency->name,
            ];
        });
        return response()->json([
            'data' => $agencies,
            'success' => true,
            'message' => 'Agencias obtenidas correctamente',
        ]);
    }

    /**
     * @OA\Post(
     *     path="/clientes/delivery/provincia",
     *     tags={"Delivery Externo"},
     *     summary="Guardar formulario de delivery provincia",
     *     description="Guarda el formulario de entrega para envíos a provincia",
     *     operationId="storeProvinciaFormExternal",
     *     security={{"bearerAuth":{}}},
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             @OA\Property(property="importador", type="string", description="UUID de la cotización"),
     *             @OA\Property(property="clienteNombre", type="string"),
     *             @OA\Property(property="clienteRuc", type="string"),
     *             @OA\Property(property="agencyId", type="integer")
     *         )
     *     ),
     *     @OA\Response(response=200, description="Formulario guardado exitosamente"),
     *     @OA\Response(response=404, description="Cotización no encontrada")
     * )
     */
    public function storeProvinciaForm(Request $request)
    {
        Log::info("Formulario de delivery de Lima: " . json_encode($request->all()));
        DB::beginTransaction();
        try {
            $idUser = JWTAuth::user()->id;
            $cotizacion = Cotizacion::where('uuid', $request->importador)->first();
            if (!$cotizacion || !CotizacionDelCliente::pertenece($cotizacion, $this->usuarioPortal())) {
                return response()->json(['message' => 'Cotizacion no encontrada', 'success' => false], 404);
            }
            $otherDeliveryForm = ConsolidadoDeliveryFormProvince::where('id_cotizacion', $cotizacion->id)->first();
            if ($otherDeliveryForm) {
                //if exists and not have id_range_date, update the record
                if (!$otherDeliveryForm->id_range_date) {
                    $otherDeliveryForm->update([
                        'id_cotizacion' => $cotizacion->id,
                        'id_user' => $idUser,
                        'id_contenedor' => $cotizacion->id_contenedor,
                        'importer_nmae' => $this->requestFirstNonEmptyTrimmed($request, ['clienteNombre', 'clienteRazonSocial']) ?? '',
                        'productos' => is_array($request->tiposProductos) ? implode(', ', $request->tiposProductos) : $request->tiposProductos,
                        'voucher_doc' => $this->requestFirstNonEmptyTrimmed($request, ['clienteDni', 'clienteRuc']) ?? '',
                        'voucher_doc_type' => $request->tipoComprobante,
                        'voucher_name' => $this->requestFirstNonEmptyTrimmed($request, ['clienteNombre', 'clienteRazonSocial']) ?? '',
                        'voucher_email' => $request->clienteCorreo,
                        'id_agency' => $request->agenciaEnvio,
                        'agency_ruc' => $request->rucAgencia,
                        'agency_name' => $request->nombreAgencia,
                        'r_type' => $request->tipoDestinatario,
                        'r_doc' => $this->requestFirstNonEmptyTrimmed($request, ['destinatarioDni', 'destinatarioRuc']) ?? '',
                        'r_name' => $this->requestFirstNonEmptyTrimmed($request, ['destinatarioNombre', 'destinatarioRazonSocial']) ?? '',
                        'r_phone' => $this->requestFirstNonEmptyTrimmed($request, ['destinatarioCelular']) ?? '',
                        'id_department' => is_array($request->destinatarioDepartamento) ? $request->destinatarioDepartamento['value'] : $request->destinatarioDepartamento,
                        'id_province' => is_array($request->destinatarioProvincia) ? $request->destinatarioProvincia['value'] : $request->destinatarioProvincia,
                        'id_district' => is_array($request->destinatarioDistrito) ? $request->destinatarioDistrito['value'] : $request->destinatarioDistrito,
                        'r_ruc' => $request->destinatarioRuc,
                        'r_razon_social' => $request->destinatarioRazonSocial,
                        'r_direccion' => $request->direccionDomicilio,
                        'agency_address_initial_delivery' => $request->direccionAgenciaLima,
                        'agency_address_final_delivery' => $request->direccionAgenciaDestino,
                        'home_adress_delivery' => $request->direccionDomicilio,
                    ]);
                } else {
                    return response()->json(['message' => 'Ya existe otro formulario de delivery registrado', 'success' => false], 400);
                }
            }


            $data = [
                'id_cotizacion' => $cotizacion->id,
                'id_user' => $idUser,
                'id_contenedor' => $cotizacion->id_contenedor,
                'importer_nmae' => $this->requestFirstNonEmptyTrimmed($request, ['clienteNombre', 'clienteRazonSocial']) ?? '',
                'productos' => is_array($request->tiposProductos) ? implode(', ', $request->tiposProductos) : $request->tiposProductos,
                'voucher_doc' => $this->requestFirstNonEmptyTrimmed($request, ['clienteDni', 'clienteRuc']) ?? '',
                'voucher_doc_type' => $request->tipoComprobante,
                'voucher_name' => $this->requestFirstNonEmptyTrimmed($request, ['clienteNombre', 'clienteRazonSocial']) ?? '',
                'voucher_email' => $request->clienteCorreo,
                'id_agency' => $request->agenciaEnvio,
                'agency_ruc' => $request->rucAgencia,
                'agency_name' => $request->nombreAgencia,
                'r_type' => $request->tipoDestinatario,
                'r_doc' => $this->requestFirstNonEmptyTrimmed($request, ['destinatarioDni', 'destinatarioRuc']) ?? '',
                'r_name' => $this->requestFirstNonEmptyTrimmed($request, ['destinatarioNombre', 'destinatarioRazonSocial']) ?? '',
                'r_phone' => $this->requestFirstNonEmptyTrimmed($request, ['destinatarioCelular']) ?? '',
                'id_department' => is_array($request->destinatarioDepartamento) ? $request->destinatarioDepartamento['value'] : $request->destinatarioDepartamento,
                'id_province' => is_array($request->destinatarioProvincia) ? $request->destinatarioProvincia['value'] : $request->destinatarioProvincia,
                'id_district' => is_array($request->destinatarioDistrito) ? $request->destinatarioDistrito['value'] : $request->destinatarioDistrito,
                'r_ruc' => $request->destinatarioRuc,
                'r_razon_social' => $request->destinatarioRazonSocial,
                'r_direccion' => $request->direccionDomicilio,
                'agency_address_initial_delivery' => $request->direccionAgenciaLima,
                'agency_address_final_delivery' => $request->direccionAgenciaDestino,
                'home_adress_delivery' => $request->direccionDomicilio,
            ];
            //store delivery form
            $deliveryForm = ConsolidadoDeliveryFormProvince::create($data);
            if (!$deliveryForm) {
                return response()->json(['message' => 'Error al registrar el formulario de delivery', 'success' => false], 500);
            }
            $cotizacion->update([
                'delivery_form_registered_at' => now(),
            ]);

            // Obtener dominio del frontend
            $domain = WhatsappTrait::getCurrentRequestDomain();
            
            // Despachar job para enviar mensaje de WhatsApp
            SendDeliveryConfirmationWhatsAppProvinceJob::dispatch($deliveryForm->id, $domain)->onQueue('emails');

            DB::commit();
            return response()->json([
                'data' => $deliveryForm,
                'success' => true,
                'message' => 'Formulario de delivery registrado correctamente',
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['message' => $e->getMessage(), 'success' => false], 500);
        }
    }

    /**
     * @OA\Post(
     *     path="/clientes/delivery/lima",
     *     tags={"Delivery Externo"},
     *     summary="Guardar formulario de delivery Lima",
     *     description="Guarda el formulario de entrega para entregas en Lima con horario programado",
     *     operationId="storeLimaFormExternal",
     *     security={{"bearerAuth":{}}},
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             @OA\Property(property="importador", type="string", description="UUID de la cotización"),
     *             @OA\Property(property="nombreCompleto", type="string"),
     *             @OA\Property(property="dni", type="string"),
     *             @OA\Property(property="tipoComprobante", type="string"),
     *             @OA\Property(property="fechaEntrega", type="string", format="date-time"),
     *             @OA\Property(property="horarioSeleccionado", type="object")
     *         )
     *     ),
     *     @OA\Response(response=200, description="Formulario guardado exitosamente"),
     *     @OA\Response(response=404, description="Cotización no encontrada")
     * )
     */
    public function storeLimaForm(Request $request)
    {
        /**
         * {"nombreCompleto":"Miguel Villegas Perez","dni":"48558558","importador":"miguel_villegas","tipoComprobante":"boleta","tiposProductos":"Juguetes, stickers, botellas de agua, artículos de oficina","clienteDni":"48558558","clienteNombre":"Miguel Villegas Perez","clienteCorreo":"mvillegas@probusiness.pe","clienteRuc":"20603287721","clienteRazonSocial":"Grupo Pro Business sac","choferNombre":"","choferDni":"456457457","choferLicencia":"456457457","choferPlaca":"456457457","direccionDestino":"","distritoDestino":"","fechaEntrega":"2025-09-30T05:00:00.000Z","horarioSeleccionado":{"range_id":1,"start_time":"10:00:00","end_time":"13:00:00","capacity":2,"assigned":0,"available":2}}
         */
        DB::beginTransaction();
        try {
            // Validar que la cotización existe
            $cotizacion = Cotizacion::where('uuid', $request->importador)->first();
            if (!$cotizacion || !CotizacionDelCliente::pertenece($cotizacion, $this->usuarioPortal())) {
                return response()->json([
                    'message' => 'Cotización no encontrada',
                    'success' => false
                ], 404);
            }

            $otherDeliveryFormProvince = ConsolidadoDeliveryFormProvince::where('id_cotizacion', $cotizacion->id)->first();
            if ($otherDeliveryFormProvince) {
                return response()->json(['message' => 'Ya existe otro formulario de delivery registrado', 'success' => false], 400);
            }
            $existingLimaForm = ConsolidadoDeliveryFormLima::where('id_cotizacion', $cotizacion->id)->first();
            if ($existingLimaForm && !empty($existingLimaForm->id_range_date)) {
                return response()->json([
                    'message' => 'Esta cotización ya tiene un formulario registrado con horario asignado',
                    'success' => false
                ], 400);
            }
            // Obtener el rango de horario desde BD (fuente de la verdad) - Opcional
            $rangeId = $request->horarioSeleccionado['range_id'] ?? null;
            $rangeDate = null;

            // Solo validar horario si se proporciona range_id
            if ($rangeId) {
                $rangeDate = DB::table('consolidado_delivery_range_date')
                    ->select('id', 'id_date', 'delivery_count')
                    ->where('id', $rangeId)
                    ->first();
                if (!$rangeDate) {
                    return response()->json(['message' => 'Horario seleccionado no válido', 'success' => false], 400);
                }
                // Validar que el id_date referenciado exista para no romper la FK
                $rangeDateExists = DB::table('consolidado_delivery_date')
                    ->where('id', $rangeDate->id_date)
                    ->exists();
                if (!$rangeDateExists) {
                    return response()->json(['message' => 'Fecha de entrega no válida para el horario seleccionado', 'success' => false], 400);
                }
                // Validar disponibilidad del horario
                $existsDelivery = DB::table('consolidado_delivery_form_lima')
                    ->where('id_range_date', $rangeDate->id)
                    ->count();
                Log::info($existsDelivery);
                Log::info($rangeDate->delivery_count);
                if ($existsDelivery >= $rangeDate->delivery_count) {
                    return response()->json(['message' => 'El Horario ya no se encuentra disponible', 'success' => false], 400);
                }
            }
            $idUser = JWTAuth::user()->id;

            // Si tipoComprobante es factura, validar/crear/actualizar user_business
            if (strtolower($request->tipoComprobante) === 'factura') {
                $user = User::find($idUser);
                if ($user) {
                    // Buscar empresa por user_id primero, luego por legacy id_user_business
                    $userBusiness = UserBusiness::where('user_id', $user->id)->first()
                        ?? ($user->id_user_business ? UserBusiness::find($user->id_user_business) : null);

                    if ($userBusiness) {
                        // Ya tiene empresa → actualizar con los datos enviados
                        $updateData = [
                            'name' => $request->clienteRazonSocial ?? $userBusiness->name,
                            'ruc' => $request->clienteRuc ?? $userBusiness->ruc,
                        ];
                        if (empty($userBusiness->user_id)) {
                            $updateData['user_id'] = $user->id;
                        }
                        $userBusiness->update($updateData);
                    } else {
                        // No tiene empresa → crear y asociar
                        $userBusiness = UserBusiness::create([
                            'user_id' => $user->id,
                            'name' => $request->clienteRazonSocial,
                            'ruc' => $request->clienteRuc,
                        ]);
                        $user->update(['id_user_business' => $userBusiness->id]);
                    }
                }
            }

            $formData = [
                'id_contenedor' => $cotizacion->id_contenedor,
                'id_user' => $idUser,
                'id_cotizacion' => $cotizacion->id,
                'id_range_date' => $rangeId, // Puede ser null si no se proporciona
                'pick_name' => $request->nombreCompleto,
                'pick_doc' => $request->dni,
                'pick_phone' => $request->celularPersonaRecoge ?? null,
                'import_name' => $request->importador,
                'productos' => is_array($request->tiposProductos) ? implode(', ', $request->tiposProductos) : $request->tiposProductos,
                'voucher_doc' => $this->requestFirstNonEmptyTrimmed($request, ['clienteDni', 'clienteRuc']) ?? '',
                'voucher_doc_type' => strtoupper($request->tipoComprobante),
                'voucher_name' => $this->requestFirstNonEmptyTrimmed($request, ['clienteNombre', 'clienteRazonSocial']) ?? '',
                'voucher_email' => $request->clienteCorreo,
                'domicilio_fiscal' => $this->buildDomicilioFiscal($request->facturacionDistrito, $request->facturacionDireccionFiscal),
                'drver_name' => $request->choferNombre,
                'driver_doc_type' => 'DNI', // Por defecto DNI
                'driver_doc' => $request->choferDni,
                'driver_license' => $request->choferLicencia,
                'driver_plate' => $request->choferPlaca,
                'final_destination_place' => $request->direccionDestino,
                'final_destination_district' => $request->distritoDestino,
            ];

            $wasCreated = false;
            $previousRangeId = null;
            if ($existingLimaForm) {
                $previousRangeId = $existingLimaForm->id_range_date;
                $existingLimaForm->update($formData);
                $deliveryForm = $existingLimaForm->fresh();
            } else {
                // Crear el formulario de delivery
                $deliveryForm = ConsolidadoDeliveryFormLima::create($formData);
                $wasCreated = true;

                // Actualizar la cotización para marcar que el formulario fue registrado
                $cotizacion->update([
                    'delivery_form_registered_at' => now()->toDateString()
                ]);
            }

            // Insertar en consolidado_user_range_delivery solo si hay range_id
            if ($rangeId && $rangeDate) {
                DB::table('consolidado_user_range_delivery')
                    ->where('id_cotizacion', $cotizacion->id)
                    ->delete();
                DB::table('consolidado_user_range_delivery')->insert([
                    'id_date' => $rangeDate->id_date, // usar el id_date real del rango
                    'id_range_date' => $rangeDate->id,
                    'id_cotizacion' => $cotizacion->id,
                    'id_user' => $idUser,
                ]);
            }
            if ($wasCreated) {
                $this->sendInitialDeliveryFormMessage($cotizacion);
            }
            if ($rangeId && $rangeDate) {
                SendDeliveryConfirmationWhatsAppLimaJob::dispatch($deliveryForm->id)->onQueue('emails');
            }
            DB::commit();

            return response()->json([
                'message' => 'Formulario de delivery registrado correctamente',
                'success' => true,
                'data' => [
                    'id' => $deliveryForm->id,
                    'cotizacion_uuid' => $cotizacion->uuid,
                    'fecha_registro' => $deliveryForm->created_at->format('Y-m-d H:i:s')
                ]
            ], 200);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Error al registrar el formulario de delivery',
                'success' => false,
                'error' => $e->getMessage()
            ], 500);
        }
    }

    private function usuarioPortal(): User
    {
        /** @var User $user */
        $user = JWTAuth::user();

        return $user;
    }

    /**
     * Primer valor no vacío (tras trim) entre varias claves del request.
     * Evita el fallo de `??` en PHP cuando el front envía "" en el primer campo y el dato real en el segundo.
     *
     * @param string[] $keys
     */
    private function requestFirstNonEmptyTrimmed(Request $request, array $keys): ?string
    {
        foreach ($keys as $key) {
            $v = $request->input($key);
            if ($v === null) {
                continue;
            }
            if (is_string($v)) {
                $t = trim($v);
                if ($t !== '') {
                    return $t;
                }
            } elseif (is_numeric($v)) {
                $t = trim((string) $v);
                if ($t !== '') {
                    return $t;
                }
            }
        }

        return null;
    }

    private function sendInitialDeliveryFormMessage(Cotizacion $cotizacion): void
    {
        try {
            if (empty($cotizacion->telefono)) {
                return;
            }
            $phoneNumber = $this->formatWhatsappNumber($cotizacion->telefono);
            if (!$phoneNumber) {
                return;
            }
            $this->setWhatsappFlujo('entrega');
            $contenedor = Contenedor::find($cotizacion->id_contenedor);
            $carga = $contenedor ? (string) $contenedor->carga : '';
            $meta = CoordinacionWhatsappPayload::deliveryWhatsapp(
                (string) $phoneNumber,
                (string) $cotizacion->nombre,
                $carga
            );
            $this->sendMessage(
                (string) ($meta['chat_preview'] ?? ''),
                $phoneNumber,
                0,
                'consolidado',
                $meta
            );
        } catch (\Throwable $th) {
            Log::warning('No se pudo enviar el mensaje inicial del formulario de Lima', [
                'cotizacion_id' => $cotizacion->id,
                'error' => $th->getMessage()
            ]);
        }
    }

    private function splitDomicilioFiscal(?string $raw): array
    {
        if (!$raw || !trim($raw)) {
            return ['distrito' => '', 'direccion' => ''];
        }
        $parts = array_map('trim', explode('|', $raw, 2));
        return [
            'distrito'  => $parts[0] ?? '',
            'direccion' => $parts[1] ?? '',
        ];
    }

    private function buildDomicilioFiscal(?string $distrito, ?string $direccion): ?string
    {
        $d = trim($distrito ?? '');
        $dir = trim($direccion ?? '');
        if (!$d && !$dir) return null;
        return $d . ' | ' . $dir;
    }

    private function formatWhatsappNumber(?string $telefono): ?string
    {
        if (empty($telefono)) {
            return null;
        }
        $telefono = preg_replace('/[^0-9]/', '', $telefono);
        if (strlen($telefono) === 9) {
            $telefono = '51' . $telefono;
        } elseif (strlen($telefono) === 10 && substr($telefono, 0, 1) === '0') {
            $telefono = '51' . substr($telefono, 1);
        }
        if (strlen($telefono) < 11) {
            return null;
        }
        return $telefono . '@c.us';
    }
}
