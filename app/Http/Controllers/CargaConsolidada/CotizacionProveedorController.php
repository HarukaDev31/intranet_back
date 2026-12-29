<?php

namespace App\Http\Controllers\CargaConsolidada;

use App\Http\Controllers\Controller;
use App\Exceptions\ChinaBillingException;
use App\Services\ChinaReception\ChinaReceptionRules;
use App\Services\ChinaReception\ChinaReceptionService;
use Illuminate\Http\Request;
use App\Models\CargaConsolidada\CotizacionProveedor;
use App\Models\CargaConsolidada\Cotizacion;
use App\Models\CargaConsolidada\Pago;
use App\Models\CargaConsolidada\AlmacenDocumentacion;
use App\Models\CargaConsolidada\AlmacenInspection;
use App\Models\CargaConsolidada\Contenedor as CargaConsolidadaContenedor;
use App\Models\Usuario;
use App\Models\TipoCliente;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Tymon\JWTAuth\Facades\JWTAuth;
use Carbon\Carbon;
use App\Traits\UsesObjectStorage;
use App\Traits\WhatsappTrait;
use App\Models\ContenedorCotizacionProveedor;
use App\Jobs\NotificarRecepcionBodegaJob;
use App\Jobs\SendInspectionMediaJob;
use App\Services\CargaConsolidada\CargaConsolidadaCacheService;
use App\Services\CargaConsolidada\ReminderInicialWhatsappService;
use App\Jobs\ForceSendRotuladoJob;
use App\Services\CargaConsolidada\RotuladoDescargaService;
use App\Jobs\SendRecordatorioDatosProveedorJob;
use App\Models\ContenedorCotizacion;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Dompdf\Dompdf;
use Dompdf\Options;
use ZipArchive;
use Exception;
use App\Models\CargaConsolidada\Contenedor;
use Illuminate\Support\Str;
use App\Traits\UserGroupsTrait;
use App\Traits\FileTrait;
use App\Support\Storage\LegacyInspectionAssets;
use App\Support\Storage\StoragePathSanitizer;
use App\Support\WhatsApp\CoordinacionWhatsappPayload;
use App\Support\Organizacion\OrganizacionPortalUrls;
use App\Support\BrandLogoPaths;
use Maatwebsite\Excel\Facades\Excel;
use App\Exports\EmbarqueExport;
use App\Services\Organizacion\OrganizacionMensajeriaService;
use App\Models\CargaConsolidada\DocumentacionFile;
use App\Models\CargaConsolidada\DocumentacionFolder;
use App\Models\CargaConsolidada\CotizacionDocumentacion;
use App\Events\CotizacionChinaContacted;
use App\Events\CotizacionChinaReceived;
use App\Events\CotizacionChinaInspected;
use App\Models\Notificacion;
use App\Services\CargaConsolidada\SeguimientoConsolidadoDriveCellRepository;
use App\Services\CargaConsolidada\SeguimientoConsolidadoDriveService;
use App\Services\CargaConsolidada\Clientes\ExcelConfirmacionFormService;
use App\Support\CargaConsolidada\ClientesVisibility;
use App\Support\CargaConsolidada\DocumentStatusSync;

/**
 * @OA\Tag(
 *     name="Proveedores",
 *     description="Gestión de proveedores en cotizaciones"
 * )
 */
class CotizacionProveedorController extends Controller
{
    use UsesObjectStorage;
    use WhatsappTrait;
    use UserGroupsTrait;
    use FileTrait;
    const DOCUMENTATION_PATH = 'documentation';
    const INSPECTION_PATH = 'inspection';
    private $providerOrderStatus = [
        "NC" => 0,
        "C" => 1,
        "R" => 2,
        "NS" => 3,
        "INSPECTION" => 4,
        'LOADED' => 5,
        'NO LOADED' => 6
    ];
    private $providerCoordinacionOrderStatus = [
        "ROTULADO" => 0,
        'DATOS PROVEEDOR' => 1,
        'COBRANDO' => 2,
        'INSPECCIONADO' => 3,
        'RESERVADO' => 4,
        'NO RESERVADO' => 5,
        'EMBARCADO' => 6,
        'NO EMBARCADO' => 7,
    ];
    private $STATUS_NOT_CONTACTED = "NC";
    private $STATUS_CONTACTED = "C";
    private $STATUS_RECIVED = "R";
    private $STATUS_NOT_SELECTED = "NS";
    private $STATUS_INSPECTION = "INSPECTION";
    private $STATUS_LOADED = "LOADED";
    private $STATUS_NO_LOADED = "NO LOADED";
    private $STATUS_ROTULADO = "ROTULADO";
    private $STATUS_DATOS_PROVEEDOR = "DATOS PROVEEDOR";
    private $STATUS_COBRANDO = "COBRANDO";
    private $STATUS_INSPECCIONADO = "INSPECCIONADO";
    private $STATUS_RESERVADO = "RESERVADO";
    private $STATUS_NO_RESERVADO = "NO RESERVADO";
    private $STATUS_EMBARCADO = "EMBARCADO";
    private $STATUS_NO_EMBARCADO = "NO EMBARCADO";
    private $table_pais = "pais";
    private $table_contenedor_steps = "contenedor_consolidado_order_steps";
    private $table_contenedor_cotizacion = "contenedor_consolidado_cotizacion";
    private $table_contenedor_cotizacion_crons = "contenedor_consolidado_cotizacion_crons";
    private $table_contenedor_cotizacion_proveedores = "contenedor_consolidado_cotizacion_proveedores";
    private $table_contenedor_documentacion_files = "contenedor_consolidado_documentacion_files";
    private $table_contenedor_documentacion_folders = "contenedor_consolidado_documentacion_folders";
    private $table_contenedor_tipo_cliente = "contenedor_consolidado_tipo_cliente";
    private $table_contenedor_cotizacion_documentacion = "contenedor_consolidado_cotizacion_documentacion";
    private $table_contenedor_almacen_documentacion = "contenedor_consolidado_almacen_documentacion";
    private $table_contenedor_almacen_inspection = "contenedor_consolidado_almacen_inspection";
    private $table_conteneodr_proveedor_estados_tracking = "contenedor_proveedor_estados_tracking";
    private $roleCotizador = "Cotizador";
    private $roleCoordinacion = "Coordinación";
    private $roleContenedorAlmacen = "ContenedorAlmacen";
    private $roleCatalogoChina = "CatalogoChina";
    private $rolesChina = ["CatalogoChina", "ContenedorAlmacen"];
    private $roleDocumentacion = "Documentacion";
    private $aNewContainer = "new-container";
    private $aNewConfirmado = "new-confirmado";
    private $aNewCotizacion = "new-cotizacion";
    private $cambioEstadoProveedor = "cambio-estado-proveedor";
    private $table_contenedor_cotizacion_final = "contenedor_consolidado_cotizacion_final";
    /**
     * @OA\Get(
     *     path="/carga-consolidada/cotizaciones-proveedores/contenedor/{idContenedor}",
     *     tags={"Proveedores"},
     *     summary="Obtener cotizaciones con proveedores",
     *     description="Lista las cotizaciones con sus proveedores por contenedor",
     *     operationId="getContenedorCotizacionProveedores",
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(name="idContenedor", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="estado_china", in="query", @OA\Schema(type="string")),
     *     @OA\Parameter(name="estado_coordinacion", in="query", @OA\Schema(type="string")),
     *     @OA\Parameter(name="estado_cotizador", in="query", @OA\Schema(type="string")),
     *     @OA\Parameter(name="search", in="query", @OA\Schema(type="string")),
     *     @OA\Parameter(name="page", in="query", @OA\Schema(type="integer")),
     *     @OA\Parameter(name="limit", in="query", @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Cotizaciones obtenidas exitosamente"),
     *     @OA\Response(response=401, description="No autenticado")
     * )
     *
     * Obtener cotizaciones con proveedores por contenedor
     */
    public function getContenedorCotizacionProveedores(Request $request, $idContenedor)
    {
        try {
            // Obtener usuario autenticado
            $user = JWTAuth::parseToken()->authenticate();
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Usuario no autenticado'
                ], 401);
            }

            $rol = $user->getNombreGrupo();

            if (!Contenedor::where('id', $idContenedor)->exists()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Contenedor no encontrado'
                ], 404);
            }

            $estadoChina = $request->estado_china ?? 'todos';
            $search = $request->search ?? '';
            $idCotizacion = $request->input('idCotizacion', $request->input('id_cotizacion'));
            // Compatibilidad con ambos nombres de parámetros
            $page = $request->input('page', $request->input('currentPage', 1));
            $perPage = $request->input('limit', $request->input('itemsPerPage', 100));
            $query = DB::table('contenedor_consolidado_cotizacion AS main')
                ->select([
                    'main.*',
                    'U.No_Nombres_Apellidos'
                ])

                ->leftJoin('contenedor_consolidado_tipo_cliente AS TC', 'TC.id', '=', 'main.id_tipo_cliente')
                ->leftJoin('usuario AS U', 'U.ID_Usuario', '=', 'main.id_usuario')
                ->where('main.id_contenedor', $idContenedor)
                ->whereNull('main.deleted_at')
                ->whereRaw('NOT EXISTS (SELECT 1 FROM calculadora_importacion ci WHERE ci.id_cotizacion = main.id AND ci.estado = ?)', ['PENDIENTE']);

            if (!empty($search)) {
                $this->filtrarBusquedaEmbarque($query, $search);
            }
            if (!empty($idCotizacion)) {
                $query->where('main.id', $idCotizacion);
            }
            if ($request->has('estado_coordinacion') || $request->has('estado_china')) {
                $query->whereExists(function ($sub) use ($request) {
                    $sub->select(DB::raw(1))
                        ->from('contenedor_consolidado_cotizacion_proveedores as proveedores')
                        ->whereRaw('proveedores.id_cotizacion = main.id');

                    // Usar OR en lugar de AND para que coincida con la lógica del CotizacionController
                    $sub->where(function ($q) use ($request) {
                        if ($request->has('estado_coordinacion') && $request->estado_coordinacion != 'todos') {
                            $q->where('proveedores.estados', $request->estado_coordinacion);
                        }
                        if ($request->has('estado_china') && $request->estado_china != 'todos') {
                            $q->orWhereIn('proveedores.estados_proveedor', \App\Support\CargaConsolidada\FiltroEstadoProveedor::valores($request->estado_china));
                        }
                    });
                });
            }
            if ($request->has('estado_cotizador') && $request->estado_cotizador != 'todos') {
                $query->where('main.estado_cotizador', $request->estado_cotizador);
            }


            switch ($rol) {
                case Usuario::ROL_SOCIO:
                    break;

                case Usuario::ROL_COTIZADOR:
                    if (!Usuario::cotizadorVeProspectosDeTodos($user->getIdUsuario())) {
                        $query->where('main.id_usuario', $user->getIdUsuario());
                    }

                    break;

                case Usuario::ROL_DOCUMENTACION:
                    $query->where('main.estado_cotizador', 'CONFIRMADO');
                    break;

                case Usuario::ROL_COORDINACION:
                case Usuario::ROL_CONTABILIDAD:
                case Usuario::ROL_COORDINADOR_GENERAL:
                case Usuario::ROL_JEFE_IMPORTACION:
                case Usuario::JEFE_MARKETING:
                    $query->where('main.estado_cotizador', 'CONFIRMADO');
                    break;
                case Usuario::ROL_ALMACEN_CHINA:
                case Usuario::ROL_ENCARGADO_CHINA:
                    // Cotizador confirmado o resumen del socio (estado_resumen).
                    ClientesVisibility::applyConfirmadoParaBd($query, 'main');
                    break;
            }

            // Aplicar filtro whereNull después de los filtros de rol, igual que en CotizacionController
            $query->whereNull('main.id_cliente_importacion');

            $sortMap = [
                'id' => 'main.id',
                'nombre' => 'main.nombre',
            ];
            $sortField = $request->input('sort_by', 'id');
            $sortColumn = isset($sortMap[$sortField]) ? $sortMap[$sortField] : 'main.id';
            $sortOrder = strtolower((string) $request->input('sort_order', 'asc')) === 'desc' ? 'desc' : 'asc';
            $query->orderBy($sortColumn, $sortOrder);
            Log::info($query->toSql());
            // Ejecutar consulta con paginación
            $data = $query->paginate($perPage, ['*'], 'page', $page);
            $estadoChina = $request->estado_china;
            $items = $data->items();
            $cotizacionIds = collect($items)->pluck('id')->filter()->unique()->values();

            $proveedoresPorCotizacion = collect();
            if ($cotizacionIds->isNotEmpty()) {
                $proveedoresPorCotizacion = DB::table('contenedor_consolidado_cotizacion_proveedores')
                    ->whereIn('id_cotizacion', $cotizacionIds)
                    ->select([
                        'id',
                        'qty_box',
                        'qty_pallet_china',
                        'peso',
                        'peso_china',
                        'id_cotizacion',
                        'cbm_total',
                        'cbm_imo',
                        'supplier',
                        'code_supplier',
                        'estados_proveedor',
                        'estados',
                        'supplier_phone',
                        'cbm_total_china',
                        'qty_box_china',
                        'products',
                        'estado_china',
                        'arrive_date_china',
                        'arrive_date',
                        'send_rotulado_status',
                        'tipo_rotulado'
                    ])
                    ->orderBy('id')
                    ->get()
                    ->groupBy('id_cotizacion');
            }

            // Procesar datos para el frontend
            $dataProcessed = collect($items)->map(function ($item) use ($user, $estadoChina, $rol, $search, $proveedoresPorCotizacion) {
                $proveedoresQuery = ($proveedoresPorCotizacion->get($item->id) ?? collect())
                    ->values()
                    ->all();

                // Convertir a array asociativo y agregar id_proveedor
                $proveedores = array_map(function ($proveedor) {
                    $proveedorArray = (array)$proveedor;
                    $proveedorArray['id_proveedor'] = $proveedorArray['id'];
                    return $proveedorArray;
                }, $proveedoresQuery);

                // Forzar que siempre sea un array indexado numéricamente
                $proveedores = array_values($proveedores);

                // Filtrar proveedores por estado_china si es necesario
                if (Usuario::esRolAlmacenChina($rol) && \App\Support\CargaConsolidada\FiltroEstadoProveedor::valores($estadoChina) !== []) {
                    $proveedores = array_filter($proveedores, function ($proveedor) use ($estadoChina) {
                        return in_array($proveedor['estados_proveedor'] ?? '', \App\Support\CargaConsolidada\FiltroEstadoProveedor::valores($estadoChina), true);
                    });
                    // Reindexar después del filtro para mantener índices secuenciales
                    $proveedores = array_values($proveedores);
                }

                $cbmTotalChina = 0;
                $cbmTotalPeru = 0;

                foreach ($proveedores as $proveedor) {
                    if (is_numeric($proveedor['cbm_total_china'] ?? null)) {
                        $cbmTotalChina += $proveedor['cbm_total_china'];
                    }
                    if (is_numeric($proveedor['cbm_total'] ?? null)) {
                        $cbmTotalPeru += $proveedor['cbm_total'];
                    }
                    if (is_numeric($proveedor['cbm_imo'] ?? null)) {
                        $cbmTotalPeru += $proveedor['cbm_imo'];
                    }
                }

                return [
                    'id' => $item->id,
                    'id_contenedor' => $item->id_contenedor,
                    'id_usuario' => $item->id_usuario,
                    'id_contenedor_pago' => $item->id_contenedor_pago,
                    'id_tipo_cliente' => $item->id_tipo_cliente,
                    'nombre' => $item->nombre,
                    'telefono' => $item->telefono,
                    'estado_cotizador' => $item->estado_cotizador,
                    'fecha_confirmacion' => $item->fecha_confirmacion,
                    'No_Nombres_Apellidos' => $item->No_Nombres_Apellidos,
                    'proveedores' => $proveedores, // Proveedores ya filtrados
                    'totales' => [
                        'cbm_total_china' => $cbmTotalChina,
                        'cbm_total_peru' => $cbmTotalPeru
                    ],

                ];
            })->filter()->values();



            // Obtener opciones de filtro

            return response()->json([
                'success' => true,
                'data' => $dataProcessed,
                'pagination' => [
                    'current_page' => $data->currentPage(),
                    'last_page' => $data->lastPage(),
                    'per_page' => $data->perPage(),
                    'total' => $data->total(),
                    'from' => $data->firstItem(),
                    'to' => $data->lastItem(),
                ],

            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al obtener cotizaciones con proveedores',
                'error' => $e->getMessage()
            ], 500);
        }
    }
    public function getContenedorCotizacionProveedoresByUuid($uuid)
    {
        try {
            Log::info('uuid: ' . $uuid);
            // Buscar la cotización por UUID
            $cotizacion = DB::table('contenedor_consolidado_cotizacion AS main')
                ->select([
                    'main.*',
                    'U.No_Nombres_Apellidos'
                ])
                ->leftJoin('contenedor_consolidado_tipo_cliente AS TC', 'TC.id', '=', 'main.id_tipo_cliente')
                ->leftJoin('usuario AS U', 'U.ID_Usuario', '=', 'main.id_usuario')
                ->where('main.uuid', $uuid)
                ->first();

            if (!$cotizacion) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cotización no encontrada'
                ], 404);
            }

            // Obtener proveedores de la cotización
            $proveedoresQuery = DB::table('contenedor_consolidado_cotizacion_proveedores')
                ->where('id_cotizacion', $cotizacion->id)
                ->select([
                    'id',
                    'qty_box',
                    'qty_pallet_china',
                    'peso',
                    'peso_china',
                    'id_cotizacion',
                    'cbm_total',
                    'cbm_imo',
                    'supplier',
                    'code_supplier',
                    'estados_proveedor',
                    'estados',
                    'supplier_phone',
                    'cbm_total_china',
                    'qty_box_china',
                    'products',
                    'estado_china',
                    'arrive_date_china',
                    'arrive_date',
                    'send_rotulado_status'
                ])
                ->orderBy('id')
                ->get()
                ->toArray();

            // Convertir a array asociativo y agregar id_proveedor
            $proveedores = array_map(function ($proveedor) {
                $proveedorArray = (array)$proveedor;
                $proveedorArray['id_proveedor'] = $proveedorArray['id'];
                return $proveedorArray;
            }, $proveedoresQuery);

            // Forzar que siempre sea un array indexado numéricamente
            $proveedores = array_values($proveedores);

            $cbmTotalChina = 0;
            $cbmTotalPeru = 0;

            foreach ($proveedores as $proveedor) {
                if (is_numeric($proveedor['cbm_total_china'] ?? null)) {
                    $cbmTotalChina += $proveedor['cbm_total_china'];
                }
                if (is_numeric($proveedor['cbm_total'] ?? null)) {
                    $cbmTotalPeru += $proveedor['cbm_total'];
                }
                if (is_numeric($proveedor['cbm_imo'] ?? null)) {
                    $cbmTotalPeru += $proveedor['cbm_imo'];
                }
            }

            $dataProcessed = [
                'id' => $cotizacion->id,
                'id_contenedor' => $cotizacion->id_contenedor,
                'id_usuario' => $cotizacion->id_usuario,
                'id_contenedor_pago' => $cotizacion->id_contenedor_pago,
                'id_tipo_cliente' => $cotizacion->id_tipo_cliente,
                'nombre' => $cotizacion->nombre,
                'telefono' => $cotizacion->telefono,
                'estado_cotizador' => $cotizacion->estado_cotizador,
                'fecha_confirmacion' => $cotizacion->fecha_confirmacion,
                'No_Nombres_Apellidos' => $cotizacion->No_Nombres_Apellidos,
                'uuid' => $cotizacion->uuid,
                'proveedores' => $proveedores,
                'totales' => [
                    'cbm_total_china' => $cbmTotalChina,
                    'cbm_total_peru' => $cbmTotalPeru
                ],
            ];

            return response()->json([
                'success' => true,
                'data' => $dataProcessed
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al obtener cotización por UUID',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    public function updateContenedorCotizacionProveedoresByUuid($uuid, Request $request)
    {

        try {
            $cotizacion = DB::table('contenedor_consolidado_cotizacion')
                ->where('uuid', $uuid)
                ->whereNull('deleted_at')
                ->first();
            if (!$cotizacion) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cotización no encontrada'
                ], 404);
            }

            // Obtener todos los proveedores de la cotización para verificar el estado
            $todosProveedores = DB::table('contenedor_consolidado_cotizacion_proveedores')
                ->where('id_cotizacion', $cotizacion->id)
                ->get();

            $proveedoresActualizados = [];
            $proveedoresPendientes = [];

            foreach ($request->proveedores as $proveedorData) {
                $proveedor = DB::table('contenedor_consolidado_cotizacion_proveedores')
                    ->where('id', $proveedorData['id'])
                    ->where('id_cotizacion', $cotizacion->id)
                    ->first();
                if (!$proveedor) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Proveedor no encontrado'
                    ], 404);
                }

                // Actualizar usando update() en lugar de save() para consultas de tabla
                DB::table('contenedor_consolidado_cotizacion_proveedores')
                    ->where('id', $proveedor->id)
                    ->update([
                        'supplier_phone' => $proveedorData['supplier_phone'],
                        'supplier' => $proveedorData['supplier'],
                        'estados' => $this->STATUS_DATOS_PROVEEDOR,
                        'estados_proveedor' => $this->STATUS_NOT_CONTACTED
                    ]);

                // Actualizar tracking siguiendo el patrón correcto
                $ahora = now();

                // Obtener el registro más reciente del tracking
                $trackingActual = DB::table($this->table_conteneodr_proveedor_estados_tracking)
                    ->where('id_proveedor', $proveedor->id)
                    ->where('id_cotizacion', $cotizacion->id)
                    ->orderBy('created_at', 'desc')
                    ->orderBy('id', 'desc')
                    ->first();

                if ($trackingActual) {
                    // Actualizar el registro existente con updated_at
                    DB::table($this->table_conteneodr_proveedor_estados_tracking)
                        ->where('id', $trackingActual->id)
                        ->update(['updated_at' => $ahora]);
                }

                // Insertar nuevo registro con el estado DATOS PROVEEDOR
                DB::table($this->table_conteneodr_proveedor_estados_tracking)
                    ->insert([
                        'id_proveedor' => $proveedor->id,
                        'id_cotizacion' => $cotizacion->id,
                        'estado' => $this->STATUS_DATOS_PROVEEDOR,
                        'created_at' => $ahora,
                        'updated_at' => $ahora
                    ]);

                $proveedoresActualizados[] = $proveedor->id;
            }

            // Verificar qué proveedores quedan pendientes DESPUÉS de actualizar
            // Necesitamos obtener los proveedores actualizados de la base de datos
            $proveedoresActualizadosDB = DB::table('contenedor_consolidado_cotizacion_proveedores')
                ->where('id_cotizacion', $cotizacion->id)
                ->get();

            foreach ($proveedoresActualizadosDB as $proveedor) {
                if ($proveedor->estados !== $this->STATUS_DATOS_PROVEEDOR) {
                    $proveedoresPendientes[] = [
                        'id' => $proveedor->id,
                        'code_supplier' => $proveedor->code_supplier
                    ];
                }
            }

            // Preparar mensaje de WhatsApp
            $telefono = $this->formatPhoneNumber($cotizacion->telefono);
            $mensaje = "";
            $tipoMensaje = "";

            if (count($proveedoresPendientes) > 0) {
                // Guardar1: Hay proveedores pendientes
                $mensaje = "Se registró exitosamente los datos de tu proveedor.\n";
                $mensaje .= "Queda pendiente los datos del proveedor:\n";

                foreach ($proveedoresPendientes as $pendiente) {
                    $mensaje .= "• #" . $pendiente['code_supplier'] . "\n";
                    $mensaje .= "----------------------------------------------------------\n";
                }
                $mensaje .= "\nContacta al vendedor y sube los datos faltantes.";
                $tipoMensaje = "guardar1";
                $metaPayload = CoordinacionWhatsappPayload::proveedorInspeccionManual(
                    (string) $telefono,
                    $mensaje,
                    $mensaje
                );
            } else {
                // Guardar2: Todos los proveedores completos
                $mensaje = "Se registró exitosamente los datos de tu proveedor.\n";
                $mensaje .= "Gracias por ayudarnos a hacer mejor nuestro trabajo, el equipo de China se contactará pronto con tu proveedor.";

                $tipoMensaje = "guardar2";
                $metaPayload = CoordinacionWhatsappPayload::proveedorDatosGuardadoCompleto(
                    (string) $telefono,
                    $mensaje
                );
            }

            // Enviar mensaje de WhatsApp
            $this->setWhatsappFlujo('datos_proveedor');
            $resultadoWhatsApp = $this->sendMessage(
                $mensaje,
                $telefono,
                0,
                'consolidado',
                $metaPayload
            );

            Log::info('Mensaje de WhatsApp enviado para actualización de proveedores', [
                'cotizacion_id' => $cotizacion->id,
                'uuid' => $uuid,
                'telefono' => $telefono,
                'tipo_mensaje' => $tipoMensaje,
                'proveedores_actualizados' => count($proveedoresActualizados),
                'proveedores_pendientes' => count($proveedoresPendientes),
                'resultado_whatsapp' => $resultadoWhatsApp
            ]);

            // DB::table no dispara Observer: refrescar Excel (sale de URGENCIA "sin datos" → entra a CONTACTAR).
            if (count($proveedoresActualizados) > 0 && !empty($cotizacion->id_contenedor)) {
                app(SeguimientoConsolidadoDriveService::class)
                    ->queueSyncIfLinkedFromEstadoChange(
                        (int) $cotizacion->id_contenedor,
                        $this->STATUS_DATOS_PROVEEDOR
                    );
            }

            return response()->json([
                'success' => true,
                'message' => 'Proveedores actualizados correctamente',
                'popup_message' => $mensaje,
                'tipo_mensaje' => $tipoMensaje,
                'proveedores_actualizados' => count($proveedoresActualizados),
                'proveedores_pendientes' => count($proveedoresPendientes),
                'whatsapp_enviado' => $resultadoWhatsApp['success'] ?? false
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al actualizar proveedores',
                'error' => $e->getMessage()
            ], 500);
        }
    }
    public function updateEstadoProveedor(Request $request, $idCotizacion, $idProveedor)
    {
        try {
            $user = JWTAuth::parseToken()->authenticate();
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Usuario no autenticado'
                ], 401);
            }

            $request->validate([
                'estado' => 'required|string'
            ]);

            $proveedor = CotizacionProveedor::where('id_cotizacion', $idCotizacion)
                ->where('id', $idProveedor)
                ->first();

            if (!$proveedor) {
                return response()->json([
                    'success' => false,
                    'message' => 'Proveedor no encontrado'
                ], 404);
            }

            $proveedor->estados_proveedor = $request->estado;
            $proveedor->save();

            if ($request->estado === $this->STATUS_RECIVED) {
                $this->promoteContenedorToRecibiendoIfPendiente($proveedor->id_contenedor);
            }

            return response()->json([
                'success' => true,
                'message' => 'Estado actualizado correctamente',
                'data' => $proveedor
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al actualizar estado',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * @OA\Post(
     *     path="/carga-consolidada/cotizaciones-proveedores/proveedor/estado",
     *     tags={"Proveedores"},
     *     summary="Actualizar estado de proveedor",
     *     description="Cambia el estado de la cotización de un proveedor",
     *     operationId="updateEstadoCotizacionProveedor",
     *     security={{"bearerAuth":{}}},
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             required={"id", "estado"},
     *             @OA\Property(property="id", type="integer", description="ID del proveedor"),
     *             @OA\Property(property="estado", type="string", description="Nuevo estado")
     *         )
     *     ),
     *     @OA\Response(response=200, description="Estado actualizado exitosamente"),
     *     @OA\Response(response=404, description="Proveedor no encontrado")
     * )
     *
     * Actualizar estado de cotización proveedor
     */
    public function updateEstadoCotizacionProveedor(Request $request)
    {
        try {
            $idProveedor = $request->id;
            $idCotizacion = CotizacionProveedor::where('id', $idProveedor)->first()->id_cotizacion;
            $idContenedor = Cotizacion::where('id', $idCotizacion)->first()->id_contenedor;
            $estado = $request->estado;

            if (in_array($estado, ["ROTULADO", "RESERVADO", 'COBRANDO'])) {
                DB::table($this->table_contenedor_cotizacion_proveedores)
                    ->where('id_cotizacion', $idCotizacion)
                    ->where(function ($query) {
                        $query->whereNull('estados')
                            ->orWhereIn('estados', [
                                'RESERVADO',
                                'ROTULADO',
                                'COBRANDO',
                                'DATOS PROVEEDOR',
                                'INSPECCIONADO'
                            ]);
                    })
                    ->update(['estados' => $estado]);

                // Actualización específica para el proveedor
                DB::table($this->table_contenedor_cotizacion_proveedores)
                    ->where('id_cotizacion', $idCotizacion)
                    ->where('id', $idProveedor)
                    ->update(['estados' => $estado]);
            }
            // Manejo del estado LOADED
            else if ($estado == "LOADED") {
                // Verificar estado RESERVADO en tracking
                $estadoReservado = DB::table($this->table_conteneodr_proveedor_estados_tracking)
                    ->where('id_cotizacion', $idCotizacion)
                    ->where('estado', 'RESERVADO')
                    ->exists();

                $estadoCliente = $estadoReservado ? "RESERVADO" : "NO RESERVADO";

                // Actualizar estado_cliente en cotización
                DB::table($this->table_contenedor_cotizacion)
                    ->where('id', $idCotizacion)
                    ->update(['estado_cliente' => $estadoCliente]);

                // Actualizar estado del proveedor
                DB::table($this->table_contenedor_cotizacion_proveedores)
                    ->where('id_cotizacion', $idCotizacion)
                    ->where('id', $idProveedor)
                    ->update(['estados_proveedor' => "LOADED"]);

                // Calcular y actualizar volumen_china
                $volumenChina = DB::table($this->table_contenedor_cotizacion_proveedores)
                    ->where('id_cotizacion', $idCotizacion)
                    ->where('estados_proveedor', "LOADED")
                    ->sum(DB::raw('IFNULL(cbm_total_china, 0)'));

                DB::table($this->table_contenedor_cotizacion)
                    ->where('id', $idCotizacion)
                    ->update(['volumen_china' => $volumenChina]);
            }
            // Manejo de estados específicos
            else if (in_array($estado, ["NC", "C", "R", "NS", "NO LOADED", "INSPECTION", 'WAIT', "NP", "WN", "NR"])) {
                DB::table($this->table_contenedor_cotizacion_proveedores)
                    ->where('id_cotizacion', $idCotizacion)
                    ->where('id', $idProveedor)
                    ->update(['estados_proveedor' => $estado]);

                if ($estado === $this->STATUS_RECIVED) {
                    $this->promoteContenedorToRecibiendoIfPendiente($idContenedor);
                }
            }
            // Manejo de otros estados
            else {
                DB::table($this->table_contenedor_cotizacion_proveedores)
                    ->where('id_cotizacion', $idCotizacion)
                    ->where('id', $idProveedor)
                    ->update(['estados' => $estado]);
            }

            // Actualizar tracking siguiendo el patrón correcto
            $ahora = now();

            // Obtener el registro más reciente del tracking
            $trackingActual = DB::table($this->table_conteneodr_proveedor_estados_tracking)
                ->where('id_proveedor', $idProveedor)
                ->where('id_cotizacion', $idCotizacion)
                ->orderBy('created_at', 'desc')
                ->orderBy('id', 'desc')
                ->first();

            if ($trackingActual) {
                // Actualizar el registro existente con updated_at
                DB::table($this->table_conteneodr_proveedor_estados_tracking)
                    ->where('id', $trackingActual->id)
                    ->update(['updated_at' => $ahora]);
            }

            // Insertar nuevo registro con el nuevo estado
            DB::table($this->table_conteneodr_proveedor_estados_tracking)
                ->insert([
                    'id_proveedor' => $idProveedor,
                    'id_cotizacion' => $idCotizacion,
                    'estado' => $estado,
                    'created_at' => $ahora,
                    'updated_at' => $ahora
                ]);



            // Verificar estado RESERVADO y actualizar estado_cliente
            $estadoReservado = DB::table($this->table_conteneodr_proveedor_estados_tracking)
                ->where('id_cotizacion', $idCotizacion)
                ->where('estado', 'RESERVADO')
                ->exists();

            $estadoCliente = $estadoReservado ? "RESERVADO" : "NO RESERVADO";

            DB::table($this->table_contenedor_cotizacion)
                ->where('id', $idCotizacion)
                ->update(['estado_cliente' => $estadoCliente]);

            // DB::table no dispara CotizacionProveedorObserver: invalidar cache HTTP ya.
            app(CargaConsolidadaCacheService::class)->invalidateModule();

            // Llamada al manejador de actualización de cotización
            $data = $this->handlerUpdateCotizacionProveedor($estado, $idProveedor, $idCotizacion);

            app(SeguimientoConsolidadoDriveService::class)
                ->queueSyncIfLinkedFromEstadoChange((int) $idContenedor, (string) $estado);

            return response()->json([
                'success' => true,
                'message' => 'Estado actualizado correctamente',
                'data' => $data
            ]);
        } catch (\Exception $e) {
            Log::error('Error en updateEstadoCotizacionProveedor: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al actualizar estado',
                'error' => $e->getMessage()
            ], 500);
        }
    }
    public function handlerUpdateCotizacionProveedor($estado, $idProveedor, $idCotizacion)
    {
        try {
            // Obtener información básica de la cotización
            $cotizacionInfo = DB::table($this->table_contenedor_cotizacion)
                ->where('id', $idCotizacion)
                ->select('nombre', 'id_contenedor', 'telefono')
                ->first();

            if (!$cotizacionInfo) {
                throw new \Exception("No se encontró la cotización especificada");
            }

            $cliente = $cotizacionInfo->nombre;
            $idContenedor = $cotizacionInfo->id_contenedor;
            $telefono = preg_replace('/\s+/', '', $cotizacionInfo->telefono);
            $this->phoneNumberId = $telefono ? $telefono . '@c.us' : '';

            // Obtener proveedores asociados a la cotización
            $proveedores = DB::table($this->table_contenedor_cotizacion_proveedores)
                ->where('id_cotizacion', $idCotizacion)
                ->select('code_supplier', 'products', 'send_rotulado_status', 'id')
                ->get()
                ->toArray();

            if (empty($proveedores)) {
                throw new \Exception("No se encontraron proveedores para esta cotización");
            }

            // Obtener información del contenedor
            $contenedorInfo = DB::table('carga_consolidada_contenedor')
                ->where('id', $idContenedor)
                ->select('carga')
                ->first();

            if (!$contenedorInfo) {
                throw new \Exception("No se encontró información del contenedor");
            }

            $carga = $contenedorInfo->carga;

            if ($estado == "ROTULADO") {
                return $this->procesarEstadoRotulado($cliente, $carga, $proveedores, $idCotizacion);
            } elseif ($estado == "COBRANDO") {
                return $this->procesarEstadoCobrando($idProveedor, $idCotizacion, $carga);
            }

            return "success";
        } catch (\Exception $e) {
            Log::error("Error en handlerUpdateCotizacionProveedor: " . $e->getMessage());
            return ['status' => "error", 'message' => $e->getMessage()];
        }
    }
    /**
     * Procesar estado de rotulado para proveedores
     *
     * @param string $cliente
     * @param string $carga
     * @param array $proveedores
     * @param int $idCotizacion
     * @return \Illuminate\Http\Response
     * @throws Exception
     */
    protected function procesarEstadoRotulado($cliente, $carga, $proveedores, $idCotizacion)
    {
        DB::beginTransaction();
        try {
            // Asegurar que $proveedores sea un array
            $proveedores = collect($proveedores)->map(function ($proveedor) {
                // Convertir objetos stdClass a arrays
                return is_object($proveedor) ? (array) $proveedor : $proveedor;
            })->toArray();

            Log::info($proveedores);

            // Procesar plantilla de bienvenida
            $htmlWelcomePath = public_path('assets/templates/Welcome_Consolidado_Template.html');
            if (!file_exists($htmlWelcomePath)) {
                throw new Exception("No se encontró la plantilla de bienvenida");
            }

            $htmlWelcomeContent = file_get_contents($htmlWelcomePath);
            $htmlWelcomeContent = mb_convert_encoding($htmlWelcomeContent, 'UTF-8', mb_detect_encoding($htmlWelcomeContent));
            $htmlWelcomeContent = str_replace('{{consolidadoNumber}}', $carga, $htmlWelcomeContent);

            // Filtrar proveedores
            $providersHasSended = array_filter($proveedores, function ($proveedor) {
                return ($proveedor['send_rotulado_status'] ?? '') === 'SENDED';
            });
            $providersHasNoSended = array_filter($proveedores, function ($proveedor) {
                return ($proveedor['send_rotulado_status'] ?? '') === 'PENDING';
            });

            if (empty($providersHasNoSended)) {
                throw new Exception("No hay proveedores pendientes de envío");
            }

            // Enviar mensaje de bienvenida si es necesario
            $this->setWhatsappFlujo('rotulado');
            if (count($providersHasSended) == 0) {
                $this->sendWelcome($carga);
            } elseif (count($providersHasSended) > 0 && count($providersHasNoSended) > 0) {
                $nuevoMsg = "Hola 🙋🏻‍♀, te escribe el área de coordinación de Probusiness. 
        
📢 Añadiste un nuevo proveedor en el *Consolidado #${carga}*

*Rotulado: 👇🏼*  
Tienes que indicarle a tu proveedor que las cajas máster 📦 cuenten con un rotulado para 
identificar tus paquetes y diferenciarlas de los demás cuando llegue a nuestro almacén.";
                $this->sendMessage(
                    $nuevoMsg,
                    $this->phoneNumberId,
                    0,
                    'consolidado',
                    CoordinacionWhatsappPayload::rotuladoNuevoProveedor((string) $this->phoneNumberId, (string) $carga, $nuevoMsg)
                );
            }

            // Configurar ZIP
            $zipFileName = storage_path('app/Rotulado.zip');
            $zipDirectory = dirname($zipFileName);

            Log::info('Configurando ZIP: ' . $zipFileName);

            // Asegurar que el directorio existe
            if (!is_dir($zipDirectory)) {
                mkdir($zipDirectory, 0755, true);
                Log::info('Directorio creado: ' . $zipDirectory);
            }

            // Eliminar archivo ZIP existente si existe
            if (file_exists($zipFileName)) {
                unlink($zipFileName);
                Log::info('ZIP anterior eliminado');
            }

            $zip = new ZipArchive();
            $zipResult = $zip->open($zipFileName, ZipArchive::CREATE | ZipArchive::OVERWRITE);
            if ($zipResult !== TRUE) {
                Log::error('No se pudo crear el archivo ZIP. Código de error: ' . $zipResult);
                throw new Exception("No se pudo crear el archivo ZIP. Código: $zipResult");
            }

            Log::info('ZIP creado correctamente');

            // Configuración de DomPDF
            $options = new Options();
            $options->set('isHtml5ParserEnabled', false);
            $options->set('isFontSubsettingEnabled', true);
            $options->set('isRemoteEnabled', true);
            $options->set('isPhpEnabled', true);
            $options->set('chroot', public_path());
            $options->set('defaultFont', 'DejaVu Sans');
            $options->set('defaultMediaType', 'screen');
            $options->set('isFontSubsettingEnabled', false);
            $options->set('debugKeepTemp', false);
            $options->set('debugCss', false);
            $options->set('debugLayout', false);
            $options->set('debugLayoutLines', false);
            $options->set('debugLayoutBlocks', false);
            $options->set('debugLayoutInline', false);
            $options->set('debugLayoutPaddingBox', false);
            $sleepSendMedia = 7;

            $processedProviders = 0;

            // Procesar cada proveedor pendiente
            foreach ($providersHasNoSended as $proveedor) {
                Log::info('Procesando proveedor: ' . json_encode($proveedor));
                $supplierCode = $proveedor['code_supplier'] ?? '';
                $products = $proveedor['products'] ?? '';
                $sleepSendMedia += 1;

                $pdfService = app(\App\Services\CargaConsolidada\RotuladoPdfService::class);
                $cotizacionPdf = Cotizacion::where('id', $idCotizacion)->first();
                $htmlContent = $pdfService->buildHtmlForCotizacion($cliente, $supplierCode, $carga, $cotizacionPdf);

                Log::info('HTML procesado para proveedor: ' . $supplierCode);

                // Generar PDF
                try {
                    Log::info('Iniciando generación de PDF para proveedor: ' . $supplierCode);

                    $pdfContent = $pdfService->renderPdf($htmlContent);

                    Log::info('PDF generado exitosamente');
                } catch (Exception $pdfException) {
                    Log::error('Error generando PDF: ' . $pdfException->getMessage());
                    Log::error('Stack trace: ' . $pdfException->getTraceAsString());
                    throw new Exception('Error generando PDF para proveedor ' . $supplierCode . ': ' . $pdfException->getMessage());
                }

                Log::info('PDF generado para proveedor: ' . $supplierCode . ', tamaño: ' . strlen($pdfContent));

                // Guardar temporalmente
                $tempFilePath = storage_path("app/temp_document_proveedor{$supplierCode}.pdf");
                if (file_exists($tempFilePath)) {
                    unlink($tempFilePath);
                }

                if (file_put_contents($tempFilePath, $pdfContent) === false) {
                    Log::error('No se pudo guardar PDF temporal: ' . $tempFilePath);
                    throw new Exception("No se pudo guardar el PDF temporal");
                }

                Log::info('PDF guardado temporalmente: ' . $tempFilePath);

                try {
                    if (!$zip->addFile($tempFilePath, "Rotulado_{$supplierCode}.pdf")) {
                        Log::error("No se pudo añadir $tempFilePath al ZIP");
                        continue;
                    }

                    Log::info("Archivo añadido al ZIP: Rotulado_{$supplierCode}.pdf");

                    // Enviar documento al proveedor
                    $rotCaption = "Producto: {$products}\nCódigo de proveedor: {$supplierCode}";
                    $this->sendDataItem(
                        $rotCaption,
                        $tempFilePath,
                        $this->phoneNumberId,
                        $sleepSendMedia,
                        "Rotulado_{$supplierCode}.pdf",
                        CoordinacionWhatsappPayload::rotuladoPdfProducto(
                            (string) $this->phoneNumberId,
                            (string) $products,
                            (string) $supplierCode,
                            $tempFilePath,
                            $rotCaption,
                            $sleepSendMedia
                        )
                    );

                    Log::info('Documento enviado por WhatsApp para proveedor: ' . $supplierCode);

                    // Actualizar estado del proveedor
                    CotizacionProveedor::where('id', $proveedorArray['id'] ?? null)
                        ->update(["send_rotulado_status" => "SENDED"]);

                    Log::info('Estado actualizado para proveedor: ' . $supplierCode);

                    $processedProviders++;
                } catch (Exception $e) {
                    Log::error('Error procesando proveedor ' . $supplierCode . ': ' . $e->getMessage());
                    continue;
                } finally {
                    // Limpiar memoria
                    gc_collect_cycles();
                }
            }

            Log::info("Total de proveedores procesados: $processedProviders");

            // Cerrar ZIP
            if (!$zip->close()) {
                Log::error("Error al cerrar el archivo ZIP");
                throw new Exception("Error al cerrar el archivo ZIP");
            }

            Log::info('ZIP cerrado correctamente');

            // Enviar imagen de dirección
            $direccionUrl = public_path('assets/images/Direccion.jpg');
            $sleepSendMedia += 3;
            $dirCaption = '🏽Dile a tu proveedor que envíe la carga a nuestro almacén en China';
            $this->sendMedia(
                $direccionUrl,
                'image/jpg',
                $dirCaption,
                $this->phoneNumberId,
                $sleepSendMedia,
                'consolidado',
                'Direccion_almacen_China.jpeg',
                CoordinacionWhatsappPayload::rotuladoAlmacenChinaImg((string) $this->phoneNumberId, $direccionUrl, $dirCaption, $sleepSendMedia)
            );

            // Ya no se envía pb_rotulado_datos_proveedor_v1 al pedir rotulado.

            // Verificar que el ZIP se generó correctamente
            if (!file_exists($zipFileName)) {
                Log::error("El archivo ZIP no existe después de cerrarlo: $zipFileName");
                throw new Exception("El archivo ZIP no se generó correctamente");
            }

            $fileSize = filesize($zipFileName);
            Log::info("Tamaño del ZIP generado: $fileSize bytes");

            if ($fileSize === false || $fileSize == 0) {
                Log::error("El archivo ZIP está vacío o no se puede leer");
                throw new Exception("El archivo ZIP está vacío");
            }

            DB::commit();
            return response()->download($zipFileName, 'Rotulado.zip');
        } catch (Exception $e) {
            DB::rollBack();
            Log::error('Error en procesarEstadoRotulado: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * El buscador del embarque encuentra al cliente por nombre o por el código
     * de un proveedor, y también la ficha del socio (organización y perfil en clientes).
     *
     * @param \Illuminate\Database\Query\Builder $query
     */
    private function filtrarBusquedaEmbarque($query, $search)
    {
        $like = '%' . trim((string) $search) . '%';
        $query->where(function ($q) use ($like) {
            $q->where('main.nombre', 'LIKE', $like)
                ->orWhere('main.documento', 'LIKE', $like)
                ->orWhere('main.correo', 'LIKE', $like)
                ->orWhereExists(function ($sub) use ($like) {
                    $sub->select(DB::raw(1))
                        ->from('contenedor_consolidado_cotizacion_proveedores as proveedores')
                        ->whereRaw('proveedores.id_cotizacion = main.id')
                        ->where(function ($inner) use ($like) {
                            $inner->where('proveedores.code_supplier', 'LIKE', $like)
                                ->orWhere('proveedores.supplier', 'LIKE', $like);
                        });
                })
                ->orWhereExists(function ($sub) use ($like) {
                    $sub->select(DB::raw(1))
                        ->from('organizacion as org')
                        ->whereRaw('org.ID_Organizacion = main.organizacion_id')
                        ->where('org.tipo_cliente', 'socio')
                        ->where(function ($inner) use ($like) {
                            $inner->where('org.No_Organizacion', 'LIKE', $like)
                                ->orWhere('org.contacto', 'LIKE', $like)
                                ->orWhere('org.correo', 'LIKE', $like)
                                ->orWhere('org.whatsapp', 'LIKE', $like);
                        });
                })
                ->orWhereExists(function ($sub) use ($like) {
                    $sub->select(DB::raw(1))
                        ->from('clientes as cli')
                        ->whereRaw('cli.id = main.id_cliente')
                        ->where(function ($inner) use ($like) {
                            $inner->where('cli.nombre', 'LIKE', $like)
                                ->orWhere('cli.documento', 'LIKE', $like)
                                ->orWhere('cli.ruc', 'LIKE', $like)
                                ->orWhere('cli.empresa', 'LIKE', $like)
                                ->orWhere('cli.correo', 'LIKE', $like);
                        });
                });
        });
    }

    /**
     * @param Cotizacion $cotizacion
     * @return \Illuminate\Http\JsonResponse|null
     */
    private function respuestaRotuladoDeshabilitado($cotizacion)
    {
        $orgId = (int) $cotizacion->getAttribute('organizacion_id');
        if ($orgId <= 0) {
            $orgId = OrganizacionMensajeriaService::ID_ORGANIZACION_ADMIN;
        }
        if (app(OrganizacionMensajeriaService::class)->rotuladoHabilitado($orgId)) {
            return null;
        }

        return response()->json([
            'success' => false,
            'message' => 'Los envíos de rotulado están deshabilitados para esta organización.',
        ], 403);
    }

    /**
     * Org socio sin Meta propio: en vez de enviar por WhatsApp se devuelve un ZIP para descargar.
     *
     * @param Cotizacion $cotizacion
     * @param array $idsProveedores
     * @return \Illuminate\Http\JsonResponse|null null si no aplica (flujo normal por WhatsApp)
     */
    private function respuestaRotuladoDescarga($cotizacion, $idsProveedores)
    {
        $descarga = app(RotuladoDescargaService::class);
        if (!$descarga->aplicaDescarga($descarga->organizacionIdDeCotizacion($cotizacion))) {
            return null;
        }

        try {
            $contenedor = Contenedor::find($cotizacion->id_contenedor);
            if (!$contenedor) {
                return response()->json(['success' => false, 'message' => 'Contenedor no encontrado'], 404);
            }
            $zip = $descarga->generar($cotizacion, (array) $idsProveedores, $contenedor);

            return response()->json([
                'success' => true,
                'message' => 'Esta organización no tiene WhatsApp (Meta) configurado: se descargarán los archivos de rotulado.',
                'data' => [
                    'download_url' => $zip['url'],
                    'filename' => $zip['filename'],
                    'proveedores_count' => $zip['proveedores'],
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('[ROTULADO_DESCARGA] Error en respuestaRotuladoDescarga: ' . $e->getMessage(), [
                'id_cotizacion' => $cotizacion->id,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'No se pudieron generar los archivos de rotulado: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * En orgs socio, solo se puede pasar a rotulado si la cotización está confirmada.
     *
     * @param \App\Models\CargaConsolidada\Cotizacion $cotizacion
     * @return \Illuminate\Http\JsonResponse|null
     */
    private function respuestaRotuladoRequiereConfirmado($cotizacion)
    {
        $orgId = (int) $cotizacion->getAttribute('organizacion_id');
        if ($orgId <= 0 && $cotizacion->id_contenedor) {
            $contenedor = Contenedor::find($cotizacion->id_contenedor);
            $orgId = $contenedor ? (int) $contenedor->getAttribute('organizacion_id') : 0;
        }
        if ($orgId === Usuario::ID_ORGANIZACION_ADMIN || $orgId <= 0) {
            return null;
        }

        $estadoResumen = strtoupper(trim((string) $cotizacion->getAttribute('estado_resumen')));
        $estadoCotizador = strtoupper(trim((string) $cotizacion->getAttribute('estado_cotizador')));
        if ($estadoResumen === 'CONFIRMADO' || $estadoCotizador === 'CONFIRMADO') {
            return null;
        }

        return response()->json([
            'success' => false,
            'message' => 'La cotización debe estar confirmada para cambiar a rotulado.',
        ], 422);
    }

    /**
     * Guarda tipo_rotulado elegido en el modal (General = rotulado) antes de encolar el envío.
     *
     * @param int $idCotizacion
     * @param array $proveedores
     * @return array
     */
    private function persistirTipoRotuladoProveedores($idCotizacion, $proveedores)
    {
        $tiposValidos = array(
            'pendiente',
            'rotulado',
            'calzado',
            'ropa',
            'ropa_interior',
            'maquinaria',
            'movilidad_personal',
        );
        $idsProveedores = array();

        foreach ((array) $proveedores as $proveedor) {
            $row = is_object($proveedor) ? (array) $proveedor : $proveedor;
            if (empty($row['id'])) {
                continue;
            }

            $idProveedor = (int) $row['id'];
            $idsProveedores[] = $idProveedor;

            $tipoRaw = isset($row['tipo_rotulado']) ? $row['tipo_rotulado'] : '';
            if (is_array($tipoRaw)) {
                $tipoRaw = isset($tipoRaw['value']) ? $tipoRaw['value'] : '';
            }
            $tipo = strtolower(trim(str_replace(' ', '_', (string) $tipoRaw)));
            if ($tipo === 'general') {
                $tipo = 'rotulado';
            }
            if ($tipo === '' || !in_array($tipo, $tiposValidos, true)) {
                continue;
            }

            $model = CotizacionProveedor::where('id', $idProveedor)
                ->where('id_cotizacion', $idCotizacion)
                ->first();
            if (!$model) {
                continue;
            }

            $model->tipo_rotulado = $tipo;
            $model->save();
        }

        return $idsProveedores;
    }

    /**
     * Procesar estado de rotulado usando Job asíncrono
     *
     * @param string $cliente
     * @param string $carga
     * @param array $proveedores
     * @param int $idCotizacion
     * @return \Illuminate\Http\JsonResponse
     * @throws Exception
     */
    protected function procesarEstadoRotuladoJob($cliente, $carga, $proveedores, $idCotizacion, $total_movilidad_personal = 0)
    {
        try {
            $cotizacion = Cotizacion::where('id', $idCotizacion)->first();
            if (!$cotizacion) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cotización no encontrada',
                ], 404);
            }

            $bloqueadoConfirmado = $this->respuestaRotuladoRequiereConfirmado($cotizacion);
            if ($bloqueadoConfirmado) {
                return $bloqueadoConfirmado;
            }

            $idsProveedores = $this->persistirTipoRotuladoProveedores($idCotizacion, $proveedores);

            $descarga = $this->respuestaRotuladoDescarga($cotizacion, $idsProveedores);
            if ($descarga) {
                return $descarga;
            }

            $bloqueado = $this->respuestaRotuladoDeshabilitado($cotizacion);
            if ($bloqueado) {
                return $bloqueado;
            }

            $idContenedor = $cotizacion->id_contenedor;
            $carga = Contenedor::where('id', $idContenedor)->first()->carga;

            // Obtener dominio del frontend
            $domain = WhatsappTrait::getCurrentRequestDomain();

            ForceSendRotuladoJob::dispatch($idCotizacion, $idsProveedores, $idContenedor, $domain)->onQueue('importaciones');

            Log::info('ForceSendRotuladoJob dispatchado desde send-rotulado (SendRotuladoJob abandoned)');

            return response()->json([
                'success' => true,
                'message' => 'Procesamiento de rotulado iniciado',
                'data' => [
                    'cliente' => $cliente,
                    'carga' => $carga,
                    'proveedores_count' => count($proveedores)
                ]
            ]);
        } catch (\Exception $e) {
            Log::error('Error en procesarEstadoRotuladoJob: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Error al procesar rotulado',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Procesar estado de cobranza para proveedor
     *
     * @param int $idProveedor
     * @param int $idCotizacion
     * @param string $carga
     * @return string
     * @throws ExceptionASJKASASJKAS
     */
    protected function procesarEstadoCobrando($idProveedor, $idCotizacion, $carga)
    {
        try {
            // Obtener información del proveedor
            $proveedorInfo = CotizacionProveedor::findOrFail($idProveedor);

            $supplierCode = $proveedorInfo->code_supplier;
            $idCotizacion = $proveedorInfo->id_cotizacion;

            // Obtener información de la cotización
            $cotizacionInfo = Cotizacion::findOrFail($idCotizacion);

            $volumen = $cotizacionInfo->volumen;
            $valorCot = $cotizacionInfo->monto;
            $idContenedor = $cotizacionInfo->id_contenedor;

            // Obtener fecha de cierre
            $contenedor = CargaConsolidadaContenedor::findOrFail($idContenedor);
            $fechaCierre = $contenedor->f_cierre;

            $fCierre = \Carbon\Carbon::parse($fechaCierre)->locale('es')->format('d F');
            $meses = [
                'January' => 'Enero',
                'February' => 'Febrero',
                'March' => 'Marzo',
                'April' => 'Abril',
                'May' => 'Mayo',
                'June' => 'Junio',
                'July' => 'Julio',
                'August' => 'Agosto',
                'September' => 'Septiembre',
                'October' => 'Octubre',
                'November' => 'Noviembre',
                'December' => 'Diciembre'
            ];
            $fCierre = strtr($fCierre, $meses);

            // Obtener información del cliente
            $clienteInfo = Cotizacion::findOrFail($idCotizacion);

            $telefono = preg_replace('/\s+/', '', $clienteInfo->telefono);
            $phoneNumberId = $telefono ? $telefono . '@c.us' : '';

            // Construir y enviar mensaje
            // Calcular suma y conteo de pagos del concepto LOGISTICA para esta cotización
            try {
                $queryPagos = DB::table('contenedor_consolidado_cotizacion_coordinacion_pagos as P')
                    ->join('cotizacion_coordinacion_pagos_concept as C', 'P.id_concept', '=', 'C.id')
                    ->where('P.id_cotizacion', $idCotizacion)
                    ->where('C.name', 'LOGISTICA');

                $totalPagosLogistica = $queryPagos->sum('P.monto');
                $countPagosLogistica = $queryPagos->count();
            } catch (\Exception $e) {
                Log::warning('Error calculando pagos LOGISTICA (procesarEstadoCobrando): ' . $e->getMessage(), ['id_cotizacion' => $idCotizacion]);
                $totalPagosLogistica = 0;
                $countPagosLogistica = 0;
            }

            $pendiente = (float)($valorCot ?? 0) - (float)$totalPagosLogistica;
            if ($pendiente < 0) {
                $pendiente = 0;
            }
            $anioContenedor = Carbon::parse($fechaCierre)->year;
            $message = "Reserva de espacio:\n" .
                "*Consolidado #" . $carga . "-{$anioContenedor}*\n\n" .
                "Ahora tienes que hacer el pago del CBM preliminar para poder subir su carga en nuestro contenedor.\n\n" .
                "☑ CBM Preliminar: " . $volumen . " cbm\n" .
                "☑ Costo CBM: $" . $valorCot . "\n";

            if (!empty($countPagosLogistica) && $countPagosLogistica > 0) {
                $message .= "☑ Pendiente de pago CBM: $" . number_format($pendiente, 2) . "\n";
            }

            $message .= "☑ Fecha Limite de pago: " . $fCierre . "\n\n" .
                "⚠ Nota: Realizar el pago antes del llenado del contenedor.\n\n" .
                "📦 En caso hubiera variaciones en el cubicaje se cobrará la diferencia en la cotización final.\n\n" .
                "Apenas haga el pago, envíe por este medio para hacer la reserva.";

            $this->setWhatsappFlujo('cobranza');
            $this->sendMessage($message, 'administracion');

            // Enviar imagen de pagos
            $pagosUrl = public_path('assets/images/pagos-full.jpg');
            $this->sendMedia($pagosUrl, 'image/jpg', 'administracion');

            return "success";
        } catch (Exception $e) {
            Log::error('Error en procesarEstadoCobrando: ' . $e->getMessage());
            throw $e;
        }
    }
    /**
     * @OA\Post(
     *     path="/carga-consolidada/cotizaciones-proveedores/proveedor",
     *     tags={"Proveedores"},
     *     summary="Actualizar datos del proveedor",
     *     description="Actualiza la información de un proveedor específico",
     *     operationId="updateProveedorData",
     *     security={{"bearerAuth":{}}},
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             required={"id"},
     *             @OA\Property(property="id", type="integer", description="ID del proveedor"),
     *             @OA\Property(property="supplier", type="string", description="Nombre del proveedor"),
     *             @OA\Property(property="supplier_phone", type="string", description="Teléfono del proveedor"),
     *             @OA\Property(property="cbm_total_china", type="number"),
     *             @OA\Property(property="qty_box_china", type="integer")
     *         )
     *     ),
     *     @OA\Response(response=200, description="Proveedor actualizado exitosamente"),
     *     @OA\Response(response=404, description="Proveedor no encontrado")
     * )
     *
     * Actualizar datos del proveedor
     */
    public function updateProveedorData(Request $request)
    {
        try {
            $idProveedor = $request->id;
            $data = $request->all();
            $user = JWTAuth::parseToken()->authenticate();
            Log::info('user: ' . json_encode($user));
            Log::info('role: ' . $user->getNombreGrupo());
            //LOG DATA
            Log::info('data: ' . json_encode($data));
            $proveedor = CotizacionProveedor::where('id', $idProveedor)
                ->first();

            if (!$proveedor) {
                return response()->json([
                    'success' => false,
                    'message' => 'Proveedor no encontrado'
                ], 404);
            }
            $user = JWTAuth::parseToken()->authenticate();
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Usuario no autenticado'
                ], 401);
            }
            $estado = $proveedor->estados;
            $estadoProveedor = $proveedor->estados_proveedor;
            $avisarMedicionActualizada = false;
            $idContenedor = $proveedor->id_contenedor;
            $idCotizacion = $proveedor->id_cotizacion;
            $supplierCode = $proveedor->code_supplier;

            // Panel de Seguimiento: cajas y pallets por separado. Los totales siguen el mismo camino de siempre
            // (estados y avisos no cambian); el detalle se guarda al final.
            $recepcionChina = null;
            if (array_key_exists('recepcion', $data)) {
                if (!Usuario::esRolAlmacenChina($user->getNombreGrupo())) {
                    return $this->jsonResponse(false, 'No tienes permiso para registrar medidas de China.', [], 403);
                }
                $detalle = is_string($data['recepcion']) ? json_decode($data['recepcion'], true) : $data['recepcion'];
                unset($data['recepcion']);
                try {
                    $recepcionChina = ChinaReceptionRules::normalize(is_array($detalle) ? $detalle : []);
                } catch (ChinaBillingException $e) {
                    return $this->jsonResponse(false, $e->getMessage(), [], $e->status);
                }
                $data = array_merge($data, ChinaReceptionRules::totals($recepcionChina));
            }

            if ((isset($data['supplier_phone']) || isset($data['supplier']))) {
                $statusToUpdate = $this->providerCoordinacionOrderStatus[$this->STATUS_DATOS_PROVEEDOR] ?? 0;
                $estadoProveedorOrder = $this->providerCoordinacionOrderStatus[$estadoProveedor] ?? 0;
                if ($estadoProveedorOrder < $statusToUpdate) {
                    $proveedor->estados = $this->STATUS_DATOS_PROVEEDOR;
                    $proveedor->estados_proveedor = $this->STATUS_NOT_CONTACTED;
                    $proveedor->supplier_phone = $data['supplier_phone'] ?? null;
                    $proveedor->supplier = $data['supplier'] ?? null;
                    $proveedor->save();

                    // Actualizar tracking siguiendo el patrón correcto
                    $ahora = now();

                    // Obtener el registro más reciente del tracking
                    $trackingActual = DB::table($this->table_conteneodr_proveedor_estados_tracking)
                        ->where('id_proveedor', $idProveedor)
                        ->where('id_cotizacion', $idCotizacion)
                        ->orderBy('created_at', 'desc')
                        ->orderBy('id', 'desc')
                        ->first();

                    if ($trackingActual) {
                        // Actualizar el registro existente con updated_at
                        DB::table($this->table_conteneodr_proveedor_estados_tracking)
                            ->where('id', $trackingActual->id)
                            ->update(['updated_at' => $ahora]);
                    }

                    // Insertar nuevo registro con el estado DATOS PROVEEDOR
                    DB::table($this->table_conteneodr_proveedor_estados_tracking)
                        ->insert([
                            'id_proveedor' => $idProveedor,
                            'id_cotizacion' => $idCotizacion,
                            'estado' => $this->STATUS_DATOS_PROVEEDOR,
                            'created_at' => $ahora,
                            'updated_at' => $ahora
                        ]);
                }


                $this->verifyContainerIsCompleted($idContenedor);
            }
            if (isset($data['code_supplier']) && $user->puedeEditarCodigoProveedor()) {
                $proveedor->code_supplier = $data['code_supplier'];
                $proveedor->save();
            }
            if (
                isset($data['arrive_date_china']) &&
                (!isset($data['qty_box_china']) && !isset($data['cbm_total_china']))
                && Usuario::esRolAlmacenChina($user->getNombreGrupo())
            ) {
                $data['arrive_date_china'] = date('Y-m-d', strtotime(str_replace('/', '-', $data['arrive_date_china'])));
                $estadoProveedorOrder = $this->providerOrderStatus[$estadoProveedor] ?? 0;
                $estadoProvedorToUpdate = $this->providerOrderStatus[$this->STATUS_CONTACTED] ?? 0;
                if ($estadoProveedorOrder < $estadoProvedorToUpdate) {

                    if (\DateTime::createFromFormat('Y-m-d', $data['arrive_date_china']) !== false) {
                        $proveedor->arrive_date_china = $data['arrive_date_china'];
                    } else {
                        return response()->json([
                            'success' => false,
                            'message' => 'La fecha de llegada de china no es válida',
                        ], 422);
                    }


                    //INSERT INTO TABLE contenedor_proveedor_estados_tracking with estado CONTACTED and id_cotizacion and id_proveedor
                    $proveedor->estados_proveedor = $this->STATUS_CONTACTED;
                    $proveedor->save();

                    //conver yyyy-mm-dd to dd de Mes
                    $date = \DateTime::createFromFormat('Y-m-d', $data['arrive_date_china']);
                    $month = $date->format('F');
                    $day = $date->format('d');
                    $months = [
                        'January' => 'Enero',
                        'February' => 'Febrero',
                        'March' => 'Marzo',
                        'April' => 'Abril',
                        'May' => 'Mayo',
                        'June' => 'Junio',
                        'July' => 'Julio',
                        'August' => 'Agosto',
                        'September' => 'Septiembre',
                        'October' => 'Octubre',
                        'November' => 'Noviembre',
                        'December' => 'Diciembre'
                    ];
                    $month = strtr($month, $months);
                    $fecha = $day . ' de ' . $month;
                    $codeSupplier = (string) ($proveedor->code_supplier ?: $supplierCode);
                    $message = 'Hola, hemos contactado a tu proveedor con código ' .
                        $codeSupplier . ' nos comunica que la carga será enviada el ' .
                        $fecha . ',';
                    $cotizacion = Cotizacion::find($idCotizacion);
                    $telefono = $cotizacion->telefono;

                    $telefono = preg_replace('/\s+/', '', $telefono);
                    $this->phoneNumberId = $telefono ? $telefono . '@c.us' : '';
                    if (!empty($cotizacion->organizacion_id)) {
                        $this->setWhatsappOrganizacionId($cotizacion->organizacion_id);
                    }
                    $this->setWhatsappFlujo('arrive_date');
                    $payloadRetraso = CoordinacionWhatsappPayload::retrasoEntrega(
                        (string) $this->phoneNumberId,
                        $codeSupplier,
                        $fecha,
                        $message
                    );
                    $payloadRetraso['id_cotizacion'] = (int) $idCotizacion;
                    $this->queueCoordinacionWhatsApp(
                        $payloadRetraso,
                        'retraso_entrega',
                        'Aviso retraso entrega — ' . $codeSupplier
                    );

                    // Disparar evento de proveedor contactado en China
                    try {
                        $carga = Contenedor::where('id', $idContenedor)->first()->carga;
                        //china contacto al proveedor con codigo de proveedor "codigo"del cliente "nombre" del contenedor "carga" y fecha de llegada "fecha" 
                        $message = "China contacto al proveedor con codigo de proveedor " . $supplierCode . " del cliente " . $cotizacion->nombre . " del contenedor " . $carga . " y fecha de llegada " . $data['arrive_date_china'];
                        CotizacionChinaContacted::dispatch($cotizacion, $proveedor, $supplierCode, $data['arrive_date_china'], $message);

                        // Crear notificaciones en la base de datos para Coordinación y Cotizador
                        $this->crearNotificacionesProveedorContactado($cotizacion, $proveedor, $supplierCode, $carga, $data['arrive_date_china'], $user);
                    } catch (\Exception $e) {
                        Log::error('Error al disparar evento CotizacionChinaContacted: ' . $e->getMessage());
                    }
                }
                $this->verifyContainerIsCompleted($idContenedor);
            }
            if (
                isset($data['qty_box_china']) && isset($data['cbm_total_china'])
                && Usuario::esRolAlmacenChina($user->getNombreGrupo())
            ) {
                $arriveDateProvided = isset($data['arrive_date_china'])
                    && $data['arrive_date_china'] !== null
                    && $data['arrive_date_china'] !== '';

                if ($arriveDateProvided) {
                    $data['arrive_date_china'] = \Carbon\Carbon::parse($data['arrive_date_china'])->format('Y-m-d');
                }

                $estadoProveedorOrder = $this->providerOrderStatus[$estadoProveedor] ?? 0;
                $estadoProvedorToUpdate = $this->providerOrderStatus[$this->STATUS_RECIVED] ?? 0;
                if ($estadoProveedorOrder < $estadoProvedorToUpdate) {
                    if (
                        !is_numeric($data['qty_box_china'])
                        || !is_numeric($data['cbm_total_china'])
                        || (float) $data['qty_box_china'] < 0
                        || (float) $data['cbm_total_china'] < 0
                    ) {
                        return response()->json([
                            'success' => false,
                            'message' => 'La cantidad de cajas y volumen total de china deben ser números válidos',
                        ], 422);
                    }

                    $qtyBoxChina = (float) $data['qty_box_china'];
                    $cbmTotalChina = (float) $data['cbm_total_china'];

                    if (isset($data['peso_china']) && is_numeric($data['peso_china']) && (float) $data['peso_china'] < 0) {
                        return response()->json([
                            'success' => false,
                            'message' => 'El peso de china debe ser un número válido',
                        ], 422);
                    }
                    if (isset($data['qty_pallet_china']) && is_numeric($data['qty_pallet_china']) && (float) $data['qty_pallet_china'] < 0) {
                        return response()->json([
                            'success' => false,
                            'message' => 'La cantidad de pallets de china debe ser un número válido',
                        ], 422);
                    }

                    $proveedor->qty_box_china = $qtyBoxChina;
                    $proveedor->cbm_total_china = $cbmTotalChina;
                    if (isset($data['peso_china']) && is_numeric($data['peso_china'])) {
                        $proveedor->peso_china = $data['peso_china'];
                    }
                    if (isset($data['qty_pallet_china']) && is_numeric($data['qty_pallet_china'])) {
                        $proveedor->qty_pallet_china = $data['qty_pallet_china'];
                    }

                    if ($arriveDateProvided) {
                        if (\DateTime::createFromFormat('Y-m-d', $data['arrive_date_china']) === false) {
                            return response()->json([
                                'success' => false,
                                'message' => 'La fecha de llegada de china no es válida',
                            ], 422);
                        }
                        $proveedor->arrive_date_china = $data['arrive_date_china'];
                    }

                    $hasRecibidoMetrics = $qtyBoxChina > 0
                        || $cbmTotalChina > 0
                        || (isset($data['peso_china']) && is_numeric($data['peso_china']) && (float) $data['peso_china'] > 0)
                        || (isset($data['qty_pallet_china']) && is_numeric($data['qty_pallet_china']) && (float) $data['qty_pallet_china'] > 0);

                    $proveedor->estados_proveedor = $hasRecibidoMetrics
                        ? $this->STATUS_RECIVED
                        : $this->STATUS_CONTACTED;

                    Log::info('proveedor->arrive_date_china: ' . $proveedor->arrive_date_china);

                    try {
                        $carga = Contenedor::where('id', $idContenedor)->first()->carga;
                        $cotizacion = Cotizacion::find($idCotizacion);
                        $supplierCode = $proveedor->code_supplier;
                        $usuarioActual = JWTAuth::parseToken()->authenticate();

                        if ($hasRecibidoMetrics) {
                            $this->crearNotificacionesProveedorRecibido(
                                $cotizacion,
                                $proveedor,
                                $supplierCode,
                                $qtyBoxChina,
                                $cbmTotalChina,
                                $carga,
                                $usuarioActual
                            );
                            $this->dispararEventoYNotificacionProveedorRecibido(
                                $cotizacion,
                                $proveedor,
                                $supplierCode,
                                $qtyBoxChina,
                                $cbmTotalChina,
                                $carga,
                                $usuarioActual
                            );
                        } elseif ($arriveDateProvided && $proveedor->arrive_date_china) {
                            $message = 'China contacto al proveedor con codigo de proveedor ' . $supplierCode
                                . ' del cliente ' . $cotizacion->nombre
                                . ' del contenedor ' . $carga
                                . ' y fecha de llegada ' . $proveedor->arrive_date_china;
                            CotizacionChinaContacted::dispatch(
                                $cotizacion,
                                $proveedor,
                                $supplierCode,
                                $proveedor->arrive_date_china,
                                $message
                            );
                            $this->crearNotificacionesProveedorContactado(
                                $cotizacion,
                                $proveedor,
                                $supplierCode,
                                $carga,
                                $proveedor->arrive_date_china,
                                $usuarioActual
                            );
                        }
                    } catch (\Exception $e) {
                        Log::error('Error al disparar evento CotizacionChinaContacted: ' . $e->getMessage());
                    }

                    $eraRecibido = (string) $proveedor->getOriginal('estados_proveedor') === $this->STATUS_RECIVED;
                    $proveedor->save();
                    if (!empty($hasRecibidoMetrics) && !$eraRecibido) {
                        try {
                            NotificarRecepcionBodegaJob::dispatch((int) $proveedor->id, 'recepcion.llegada');
                        } catch (\Throwable $e) {
                            Log::error('No se pudo encolar el aviso de recepción: ' . $e->getMessage());
                        }
                    }

                    $usuariosAlmacen = $this->getUsersByGrupo(Usuario::ROL_COORDINACION);
                    $ids = array_column($usuariosAlmacen, 'ID_Usuario');
                    $message = $hasRecibidoMetrics
                        ? 'Se ha actualizado el proveedor con codigo de proveedor ' . $supplierCode . ' a estado RECIBIDO'
                        : 'Se ha actualizado el proveedor con codigo de proveedor ' . $supplierCode . ' a estado CONTACTADO';
                } else {
                    $message = "Se ha actualizado la cantidad de cajas y volumen total de china del proveedor con codigo de proveedor " . $supplierCode . " a " . $data['qty_box_china'] . " cajas y " . $data['cbm_total_china'] . " m3";
                    $avisarMedicionActualizada = true;
                }
                if (isset($hasRecibidoMetrics) && $hasRecibidoMetrics) {
                    $this->promoteContenedorToRecibiendoIfPendiente($idContenedor);
                }
            }
            // Estados documentos: Coord 2 vs VB final (*_final) — según usuario autenticado
            $excelConfStatusChangedToRevisado = false;
            $isCoord2DocsUser = DocumentStatusSync::usesCoord2Statuses($user);

            if ($isCoord2DocsUser) {
                // Coord 2 solo puede tocar invoice/packing/excel_conf_status
                unset(
                    $data['invoice_status_final'],
                    $data['packing_status_final'],
                    $data['excel_conf_status_final']
                );

                if (isset($data['invoice_status']) && in_array($data['invoice_status'], DocumentStatusSync::ALLOWED, true)) {
                    DocumentStatusSync::applyCoord2Status($proveedor, 'invoice_status', $data['invoice_status']);
                }
                if (isset($data['packing_status']) && in_array($data['packing_status'], DocumentStatusSync::ALLOWED, true)) {
                    DocumentStatusSync::applyCoord2Status($proveedor, 'packing_status', $data['packing_status']);
                }
                if (isset($data['excel_conf_status']) && in_array($data['excel_conf_status'], DocumentStatusSync::ALLOWED, true)) {
                    $excelConfStatusChangedToRevisado = DocumentStatusSync::applyCoord2Status(
                        $proveedor,
                        'excel_conf_status',
                        $data['excel_conf_status']
                    );
                }
            } else {
                // Coord 1/3 y resto: solo VB final
                unset(
                    $data['invoice_status'],
                    $data['packing_status'],
                    $data['excel_conf_status'],
                    $data['excel_conf_form_cerrado']
                );

                if (isset($data['invoice_status_final']) && in_array($data['invoice_status_final'], DocumentStatusSync::ALLOWED, true)) {
                    DocumentStatusSync::applyFinalStatus($proveedor, 'invoice_status_final', $data['invoice_status_final']);
                }
                if (isset($data['packing_status_final']) && in_array($data['packing_status_final'], DocumentStatusSync::ALLOWED, true)) {
                    DocumentStatusSync::applyFinalStatus($proveedor, 'packing_status_final', $data['packing_status_final']);
                }
                if (isset($data['excel_conf_status_final']) && in_array($data['excel_conf_status_final'], DocumentStatusSync::ALLOWED, true)) {
                    DocumentStatusSync::applyFinalStatus($proveedor, 'excel_conf_status_final', $data['excel_conf_status_final']);
                }
            }

            $data = DocumentStatusSync::stripStatusFields($data);

            if (isset($data['tipo_rotulado'])) {
                $tipoRotulado = strtolower(trim(str_replace(' ', '_', (string) $data['tipo_rotulado'])));
                if ($tipoRotulado === 'general') {
                    $tipoRotulado = 'rotulado';
                }
                $data['tipo_rotulado'] = $tipoRotulado;
                if ($tipoRotulado !== '' && $tipoRotulado !== 'pendiente') {
                    $cotizacionRotulado = Cotizacion::find($idCotizacion);
                    if ($cotizacionRotulado) {
                        $bloqueadoRotulado = $this->respuestaRotuladoRequiereConfirmado($cotizacionRotulado);
                        if ($bloqueadoRotulado) {
                            return $bloqueadoRotulado;
                        }
                    }
                }
            }

            // Columnas numéricas NOT NULL (default 0): si el usuario borra el valor llega null / '',
            // y eso rompía todo el UPDATE (p. ej. peso_china null hacía perder también el CBM).
            // Campo borrado = 0, igual que el default de la columna.
            foreach (['peso_china', 'qty_pallet_china', 'qty_box_china', 'cbm_total_china'] as $numericField) {
                if (array_key_exists($numericField, $data)
                    && ($data[$numericField] === null || $data[$numericField] === '' || $data[$numericField] === 'null')) {
                    $data[$numericField] = 0;
                }
            }

            // Persistir estados antes del update masivo (evita perder dirty attrs)
            $proveedor->save();

            // Actualizaciones masivas restantes
            if (!empty($data)) {
                $proveedor->update($data);
            }
            if ($recepcionChina !== null) {
                app(ChinaReceptionService::class)->store((int) $proveedor->id, $recepcionChina, $user->getIdUsuario());
            }
            if (!empty($avisarMedicionActualizada)) {
                try {
                    NotificarRecepcionBodegaJob::dispatch((int) $proveedor->id, 'recepcion.actualizada');
                } catch (\Throwable $e) {
                    Log::error('No se pudo encolar el aviso de recepción actualizada: ' . $e->getMessage());
                }
            }

            if ($excelConfStatusChangedToRevisado) {
                try {
                    app(ExcelConfirmacionFormService::class)->generateAndStoreExcelConfirmacion((int) $proveedor->id);
                    $proveedor->refresh();
                } catch (\Throwable $e) {
                    Log::error('Error generando Excel confirmación al pasar a Revisado: ' . $e->getMessage(), [
                        'id_proveedor' => $proveedor->id,
                    ]);
                }
            }
            $volumenChina = CotizacionProveedor::where('id_cotizacion', $idCotizacion)
                ->where('estados_proveedor', "LOADED")
                ->sum('cbm_total_china');

            $cotizacion = Cotizacion::find($idCotizacion);
            $cotizacion->volumen_china = $volumenChina;
            $cotizacion->save();
            $this->verifyContainerIsCompleted($idContenedor);

            //just if current roles is almacen china
            if (Usuario::esRolAlmacenChina($user->getNombreGrupo())) {
                $this->sendAlertDifferenceCbmMessage($idCotizacion);
            }
            return response()->json([
                'success' => true,
                'message' => 'Datos actualizados correctamente',
                'data' => $proveedor
            ]);
        } catch (\Exception $e) {
            Log::error('Error en updateProveedorData: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al actualizar datos',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * @OA\Patch(
     *     path="/carga-consolidada/cotizaciones-proveedores/proveedor/{idProveedor}/arrive-date",
     *     tags={"Proveedores"},
     *     summary="Actualizar fecha de llegada",
     *     description="Actualiza únicamente el arrive_date de un proveedor",
     *     operationId="updateArriveDate",
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(name="idProveedor", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             @OA\Property(property="arrive_date", type="string", format="date")
     *         )
     *     ),
     *     @OA\Response(response=200, description="Fecha actualizada exitosamente"),
     *     @OA\Response(response=403, description="Sin permisos")
     * )
     *
     * Actualiza únicamente el arrive_date de un proveedor.
     * Solo roles Cotizador y Coordinación pueden hacerlo.
     */
    public function updateArriveDate(Request $request, $idProveedor)
    {
        try {
            $user = JWTAuth::parseToken()->authenticate();
            if (!$user) {
                return response()->json(['success' => false, 'message' => 'Usuario no autenticado'], 401);
            }

            $allowedRoles = [Usuario::ROL_COTIZADOR, Usuario::ROL_COORDINACION, Usuario::ROL_SOCIO];
            if (!in_array($user->getNombreGrupo(), $allowedRoles)) {
                return response()->json(['success' => false, 'message' => 'No tienes permisos para realizar esta acción'], 403);
            }

            $proveedor = CotizacionProveedor::find($idProveedor);
            if (!$proveedor) {
                return response()->json(['success' => false, 'message' => 'Proveedor no encontrado'], 404);
            }

            $arriveDate = $request->input('arrive_date');
            if (empty($arriveDate)) {
                return response()->json(['success' => false, 'message' => 'arrive_date es requerido'], 422);
            }

            // Intentar parsear varias formas: d/m/Y, Y-m-d, Y-m-d H:i:s
            $dateTime = null;
            // dd/mm/YYYY
            $dateTime = \DateTime::createFromFormat('d/m/Y', $arriveDate);
            if (!$dateTime) {
                // YYYY-mm-dd or datetime
                $dateTime = \DateTime::createFromFormat('Y-m-d', $arriveDate) ?: \DateTime::createFromFormat('Y-m-d H:i:s', $arriveDate);
            }

            if (!$dateTime) {
                return response()->json(['success' => false, 'message' => 'Formato de fecha inválido. Usa dd/mm/YYYY o YYYY-mm-dd'], 422);
            }

            // Store only the date portion (YYYY-MM-DD) — drop time component
            $normalized = $dateTime->format('Y-m-d');
            $proveedor->arrive_date = $normalized;
            $proveedor->save();

            return response()->json(['success' => true, 'message' => 'arrive_date actualizado', 'data' => $proveedor]);
        } catch (\Exception $e) {
            Log::error('Error en updateArriveDate: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Error al actualizar arrive_date', 'error' => $e->getMessage()], 500);
        }
    }

    public function sendAlertDifferenceCbmMessage($idCotizacion)
    {
        try {
            $this->setWhatsappFlujo('cbm_alerta');
            Log::info('sendAlertDifferenceCbmMessage: ' . $idCotizacion);
            $cotizacion = Cotizacion::find($idCotizacion);
            $proveedores = CotizacionProveedor::where('id_cotizacion', $idCotizacion)->where('estados_proveedor', '!=', 'NO LOADED')->get();
            $telefono = $cotizacion->telefono;
            $telefono = preg_replace('/\s+/', '', $telefono);
            $this->phoneNumberId = $telefono ? $telefono . '@c.us' : '';
            //validate if all providers have cbm_total_china and cbm_total
            $sendMessage = false;
            foreach ($proveedores as $proveedor) {

                //if difference is greater than 0.50, send message
                if ($proveedor->cbm_total_china - $proveedor->cbm_total > 0.50) {
                    $sendMessage = true;
                    break;
                }
            }
            if ($sendMessage) {

                $totalDiferencia = 0;
                $message = "";
                foreach ($proveedores as $proveedor) {
                    $cbmTotalChina = $proveedor->cbm_total_china ?? 0;
                    $cbmTotal = $proveedor->cbm_total ?? 0;
                    $diferencia = $cbmTotalChina - $cbmTotal;
                    if ($diferencia > 0.50) {
                        $message .= "Proveedor codigo " . $proveedor->code_supplier . "\nCbm China: " . $cbmTotalChina . "\nCbm cliente: " . $cbmTotal . "\nDiferencia: " . $diferencia . "\n\n";
                        $totalDiferencia += $diferencia;
                    }
                }
                $message .= "Total diferencia: " . $totalDiferencia;
                $message .= "\n📦 La variación de CBM se actualizará en la cotización Final.";
                if ($cotizacion->send_alert_difference_cbm_status == 'PENDING') {
                    $response = $this->sendMessage(
                        $message,
                        $this->phoneNumberId,
                        0,
                        'consolidado',
                        CoordinacionWhatsappPayload::generalCliente((string) $this->phoneNumberId, $message, $message)
                    );
                    if ($response && isset($response['status']) && $response['status'] === true) {
                        Log::info('sendAlertDifferenceCbmMessage sent: ' . $message);
                        $cotizacion->send_alert_difference_cbm_status = 'SENDED';
                        $cotizacion->save();
                    }
                } else {
                    Log::info('sendAlertDifferenceCbmMessage already sent: ' . $message);
                    return true;
                }
            }
        } catch (\Exception $e) {
            Log::error('Error en sendAlertDifferenceCbm: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Actualizar estado de rotulado
     */
    public function updateRotulado(Request $request, $idCotizacion, $idProveedor)
    {
        try {
            $user = JWTAuth::parseToken()->authenticate();
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Usuario no autenticado'
                ], 401);
            }

            if (!in_array($user->No_Grupo, ['GERENCIA', 'Coordinación'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'No tienes permisos para realizar esta acción'
                ], 403);
            }

            $proveedor = CotizacionProveedor::where('id_cotizacion', $idCotizacion)
                ->where('id', $idProveedor)
                ->first();

            if (!$proveedor) {
                return response()->json([
                    'success' => false,
                    'message' => 'Proveedor no encontrado'
                ], 404);
            }

            // Cambiar estado de rotulado a pendiente
            $proveedor->estados = 'ROTULADO';
            $proveedor->send_rotulado_status = 'PENDING';
            $proveedor->save();

            // Actualizar tracking siguiendo el patrón correcto
            $ahora = now();

            // Obtener el registro más reciente del tracking
            $trackingActual = DB::table($this->table_conteneodr_proveedor_estados_tracking)
                ->where('id_proveedor', $idProveedor)
                ->where('id_cotizacion', $idCotizacion)
                ->orderBy('created_at', 'desc')
                ->orderBy('id', 'desc')
                ->first();

            if ($trackingActual) {
                // Actualizar el registro existente con updated_at
                DB::table($this->table_conteneodr_proveedor_estados_tracking)
                    ->where('id', $trackingActual->id)
                    ->update(['updated_at' => $ahora]);
            }

            // Insertar nuevo registro con el estado ROTULADO
            DB::table($this->table_conteneodr_proveedor_estados_tracking)
                ->insert([
                    'id_proveedor' => $idProveedor,
                    'id_cotizacion' => $idCotizacion,
                    'estado' => 'ROTULADO',
                    'created_at' => $ahora,
                    'updated_at' => $ahora
                ]);

            return response()->json([
                'success' => true,
                'message' => 'Estado de rotulado actualizado correctamente',
                'data' => $proveedor
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al actualizar estado de rotulado',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Eliminar cotización
     */
    public function deleteCotizacion(Request $request, $idCotizacion, $idProveedor)
    {
        try {
            $user = JWTAuth::parseToken()->authenticate();
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Usuario no autenticado'
                ], 401);
            }

            if ($user->No_Grupo !== "Coordinación") {
                return response()->json([
                    'success' => false,
                    'message' => 'No tienes permisos para realizar esta acción'
                ], 403);
            }

            $proveedor = CotizacionProveedor::where('id_cotizacion', $idCotizacion)
                ->where('id', $idProveedor)
                ->first();

            if (!$proveedor) {
                return response()->json([
                    'success' => false,
                    'message' => 'Proveedor no encontrado'
                ], 404);
            }

            $proveedor->delete();

            return response()->json([
                'success' => true,
                'message' => 'Cotización eliminada correctamente'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al eliminar cotización',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * @OA\Get(
     *     path="/carga-consolidada/cotizaciones-proveedores/proveedor/documentos/{idProveedor}",
     *     tags={"Proveedores"},
     *     summary="Obtener documentos del almacén",
     *     description="Lista los archivos de documentación del almacén para un proveedor",
     *     operationId="getFilesAlmacenDocument",
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(name="idProveedor", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Archivos obtenidos exitosamente"),
     *     @OA\Response(response=401, description="No autenticado")
     * )
     *
     * Obtener archivos de documentación del almacén
     */
    public function getFilesAlmacenDocument($idProveedor)
    {
        try {
            $user = JWTAuth::parseToken()->authenticate();
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Usuario no autenticado'
                ], 401);
            }

            $files = AlmacenDocumentacion::where('id_proveedor', $idProveedor)
                ->select([
                    'id',
                    'file_name',
                    'file_path',
                    'file_type as type',
                    'file_size as size',
                    'last_modified as lastModified',
                    'file_ext'
                ])
                ->get();
            $files = $files->map(function ($file) {
                $file->file_url = $this->resolveAlmacenMediaPublicUrl($file->file_path);
                unset($file->file_path);

                return $file;
            });
            return response()->json([
                'success' => true,
                'status' => 'success',
                'error' => false,
                'data' => $files
            ]);
        } catch (\Exception $e) {
            Log::error('Error en getFilesAlmacenDocument: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'status' => 'error',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Eliminar archivo de documentación
     */
    public function deleteFileDocumentation($idFile)
    {
        try {
            $user = JWTAuth::parseToken()->authenticate();
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Usuario no autenticado'
                ], 401);
            }

            $file = AlmacenDocumentacion::find($idFile);
            if (!$file) {
                return response()->json([
                    'success' => false,
                    'message' => 'Archivo no encontrado'
                ], 404);
            }

            // Eliminar archivo del sistema de archivos
            if (Storage::exists($file->file_path)) {
                Storage::delete($file->file_path);
            }

            // Eliminar registro de la base de datos
            $file->delete();

            return response()->json([
                'success' => true,
                'message' => 'Archivo eliminado correctamente'
            ]);
        } catch (\Exception $e) {
            Log::error('Error en deleteFileDocumentation: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'status' => 'error',
                'error' => $e->getMessage()
            ], 500);
        }
    }
    public function deleteFileInspection($idFile)
    {
        try {
            $file = AlmacenInspection::find($idFile);
            if (!$file) {
                return response()->json([
                    'success' => false,
                    'message' => 'Archivo no encontrado'
                ], 404);
            }
            if (Storage::exists($file->file_path)) {
                Storage::delete($file->file_path);
            }
            $file->delete();
            Log::info('Inspección archivo eliminado correctamente', ['idFile' => $idFile]);
            return response()->json([
                'success' => true,
                'message' => 'Archivo eliminado correctamente'
            ]);
        } catch (\Exception $e) {
            Log::error('Error en deleteFileInspection: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'status' => 'error',
                'error' => $e->getMessage()
            ], 500);
        }
    }
    public function deleteFileDocumentationPeru($idFile)
    {
        try {
            DB::beginTransaction();

            //delete file from contenedor_consolidado_cotizacion_documentacion
            $file = CotizacionDocumentacion::find($idFile);
            if (!$file) {
                return $this->jsonResponse(false, 'Archivo no encontrado', [], 404);
            }
            $file->delete();

            DB::commit();
            return $this->jsonResponse(true, 'Archivo eliminado correctamente', [], 200);
        } catch (\Exception $e) {
            DB::rollBack();
            return $this->jsonResponse(false, 'Error al eliminar el archivo: ' . $e->getMessage(), [], 500);
        }
    }
    /**
     * Obtener archivos de inspección del almacén
     */
    public function getFilesAlmacenInspection($idProveedor)
    {
        try {


            $files = AlmacenInspection::where('id_proveedor', $idProveedor)
                ->select([
                    'id',
                    'file_name',
                    'file_path',
                    'file_type as type',
                    'file_size as size',
                    'last_modified as lastModified',
                    'file_type as file_ext',
                    'send_status'
                ])
                ->get();
            $files = $files->map(function ($file) {
                $file->file_url = $this->resolveAlmacenMediaPublicUrl($file->file_path);
                unset($file->file_path);

                return $file;
            });
            return response()->json([
                'success' => true,
                'status' => 'success',
                'error' => false,
                'data' => $files
            ]);
        } catch (\Exception $e) {
            Log::error('Error en getFilesAlmacenInspection: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'status' => 'error',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * URL pública de media de almacén (inspección / documentación).
     * Legacy: assets/... vive en el front (intranet.probusiness.pe).
     * Nuevo: inspection/... u otras rutas → CDN/S3.
     */
    private function resolveAlmacenMediaPublicUrl(?string $path): ?string
    {
        if ($path === null || trim($path) === '') {
            return null;
        }

        $path = trim(str_replace('\\', '/', $path));
        if (filter_var($path, FILTER_VALIDATE_URL)) {
            return $path;
        }

        $relative = ltrim($path, '/');

        // Legacy reubicado en S3 (assets/imgs/...) → CDN + ruta relativa, sin sanitizar el nombre.
        if (LegacyInspectionAssets::isRelocatedPath($relative)) {
            return LegacyInspectionAssets::cdnUrl($relative);
        }

        // No pasar por normalizeRelativePath: sanitiza caracteres chinos y rompe el nombre en disco.
        if (stripos($relative, 'assets/') === 0) {
            $front = rtrim((string) config('manual_usuario.front_public_url', ''), '/');
            if ($front === '') {
                $front = 'https://intranet.probusiness.pe';
            }

            return $front . '/' . StoragePathSanitizer::encodeRelativePathForUrl($relative);
        }

        return $this->cdnStorageUrl($relative) ?: $this->generateImageUrl($relative);
    }

    /**
     * Validar y enviar mensaje de inspección
     */
    public function validateToSendInspectionMessage($idProveedor, $idCotizacion)
    {
        try {
            // Validar autenticación
            $user = JWTAuth::parseToken()->authenticate();
            if (!$user) {
                return $this->jsonResponse(false, 'Usuario no autenticado', [], 401);
            }

            // Obtener datos necesarios
            $proveedor = $this->getProveedorData($idProveedor);
            if (!$proveedor) {
                return $this->jsonResponse(false, 'Proveedor no encontrado', [], 404);
            }

            $cotizacion = $this->getCotizacionData($proveedor->id_cotizacion);
            if (!$cotizacion) {
                return $this->jsonResponse(false, 'Cotización no encontrada', [], 404);
            }

            // Actualizar estado del proveedor
            $this->updateProveedorStatus($idProveedor);

            // Obtener archivos de inspección
            $inspectionFiles = $this->getInspectionFiles($idProveedor);

            // Preparar datos para mensajes
            $telefono = $this->formatPhoneNumber($cotizacion->telefono);
            $qtyBoxChina = (int) ((int) $proveedor->qty_box_china > 0 ? $proveedor->qty_box_china : ($proveedor->qty_box ?? 0));
            $qtyPalletChina = (int) ($proveedor->qty_pallet_china ?? 0);

            // Preparar mensaje inicial de inspección (solo pb_inspeccion_llegada_v1; 1 vez por proveedor)
            $cotizacionUuid = Cotizacion::where('id', $idCotizacion)->value('uuid');
            $inspeccionViewUrl = OrganizacionPortalUrls::inspeccion(
                OrganizacionPortalUrls::orgIdFromParent($cotizacion),
                $cotizacionUuid ?? '',
                $idProveedor
            );
            $contenedorInspeccion = Contenedor::find($cotizacion->id_contenedor);
            $cargaInspeccion = $contenedorInspeccion ? $contenedorInspeccion->cargaConParte() : '';
            $inspectionMessage = $this->buildInspectionMessage(
                $cargaInspeccion,
                $cotizacion->nombre,
                $proveedor->code_supplier,
                $qtyBoxChina,
                $qtyPalletChina,
                $inspeccionViewUrl
            );
            $proveedorsWithFilesSended = AlmacenInspection::where('id_cotizacion', $idCotizacion)
                ->where('send_status', 'SENDED')
                ->count();
            // Solo llegada (sin imagen/video WA); llegada máximo 1 vez por proveedor
            $sentFiles = $this->sendInspectionFiles(
                $inspectionFiles,
                $inspectionMessage,
                $telefono,
                $proveedor->code_supplier,
                (string) $cotizacion->nombre,
                $qtyBoxChina,
                $qtyPalletChina,
                $inspeccionViewUrl,
                (int) $idProveedor,
                $cargaInspeccion
            );
            $usuarioActual = JWTAuth::parseToken()->authenticate();
            $cotizacion = Cotizacion::find($idCotizacion);
            $proveedor = CotizacionProveedor::find($idProveedor);
            $carga = Contenedor::where('id', $cotizacion->id_contenedor)->value('carga');
            $this->dispararEventoYNotificacionProveedorInspeccionado($cotizacion, $proveedor, $proveedor->code_supplier, $carga, $usuarioActual);
            $this->crearNotificacionesProveedorInspeccionado($cotizacion, $proveedor, $proveedor->code_supplier, $carga, $usuarioActual);


            if ($proveedorsWithFilesSended < 1) {
                $this->setWhatsappFlujo('cobranza');
                if ($this->shouldSendReservationMessage($idCotizacion)) {
                    $this->sendReservationMessage($cotizacion, $telefono);
                }
                $pagosUrl = public_path('assets/images/pagos-full.jpg');

                $captionPagos = 'Números de cuenta para pago';
                $this->sendMedia(
                    $pagosUrl,
                    'image/jpg',
                    $captionPagos,
                    $telefono,
                    15,
                    'consolidado',
                    'Numeros_de_cuenta.jpg',
                    CoordinacionWhatsappPayload::consolidadoPagosImg((string) $telefono, $pagosUrl, $captionPagos, 15)
                );
            } else {
                return $this->jsonResponse(true, 'Proceso de inspección completado correctamente', [
                    'proveedors_with_files_sended' => $proveedorsWithFilesSended,
                ]);
            }
        } catch (\Exception $e) {
            Log::error('Error en validateToSendInspectionMessage: ' . $e->getMessage());
            return $this->jsonResponse(false, 'Error al procesar la inspección', ['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Obtener datos del proveedor
     */
    private function getProveedorData($idProveedor)
    {
        return CotizacionProveedor::where('id', $idProveedor)
            ->select(['estados_proveedor', 'code_supplier', 'qty_box_china', 'qty_box', 'qty_pallet_china', 'id_cotizacion'])
            ->first();
    }

    /**
     * Obtener datos de la cotización
     */
    private function getCotizacionData($idCotizacion)
    {
        return Cotizacion::where('id', $idCotizacion)
            ->select(['volumen', 'monto', 'id_contenedor', 'nombre', 'telefono'])
            ->first();
    }

    /**
     * Actualizar estado del proveedor a inspeccionado
     */
    private function updateProveedorStatus($idProveedor)
    {
        try {
            $user = JWTAuth::parseToken()->authenticate();
            //log updated by user id
            Log::info('updated by user id: ' . $user->id, ['idProveedor' => $idProveedor]);
            if (!$user) {
                Log::error('Usuario no autenticado', ['idProveedor' => $idProveedor]);
                return;
            }
            CotizacionProveedor::where('id', $idProveedor)
                ->update([
                    'estados_proveedor' => 'INSPECTION',
                    'estados' => 'INSPECCIONADO'
                ]);
            //if provider not has arrive_date_china, update with today's date
            $proveedor = CotizacionProveedor::where('id', $idProveedor)->first();
            if (!isset($proveedor->arrive_date_china) || $proveedor->arrive_date_china == null) {
                $proveedor->arrive_date_china = \Carbon\Carbon::now()->format('Y-m-d');
                $proveedor->save();
            }
        } catch (\Exception $e) {
            Log::error('Error en updateProveedorStatus: ' . $e->getMessage(), ['idProveedor' => $idProveedor]);
            return;
        }
    }

    /**
     * Obtener archivos de inspección del proveedor
     */
    private function getInspectionFiles($idProveedor)
    {
        return [
            'images' => AlmacenInspection::where('id_proveedor', $idProveedor)
                ->whereIn('file_type', ['image/jpeg', 'image/png', 'image/jpg'])
                ->where('send_status', 'PENDING')
                ->select(['id', 'file_path', 'file_type', 'send_status'])
                ->get(),
            'videos' => AlmacenInspection::where('id_proveedor', $idProveedor)
                ->where('file_type', 'video/mp4')
                ->where('send_status', 'PENDING')
                ->select(['id', 'file_path', 'file_type', 'send_status'])
                ->get()
        ];
    }

    /**
     * Construir mensaje de inspección (link a vista solo cuando se envían fotos/videos por separado)
     */
    private function buildInspectionMessage($carga, $cliente, $codeSupplier, $qtyBoxChina, $qtyPalletChina, $inspeccionViewUrl = null)
    {
        $resolved = CoordinacionWhatsappPayload::resolveInspeccionLlegadaTemplate(
            (int) $qtyBoxChina,
            (int) $qtyPalletChina
        );

        if (empty($inspeccionViewUrl)) {
            return $cliente . '----' . $codeSupplier . '----' . $resolved['cantidad_line'] . '.';
        }

        return CoordinacionWhatsappPayload::inspeccionLlegadaPreview(
            (string) $carga,
            (string) $cliente,
            (string) $codeSupplier,
            $resolved['cantidad_line'],
            (string) $inspeccionViewUrl
        );
    }

    /**
     * Al inspeccionar: solo plantilla pb_inspeccion_llegada_v1 (1 vez/proveedor).
     * No envía pb_inspeccion_imagen_v1 ni pb_inspeccion_video_v1; el cliente ve media en el link.
     */
    private function sendInspectionFiles(
        $inspectionFiles,
        $message,
        $telefono,
        $codeSupplier = null,
        ?string $nombreCliente = null,
        ?int $qtyBoxChina = null,
        ?int $qtyPalletChina = null,
        ?string $linkInspeccion = null,
        ?int $idProveedor = null,
        ?string $carga = null
    ) {
        $this->setWhatsappFlujo('inspeccion');
        $sentFiles = ['images' => 0, 'videos' => 0, 'llegada_enviada' => false];

        $totalFiles = count($inspectionFiles['images']) + count($inspectionFiles['videos']);
        if ($totalFiles === 0) {
            return $sentFiles;
        }

        $alreadySentLlegada = $idProveedor
            ? AlmacenInspection::where('id_proveedor', $idProveedor)
                ->where('send_status', 'SENDED')
                ->exists()
            : false;

        if (!$alreadySentLlegada) {
            $metaLlegada = CoordinacionWhatsappPayload::inspeccionLlegada(
                (string) $telefono,
                (string) ($carga ?? ''),
                (string) ($nombreCliente ?? ''),
                (string) ($codeSupplier ?? ''),
                (int) ($qtyBoxChina ?? 0),
                (int) ($qtyPalletChina ?? 0),
                (string) ($linkInspeccion ?? ''),
                $message
            );
            $this->sendMessage($message, $telefono, 0, 'consolidado', $metaLlegada);
            $sentFiles['llegada_enviada'] = true;
        } else {
            Log::info('Inspección: se omite pb_inspeccion_llegada_v1 (ya enviado para el proveedor)', [
                'id_proveedor' => $idProveedor,
            ]);
        }

        // Marcar pendientes como SENDED sin WhatsApp de imagen/video
        foreach ($inspectionFiles['images'] as $image) {
            $image->update(['send_status' => 'SENDED']);
            $sentFiles['images']++;
        }
        foreach ($inspectionFiles['videos'] as $video) {
            $video->update(['send_status' => 'SENDED']);
            $sentFiles['videos']++;
        }

        return $sentFiles;
    }

    private function shouldSendReservationMessage($idCotizacion)
    {
        $totalProviders = CotizacionProveedor::where('id_cotizacion', $idCotizacion)->count();
        $inspectedProviders = CotizacionProveedor::where('id_cotizacion', $idCotizacion)
            ->where('estados_proveedor', 'INSPECTION')
            ->count();

        // Solo enviar si es el primer proveedor inspeccionado y hay más de 1 proveedor en total
        return $inspectedProviders >= 1 && $totalProviders >= 1;
    }

    private function sendReservationMessage($cotizacion, $telefono)
    {
        $this->setWhatsappFlujo('cobranza');
        $contenedor = Contenedor::where('id', $cotizacion->id_contenedor)->first();
        if (!$contenedor) {
            return;
        }

        $fechaCierreRaw = $contenedor->getAttribute('f_cierre');
        $fechaCierre = $this->formatFechaCierre($fechaCierreRaw);
        $anioContenedor = $fechaCierreRaw
            ? Carbon::parse($fechaCierreRaw)->year
            : Carbon::now()->year;

        // Calcular suma de pagos del concepto LOGISTICA para esta cotización
        try {
            $queryPagos = DB::table('contenedor_consolidado_cotizacion_coordinacion_pagos as P')
                ->join('cotizacion_coordinacion_pagos_concept as C', 'P.id_concept', '=', 'C.id')
                ->where('P.id_cotizacion', $cotizacion->id)
                ->where('C.name', 'LOGISTICA');

            $totalPagosLogistica = $queryPagos->sum('P.monto');
            $countPagosLogistica = $queryPagos->count();
        } catch (\Exception $e) {
            Log::warning('Error calculando pagos LOGISTICA: ' . $e->getMessage(), ['id_cotizacion' => $cotizacion->id]);
            $totalPagosLogistica = 0;
            $countPagosLogistica = 0;
        }

        $pendiente = (float)($cotizacion->monto ?? 0) - (float)$totalPagosLogistica;
        if ($pendiente < 0) {
            $pendiente = 0;
        }

        $message = "
            Hola " . $cotizacion->nombre . ", te escribe el área de contabilidad de Probusiness. \n\n" .
            "Reserva de espacio:\n" .
            "*Consolidado #{$contenedor->carga}-{$anioContenedor}*\n\n" .
            "Ahora tienes que hacer el pago del CBM preliminar para poder subir su carga en nuestro contenedor.\n\n" .
            "☑ CBM Preliminar: {$cotizacion->volumen} cbm\n" .
            "☑ Costo CBM: \${$cotizacion->monto}\n";

        // Mostrar pendiente justo debajo de Costo CBM si existe al menos un pago LOGISTICA
        if (!empty($countPagosLogistica) && $countPagosLogistica > 0) {
            $message .= "☑ Pendiente de pago CBM: $" . number_format($pendiente, 2) . "\n";
        }

        // Luego mostrar fecha límite y notas
        $message .= "📅 Fecha Limite de pago: {$fechaCierre}\n\n" .
            "⚠ Nota: Realizar el pago antes del llenado del contenedor.\n\n" .
            "📦 En caso hubiera variaciones en el cubicaje se cobrará la diferencia en la cotización final.\n\n" .
            "Apenas haga el pago, envíe por este medio para hacer la reserva.";

        $this->sendMessage($message, $telefono, 10, 'administracion');
        $pagosUrl = public_path('assets/images/pagos-full.jpg');
        $this->sendMedia($pagosUrl, 'image/jpg',null,$telefono,10,'administracion');
    }

    /**
     * Formatear fecha de cierre
     */
    private function formatFechaCierre($fecha)
    {
        if (!$fecha) {
            return 'Fecha no especificada';
        }

        $fechaFormateada = Carbon::parse($fecha)->format('d F');
        $meses = [
            'January' => 'Enero',
            'February' => 'Febrero',
            'March' => 'Marzo',
            'April' => 'Abril',
            'May' => 'Mayo',
            'June' => 'Junio',
            'July' => 'Julio',
            'August' => 'Agosto',
            'September' => 'Septiembre',
            'October' => 'Octubre',
            'November' => 'Noviembre',
            'December' => 'Diciembre'
        ];

        return str_replace(array_keys($meses), array_values($meses), $fechaFormateada);
    }

    /**
     * Método auxiliar para respuestas JSON
     */
    private function jsonResponse($success, $message, $data = [], $status = 200)
    {
        return response()->json([
            'success' => $success,
            'message' => $message,
            'data' => $data
        ], $status);
    }

    /**
     * Validar y enviar mensaje de inspección (versión 2)
     */

    /**
     * Método de prueba para enviar medios de inspección
     */
    public function testSendMediaInspection(Request $request)
    {
        try {
            $user = JWTAuth::parseToken()->authenticate();
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Usuario no autenticado'
                ], 401);
            }

            $idProveedor = $request->idProveedor;
            if (!$idProveedor) {
                return response()->json([
                    'success' => false,
                    'message' => 'ID de proveedor requerido'
                ], 400);
            }

            // Obtener archivos de inspección del proveedor
            $inspecciones = AlmacenInspection::where('id_proveedor', $idProveedor)
                ->whereIn('file_type', ['image/jpeg', 'image/png', 'image/jpg', 'video/mp4'])
                ->select(['id', 'file_path', 'file_type', 'send_status'])
                ->get();

            if ($inspecciones->isEmpty()) {
                return response()->json([
                    'success' => false,
                    'message' => 'No se encontraron archivos de inspección para este proveedor'
                ], 404);
            }

            $resultados = [];
            $telefono = '51912705923@c.us'; // Número de prueba

            foreach ($inspecciones as $inspeccion) {
                $fileSystemPath = $this->storageLocalPath($inspeccion->file_path);

                Log::info('Probando envío de archivo', [
                    'id' => $inspeccion->id,
                    'file_path' => $inspeccion->file_path,
                    'fileSystemPath' => $fileSystemPath,
                    'exists' => file_exists($fileSystemPath),
                    'readable' => is_readable($fileSystemPath),
                    'size' => file_exists($fileSystemPath) ? filesize($fileSystemPath) : 'N/A'
                ]);

                if (file_exists($fileSystemPath) && is_readable($fileSystemPath)) {
                    $resultado = $this->sendMediaInspection(
                        $fileSystemPath,
                        $inspeccion->file_type,
                        'Mensaje de prueba',
                        $telefono,
                        0,
                        $inspeccion->id
                    );

                    $resultados[] = [
                        'id' => $inspeccion->id,
                        'file_name' => basename($inspeccion->file_path),
                        'file_type' => $inspeccion->file_type,
                        'file_size' => filesize($fileSystemPath),
                        'resultado' => $resultado
                    ];
                } else {
                    $resultados[] = [
                        'id' => $inspeccion->id,
                        'file_name' => basename($inspeccion->file_path),
                        'file_type' => $inspeccion->file_type,
                        'error' => 'Archivo no encontrado o no legible',
                        'fileSystemPath' => $fileSystemPath
                    ];
                }
            }

            return response()->json([
                'success' => true,
                'message' => 'Prueba de envío completada',
                'data' => [
                    'total_archivos' => $inspecciones->count(),
                    'resultados' => $resultados
                ]
            ]);
        } catch (\Exception $e) {
            Log::error('Error en testSendMediaInspection: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al probar envío de medios',
                'error' => $e->getMessage()
            ], 500);
        }
    }


    /**
     * Obtener notas del proveedor
     */
    public function getNotes($idProveedor)
    {
        try {
            $user = JWTAuth::parseToken()->authenticate();
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Usuario no autenticado'
                ], 401);
            }

            $proveedor = CotizacionProveedor::where('id', $idProveedor)
                ->select('nota')
                ->first();

            if (!$proveedor) {
                return response()->json([
                    'success' => false,
                    'message' => 'Proveedor no encontrado'
                ], 404);
            }

            return response()->json([
                'success' => true,
                'data' => [
                    'nota' => $proveedor->nota
                ]
            ]);
        } catch (\Exception $e) {
            Log::error('Error en getNotes: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al obtener notas',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Agregar o actualizar nota del proveedor
     */
    public function addNote(Request $request)
    {
        try {
            $user = JWTAuth::parseToken()->authenticate();
            $idProveedor = $request->id_proveedor;
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Usuario no autenticado'
                ], 401);
            }

            $request->validate([
                'notas' => 'required|string|max:1000'
            ]);

            $proveedor = CotizacionProveedor::find($idProveedor);
            if (!$proveedor) {
                return response()->json([
                    'success' => false,
                    'message' => 'Proveedor no encontrado'
                ], 404);
            }

            $proveedor->nota = $request->notas;
            $proveedor->save();

            return response()->json([
                'success' => true,
                'message' => 'Nota actualizada correctamente',
                'data' => [
                    'nota' => $proveedor->nota
                ]
            ]);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Error en addNote: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al actualizar nota',
                'error' => $e->getMessage()
            ], 500);
        }
    }
    /**
     * @OA\Post(
     *     path="/carga-consolidada/cotizaciones-proveedores/proveedor/inspeccion",
     *     tags={"Proveedores"},
     *     summary="Guardar archivos de inspección",
     *     description="Sube y guarda archivos de inspección para un proveedor",
     *     operationId="saveInspection",
     *     security={{"bearerAuth":{}}},
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\MediaType(
     *             mediaType="multipart/form-data",
     *             @OA\Schema(
     *                 @OA\Property(property="idProveedor", type="integer"),
     *                 @OA\Property(property="idCotizacion", type="integer"),
     *                 @OA\Property(property="files", type="array", @OA\Items(type="string", format="binary"))
     *             )
     *         )
     *     ),
     *     @OA\Response(response=200, description="Inspección guardada exitosamente"),
     *     @OA\Response(response=400, description="No se enviaron archivos")
     * )
     */
    public function saveInspection(Request $request)
    {
        try {
            $idProveedor = $request->idProveedor;
            $idCotizacion = $request->idCotizacion;

            // Verificar que se hayan enviado archivos
            if (!$request->hasFile('files')) {
                return response()->json([
                    'success' => false,
                    'message' => 'No se han enviado archivos'
                ], 400);
            }

            $files = $request->file('files');

            // Si es un solo archivo, convertirlo en array
            if (!is_array($files)) {
                $files = [$files];
            }


            $archivosGuardados = [];

            foreach ($files as $file) {
                if ($file->isValid()) {
                    if (!$this->isValidInspectionUpload($file)) {
                        Log::warning('Tipo de archivo de inspección no permitido', [
                            'nombre' => $file->getClientOriginalName(),
                            'mime' => $file->getMimeType(),
                            'ext' => $file->getClientOriginalExtension(),
                        ]);
                        continue;
                    }

                    $extension = strtolower((string) $file->getClientOriginalExtension());
                    if ($extension === '') {
                        $extension = $this->inspectionExtensionFromMime((string) $file->getMimeType()) ?: 'bin';
                    }
                    $filename = time() . '_' . uniqid() . '.' . $extension;
                    $path = $this->storageStoreUpload($file, self::INSPECTION_PATH, $filename);

                    Log::info('Archivo de inspección guardado:', [
                        'original_name' => $file->getClientOriginalName(),
                        'stored_path' => $path,
                        'exists' => $this->objectStorage()->exists($path),
                        'inspection_path_const' => self::INSPECTION_PATH
                    ]);

                    $inspeccion = new AlmacenInspection();
                    $inspeccion->file_name = $file->getClientOriginalName();
                    $inspeccion->file_type = $this->normalizeInspectionMime($file);
                    $inspeccion->file_size = $file->getSize();
                    $inspeccion->last_modified = now();
                    $inspeccion->file_ext = $extension;
                    $inspeccion->send_status = 'PENDING';
                    $inspeccion->id_proveedor = $idProveedor;
                    $inspeccion->file_path = $path;
                    $inspeccion->id_cotizacion = $idCotizacion;
                    $inspeccion->save();

                    $archivosGuardados[] = [
                        'id' => $inspeccion->id,
                        'nombre' => $inspeccion->file_name,
                        'ruta' => $path,
                        'tamaño' => $inspeccion->file_size
                    ];
                } else {
                    Log::warning('Archivo de inspección inválido:', ['nombre' => $file->getClientOriginalName()]);
                }
            }

            if (empty($archivosGuardados)) {
                return response()->json([
                    'success' => false,
                    'message' => 'No se pudo guardar ningún archivo de inspección. Formatos permitidos: JPG, PNG, GIF, HEIC, HEIF, DNG y videos.'
                ], 400);
            }
            Log::info('Inspección guardada correctamente', ['idProveedor' => $idProveedor, 'idCotizacion' => $idCotizacion]);
            try {
                NotificarRecepcionBodegaJob::dispatch((int) $idProveedor, 'recepcion.fotos');
            } catch (\Throwable $e) {
                Log::error('No se pudo encolar el aviso de fotos de recepción: ' . $e->getMessage());
            }
            $this->validateToSendInspectionMessage($idProveedor, $idCotizacion);
            return response()->json([
                'success' => true,
                'message' => 'Inspección guardada correctamente',
                'data' => [
                    'archivos_guardados' => $archivosGuardados,
                    'total_archivos' => count($archivosGuardados)
                ]
            ]);
        } catch (\Exception $e) {
            Log::error('Error al guardar inspección: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al guardar inspección',
                'error' => $e->getMessage()
            ], 500);
        }
    }
    /**
     * @OA\Post(
     *     path="/carga-consolidada/cotizaciones-proveedores/proveedor/documento",
     *     tags={"Proveedores"},
     *     summary="Guardar documentación",
     *     description="Sube y guarda archivos de documentación para un proveedor",
     *     operationId="saveDocumentation",
     *     security={{"bearerAuth":{}}},
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\MediaType(
     *             mediaType="multipart/form-data",
     *             @OA\Schema(
     *                 @OA\Property(property="idProveedor", type="integer"),
     *                 @OA\Property(property="idCotizacion", type="integer"),
     *                 @OA\Property(property="files", type="array", @OA\Items(type="string", format="binary"))
     *             )
     *         )
     *     ),
     *     @OA\Response(response=200, description="Documentación guardada exitosamente"),
     *     @OA\Response(response=400, description="No se enviaron archivos")
     * )
     */
    public function saveDocumentation(Request $request)
    {
        try {
            $idProveedor = $request->idProveedor;
            $idCotizacion = $request->idCotizacion;

            // Verificar que se hayan enviado archivos
            if (!$request->hasFile('files')) {
                return response()->json([
                    'success' => false,
                    'message' => 'No se han enviado archivos'
                ], 400);
            }
            $files = $request->file('files');

            // Si es un solo archivo, convertirlo en array
            if (!is_array($files)) {
                $files = [$files];
            }

            Log::info('Archivos recibidos:', ['cantidad' => count($files)]);

            $archivosGuardados = [];

            foreach ($files as $file) {
                if ($file->isValid()) {
                    // Generar nombre único para el archivo
                    $filename = time() . '_' . uniqid() . '.' . $file->getClientOriginalExtension();

                    // Guardar archivo en storage
                    $path = $this->storageStoreUpload($file, self::DOCUMENTATION_PATH, $filename);

                    // Crear registro en la base de datos
                    $documentacion = new AlmacenDocumentacion();
                    $documentacion->file_name = $file->getClientOriginalName();
                    $documentacion->file_type = $file->getMimeType();
                    $documentacion->file_size = $file->getSize();
                    $documentacion->last_modified = now();
                    $documentacion->file_ext = $file->getClientOriginalExtension();
                    $documentacion->file_path = $path;
                    $documentacion->id_proveedor = $idProveedor;
                    $documentacion->id_cotizacion = $idCotizacion;
                    $documentacion->save();

                    $archivosGuardados[] = [
                        'id' => $documentacion->id,
                        'nombre' => $documentacion->file_name,
                        'ruta' => $path,
                        'tamaño' => $documentacion->file_size
                    ];

                    Log::info('Archivo guardado:', [
                        'nombre_original' => $file->getClientOriginalName(),
                        'ruta_storage' => $path,
                        'tamaño' => $file->getSize()
                    ]);
                } else {
                    Log::warning('Archivo inválido:', ['nombre' => $file->getClientOriginalName()]);
                }
            }

            if (empty($archivosGuardados)) {
                return response()->json([
                    'success' => false,
                    'message' => 'No se pudo guardar ningún archivo'
                ], 400);
            }

            return response()->json([
                'success' => true,
                'message' => 'Documentación guardada correctamente',
                'data' => [
                    'archivos_guardados' => $archivosGuardados,
                    'total_archivos' => count($archivosGuardados)
                ]
            ]);
        } catch (\Exception $e) {
            Log::error('Error al guardar documentación: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al guardar documentación',
                'error' => $e->getMessage()
            ], 500);
        }
    }
    public function getCotizacionProveedorByIdCotizacion($idCotizacion)
    {
        $proveedores = CotizacionProveedor::with('items')->where('id_cotizacion', $idCotizacion)->get();
        if (!$proveedores) {
            return response()->json([
                'success' => false,
                'message' => 'Proveedores no encontrados'
            ], 404);
        }
        return response()->json([
            'success' => true,
            'data' => $proveedores
        ]);
    }
    public function getCotizacionProveedor($idProveedor)
    {
        try {
            // Eager load contenedor and only the needed fields from cotizacion
            $proveedor = CotizacionProveedor::with([
                'contenedor',
                'cotizacion:id,nombre'
            ])
                ->where('id', $idProveedor)
                ->first();

            if (!$proveedor) {
                return response()->json([
                    'success' => false,
                    'message' => 'Proveedor no encontrado'
                ], 404);
            }

            // Append client name (from cotizacion.nombre) for convenience
            $proveedor->cliente_nombre = optional($proveedor->cotizacion)->nombre;

            return response()->json([
                'success' => true,
                'data' => $proveedor
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al obtener cotización proveedor',
                'error' => $e->getMessage()
            ], 500);
        }
    }
    public function verifyContainerIsCompleted($idcontenedor)
    {
        $user = JWTAuth::parseToken()->authenticate();
        $cotizacion = Cotizacion::where('id_contenedor', $idcontenedor)->first();
        $listaEmbarque = $cotizacion->lista_embarque_url;
        $blFile = $cotizacion->bl_file_url;

        // Buscar si existe proveedor con estado DATOS PROVEEDOR
        $estadoProveedores = CotizacionProveedor::where('id_cotizacion', $idcontenedor)
            ->where('estados', 'DATOS PROVEEDOR')
            ->get();

        $estado = null;
        foreach ($estadoProveedores as $estadoProveedor) {
            if ($estadoProveedor->estado == "DATOS PROVEEDOR") {
                $estado = "DATOS PROVEEDOR";
                break;
            }
        }

        // Preparar los datos para actualizar
        $updateData = [];

        if ($listaEmbarque != null) {
            $updateData['estado_china'] = 'COMPLETADO';
        } else if ($estado == "DATOS PROVEEDOR") {
            // No hacer nada
        } else {
            if ($user->No_Grupo == 'Coordinación') {
                $updateData['estado'] = 'RECIBIENDO';
            }
        }

        // Solo actualizar si hay datos para actualizar
        if (!empty($updateData)) {
            DB::table('carga_consolidada_contenedor')
                ->where('id', $idcontenedor)
                ->update($updateData);
        }
    }

    /**
     * Si el contenedor está PENDIENTE, pasa a RECIBIENDO al primer proveedor en R.
     */
    private function promoteContenedorToRecibiendoIfPendiente($idContenedor)
    {
        if (!$idContenedor) {
            return;
        }

        $contenedor = Contenedor::find($idContenedor);
        if (!$contenedor) {
            return;
        }

        if ($contenedor->estado_china === Contenedor::CONTEDOR_PENDIENTE) {
            $contenedor->estado_china = 'RECIBIENDO';
            $contenedor->estado = 'RECIBIENDO';
            $contenedor->save();
        }
    }

    public function refreshRotuladoStatus($id)
    {
        try {
            $proveedor = CotizacionProveedor::find($id);
            $proveedor->send_rotulado_status = 'PENDING';
            $proveedor->save();
            return response()->json(['success' => true, 'message' => 'Estado actualizado correctamente']);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => 'Error al actualizar estado', 'error' => $e->getMessage()], 500);
        }
    }
    public function forceSendInspection(Request $request)
    {
        try {
            $user = JWTAuth::parseToken()->authenticate();
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Usuario no autenticado'
                ], 401);
            }

            $idContainer = $request->idContainer;
            $idCotizacion = $request->idCotizacion;
            $idsProveedores = $request->proveedores;

            if (empty($idsProveedores) || !is_array($idsProveedores)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Debe proporcionar al menos un proveedor'
                ], 400);
            }

            Log::info("Iniciando proceso de envío de inspección", [
                'id_cotizacion' => $idCotizacion,
                'id_container' => $idContainer,
                'proveedores' => $idsProveedores,
                'user_id' => $user->ID_Usuario
            ]);

            // Obtener dominio del frontend
            $domain = WhatsappTrait::getCurrentRequestDomain();

            // Despachar jobs para cada proveedor
            foreach ($idsProveedores as $idProveedor) {
                SendInspectionMediaJob::dispatch(
                    $idProveedor,
                    $idCotizacion,
                    $idsProveedores,
                    $user->ID_Usuario,
                    $domain
                )->onQueue('importaciones');

                Log::info("Job de inspección despachado", [
                    'id_proveedor' => $idProveedor,
                    'id_cotizacion' => $idCotizacion
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => 'Proceso de inspección iniciado correctamente',
                'data' => [
                    'proveedores_procesados' => count($idsProveedores),
                    'jobs_despachados' => count($idsProveedores),
                    'nota' => 'Los archivos se están procesando en segundo plano'
                ]
            ]);
        } catch (\Exception $e) {
            Log::error('Error en forceSendInspection: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Error al iniciar el proceso de inspección',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Resuelve la ruta de un archivo, manejando tanto rutas locales como URLs externas
     * 
     * @param string $filePath Ruta del archivo (puede ser local o URL)
     * @return string|false Ruta del archivo accesible o false si falla
     */
    private function resolveMediaPath($filePath)
    {
        try {
            Log::info("Resolviendo ruta de archivo: " . $filePath);

            // Verificar si es una URL externa
            if (filter_var($filePath, FILTER_VALIDATE_URL)) {
                Log::info("URL externa detectada, descargando: " . $filePath);
                return $this->downloadExternalMedia($filePath);
            }

            $relative = $this->objectStorage()->normalizeRelativePath($filePath);
            if ($relative && $this->objectStorage()->exists($relative)) {
                $local = $this->storageLocalPath($relative);
                Log::info('Archivo encontrado en object storage: ' . $local);
                return $local;
            }

            if (file_exists($filePath)) {
                Log::info('Archivo encontrado en ruta absoluta: ' . $filePath);
                return $filePath;
            }

            Log::error('Archivo no encontrado en ninguna ruta', [
                'file_path' => $filePath,
                'normalized' => $relative
            ]);

            return false;
        } catch (\Exception $e) {
            Log::error("Error al resolver ruta de archivo: " . $e->getMessage(), [
                'file_path' => $filePath,
                'trace' => $e->getTraceAsString()
            ]);
            return false;
        }
    }

    /**
     * Descarga un archivo desde una URL externa y lo guarda temporalmente
     * 
     * @param string $url URL del archivo a descargar
     * @return string|false Ruta del archivo temporal o false si falla
     */
    private function downloadExternalMedia($url)
    {
        try {
            Log::info("Descargando archivo externo: " . $url);

            // Verificar si cURL está disponible
            if (!function_exists('curl_init')) {
                Log::error("cURL no está disponible en el servidor");
                return false;
            }

            // Inicializar cURL
            $ch = curl_init();

            if (!$ch) {
                Log::error("No se pudo inicializar cURL");
                return false;
            }

            // Configurar opciones de cURL
            curl_setopt_array($ch, [
                CURLOPT_URL => $url,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 5,
                CURLOPT_TIMEOUT => 60,
                CURLOPT_CONNECTTIMEOUT => 30,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => false,
                CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/91.0.4472.124 Safari/537.36',
                CURLOPT_HTTPHEADER => [
                    'Accept: image/*,video/*,*/*',
                    'Accept-Language: es-ES,es;q=0.9,en;q=0.8',
                ],
            ]);

            // Ejecutar la petición
            $fileContent = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            $contentType = curl_getinfo($ch, CURLINFO_CONTENT_TYPE);

            curl_close($ch);

            // Verificar errores
            if ($fileContent === false || !empty($error)) {
                Log::error("Error cURL al descargar archivo: " . $error, ['url' => $url]);
                return false;
            }

            if ($httpCode !== 200) {
                Log::error("Error HTTP al descargar archivo. Código: " . $httpCode, [
                    'url' => $url,
                    'content_type' => $contentType
                ]);
                return false;
            }

            if (empty($fileContent)) {
                Log::error("Archivo descargado está vacío", ['url' => $url]);
                return false;
            }

            // Determinar extensión del archivo
            $extension = $this->getFileExtensionFromUrl($url, $contentType);

            // Crear archivo temporal
            $tempFile = tempnam(sys_get_temp_dir(), 'media_') . '.' . $extension;

            if (file_put_contents($tempFile, $fileContent) === false) {
                Log::error("No se pudo crear el archivo temporal");
                return false;
            }

            Log::info("Archivo descargado exitosamente", [
                'url' => $url,
                'temp_file' => $tempFile,
                'size' => strlen($fileContent),
                'content_type' => $contentType
            ]);

            return $tempFile;
        } catch (\Exception $e) {
            Log::error("Excepción al descargar archivo externo: " . $e->getMessage(), [
                'url' => $url,
                'trace' => $e->getTraceAsString()
            ]);
            return false;
        }
    }

    /**
     * Extensiones de inspección (mismas que el FileUploader del intranet).
     *
     * @return array
     */
    private function allowedInspectionExtensions()
    {
        return [
            'jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'heic', 'heif', 'dng',
            'mp4', 'mov', 'avi', 'mkv', 'webm', 'wmv', 'flv', 'vob',
            'm4v', '3gp', '3g2', 'mj2', 'm2ts', 'm2t', 'm2v', 'm4p', 'm4b', 'm4r',
        ];
    }

    /**
     * MIME de fotos iPhone / DNG (finfo a veces reporta octet-stream).
     *
     * @return array
     */
    private function allowedInspectionMimes()
    {
        return [
            'image/jpeg',
            'image/jpg',
            'image/png',
            'image/gif',
            'image/webp',
            'image/bmp',
            'image/heic',
            'image/heif',
            'image/heic-sequence',
            'image/heif-sequence',
            'image/dng',
            'image/x-adobe-dng',
            'image/x-dng',
            'video/mp4',
            'video/quicktime',
            'video/x-msvideo',
            'video/x-matroska',
            'video/webm',
            'video/x-ms-wmv',
            'video/x-flv',
            'video/3gpp',
            'video/3gpp2',
        ];
    }

    /**
     * @param  \Illuminate\Http\UploadedFile  $file
     * @return bool
     */
    private function isValidInspectionUpload($file)
    {
        $ext = strtolower((string) $file->getClientOriginalExtension());
        if ($ext !== '' && in_array($ext, $this->allowedInspectionExtensions(), true)) {
            return true;
        }

        $mime = strtolower((string) $file->getMimeType());
        if ($mime !== '' && in_array($mime, $this->allowedInspectionMimes(), true)) {
            return true;
        }

        if ($this->looksLikeHeic($file) || $this->looksLikeDng($file)) {
            return true;
        }

        return false;
    }

    /**
     * @param  \Illuminate\Http\UploadedFile  $file
     * @return string
     */
    private function normalizeInspectionMime($file)
    {
        $ext = strtolower((string) $file->getClientOriginalExtension());
        $mime = strtolower((string) $file->getMimeType());

        if (in_array($ext, ['heic', 'heif'], true) || $this->looksLikeHeic($file)) {
            return $ext === 'heif' ? 'image/heif' : 'image/heic';
        }
        if ($ext === 'dng' || $this->looksLikeDng($file)) {
            return 'image/x-adobe-dng';
        }
        if ($mime !== '' && $mime !== 'application/octet-stream') {
            return $mime;
        }

        return $mime ?: 'application/octet-stream';
    }

    /**
     * @param  string  $mime
     * @return string|null
     */
    private function inspectionExtensionFromMime($mime)
    {
        $mime = strtolower(strtok($mime, ';'));
        $map = [
            'image/heic' => 'heic',
            'image/heif' => 'heif',
            'image/dng' => 'dng',
            'image/x-adobe-dng' => 'dng',
            'image/x-dng' => 'dng',
            'image/jpeg' => 'jpg',
            'image/jpg' => 'jpg',
            'image/png' => 'png',
            'image/gif' => 'gif',
        ];

        return isset($map[$mime]) ? $map[$mime] : null;
    }

    /**
     * @param  \Illuminate\Http\UploadedFile  $file
     * @return bool
     */
    private function looksLikeHeic($file)
    {
        $path = $file->getRealPath();
        if (!$path || !is_readable($path)) {
            return false;
        }
        $header = @file_get_contents($path, false, null, 0, 16);
        if ($header === false || strlen($header) < 12) {
            return false;
        }
        $brand = substr($header, 8, 4);

        return substr($header, 4, 4) === 'ftyp'
            && in_array($brand, ['heic', 'heix', 'heif', 'mif1', 'msf1'], true);
    }

    /**
     * @param  \Illuminate\Http\UploadedFile  $file
     * @return bool
     */
    private function looksLikeDng($file)
    {
        $path = $file->getRealPath();
        if (!$path || !is_readable($path)) {
            return false;
        }
        $header = @file_get_contents($path, false, null, 0, 4);
        if ($header === false) {
            return false;
        }

        return $header === "II*\x00" || $header === "MM\x00*";
    }

    /**
     * Obtiene la extensión de archivo basada en la URL y content-type
     * 
     * @param string $url URL del archivo
     * @param string $contentType Content-Type del archivo
     * @return string Extensión del archivo
     */
    private function getFileExtensionFromUrl($url, $contentType = null)
    {
        // Intentar obtener extensión de la URL
        $pathInfo = pathinfo(parse_url($url, PHP_URL_PATH));
        if (!empty($pathInfo['extension'])) {
            return strtolower($pathInfo['extension']);
        }

        // Si no hay extensión en la URL, usar content-type
        if ($contentType) {
            $mimeToExtension = [
                'image/jpeg' => 'jpg',
                'image/png' => 'png',
                'image/gif' => 'gif',
                'image/webp' => 'webp',
                'image/heic' => 'heic',
                'image/heif' => 'heif',
                'image/dng' => 'dng',
                'image/x-adobe-dng' => 'dng',
                'video/mp4' => 'mp4',
                'video/avi' => 'avi',
                'video/mov' => 'mov',
                'video/wmv' => 'wmv',
                'application/pdf' => 'pdf'
            ];

            $mainType = strtok($contentType, ';'); // Remover parámetros como charset
            if (isset($mimeToExtension[$mainType])) {
                return $mimeToExtension[$mainType];
            }
        }

        // Por defecto, usar extensión genérica
        return 'tmp';
    }
    public function forceSendRotulado(Request $request)
    {
        try {
            $user = JWTAuth::parseToken()->authenticate();
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Usuario no autenticado'
                ], 401);
            }

            $idCotizacion = $request->idCotizacion;
            $idContainer = $request->idContainer;
            $idsProveedores = $request->proveedores;

            $cotizacion = Cotizacion::where('id', $idCotizacion)->first();
            if ($cotizacion) {
                $bloqueadoConfirmado = $this->respuestaRotuladoRequiereConfirmado($cotizacion);
                if ($bloqueadoConfirmado) {
                    return $bloqueadoConfirmado;
                }
                $descarga = $this->respuestaRotuladoDescarga($cotizacion, $idsProveedores);
                if ($descarga) {
                    return $descarga;
                }
                $bloqueado = $this->respuestaRotuladoDeshabilitado($cotizacion);
                if ($bloqueado) {
                    return $bloqueado;
                }
            }

            Log::info("Iniciando proceso de envío de rotulado", [
                'id_cotizacion' => $idCotizacion,
                'id_container' => $idContainer,
                'proveedores' => $idsProveedores,
                'user_id' => $user->ID_Usuario
            ]);

            // Obtener dominio del frontend
            $domain = WhatsappTrait::getCurrentRequestDomain();

            // Despachar el job para procesar en segundo plano
            ForceSendRotuladoJob::dispatch($idCotizacion, $idsProveedores, $idContainer, $domain)->onQueue('importaciones');

            Log::info("Job ForceSendRotuladoJob despachado", [
                'id_cotizacion' => $idCotizacion,
                'id_container' => $idContainer,
                'proveedores' => $idsProveedores,
                'user_id' => $user->ID_Usuario
            ]);

            return response()->json([
                'success' => true,
                'message' => "Proceso de rotulado iniciado. Los mensajes se enviarán en segundo plano.",
                'data' => [
                    'id_cotizacion' => $idCotizacion,
                    'id_container' => $idContainer,
                    'proveedores' => $idsProveedores
                ]
            ]);
        } catch (\Exception $e) {
            Log::error('Error en forceSendRotulado: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al procesar envío de rotulado',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Vista previa del recordatorio de inicial: mensaje y Excel de cotización inicial (CDN).
     */
    public function previewCobrando($idCotizacion)
    {
        try {
            $result = app(ReminderInicialWhatsappService::class)->preview((int) $idCotizacion);
            if (empty($result['success'])) {
                return response()->json([
                    'success' => false,
                    'message' => $result['message'] ?? 'No se pudo armar la vista previa',
                ], 404);
            }

            return response()->json($result);
        } catch (\Exception $e) {
            Log::error('Error en previewCobrando: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'success' => false,
                'message' => 'Error al armar la vista previa: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Forzar envío de mensaje de cobranza (recordatorio de inicial).
     * Encola y responde de inmediato; el WhatsApp se envía en segundo plano.
     */
    public function forceSendCobrando(Request $request)
    {
        try {
            $user = JWTAuth::parseToken()->authenticate();
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Usuario no autenticado'
                ], 401);
            }

            $idCotizacion = (int) $request->idCotizacion;
            $idContainer = (int) $request->idContainer;

            $preview = app(ReminderInicialWhatsappService::class)->preview($idCotizacion);
            if (empty($preview['success'])) {
                return response()->json([
                    'success' => false,
                    'message' => $preview['message'] ?? 'Cotización no encontrada',
                ], 404);
            }

            Log::info("Iniciando proceso de envío de cobranza", [
                'id_cotizacion' => $idCotizacion,
                'id_container' => $idContainer,
                'user_id' => $user->ID_Usuario
            ]);

            $domain = WhatsappTrait::getCurrentRequestDomain();
            app(ReminderInicialWhatsappService::class)->enqueue($idCotizacion, $idContainer, $domain);

            Log::info("Job ForceSendCobrandoJob despachado", [
                'id_cotizacion' => $idCotizacion,
                'id_container' => $idContainer,
                'user_id' => $user->ID_Usuario
            ]);

            return response()->json([
                'success' => true,
                'message' => 'El recordatorio se está enviando al cliente',
                'data' => [
                    'id_cotizacion' => $idCotizacion,
                    'id_container' => $idContainer
                ]
            ]);
        } catch (\Exception $e) {
            Log::error('Error en forceSendCobrando: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al procesar envío de cobranza',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    public function forceSendMove(Request $request)
    {
        DB::beginTransaction();

        try {
            $user = JWTAuth::parseToken()->authenticate();
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Usuario no autenticado'

                ], 401);
            }

            $idContainer = $request->idContainer;
            $idContainerDestino = $request->idContainerDestino;
            $idContainerPagoDestino = $request->idContainerPagoDestino;
            $idCotizacion = $request->idCotizacion;
            $proveedores = $request->proveedores;
            //busca la cotizacion con ese id , clona su datos pero con el id_contenedor de idContainerDestino y luego mueve los proveedores con los id des proveedores([1,2,3]) a la nueva cotizacion cambiando el id_cotizacion  a la nueva cotizacion y tambien cambia el id_contenedor de los proveedores a idContainerDestino y id_contenedor_pago  a idContainerPagoDestino y luego actualiza los datos de la nueva cotizacion y los proveedores
            $cotizacion = Cotizacion::find($idCotizacion);

            $cotizacionDestino = $cotizacion->replicate();
            $cotizacion->id_contenedor_pago = $idContainerPagoDestino;
            $cotizacion->id_contenedor_destino = $idContainerDestino;
            $cotizacion->save();
            $uuid = Str::uuid()->toString();
            $cotizacionDestino->uuid = $uuid;
            $cotizacionDestino->id_contenedor = $idContainerDestino;
            $cotizacionDestino->id_contenedor_pago = $idContainerPagoDestino;
            $cotizacionDestino->id_contenedor_destino = $idContainerDestino;
            $cotizacionDestino->save();
            $proveedorIds = collect($proveedores)->map(fn ($id) => (int) $id)->filter()->unique()->values();
            $proveedoresEnOrigen = CotizacionProveedor::where('id_cotizacion', $cotizacion->id)->count();
            if ($proveedorIds->isNotEmpty()) {
                CotizacionProveedor::whereIn('id', $proveedorIds)->update([
                    'id_cotizacion' => $cotizacionDestino->id,
                    'id_contenedor' => $idContainerDestino,
                    'id_contenedor_pago' => $idContainerPagoDestino,
                ]);
            }
            $esCargaEntera = $proveedorIds->isNotEmpty() && $proveedorIds->count() >= $proveedoresEnOrigen;
            if ($esCargaEntera) {
                $idContenedorCobro = (int) ($idContainerPagoDestino ?: $idContainerDestino);
                Pago::where('id_cotizacion', $cotizacion->id)->update([
                    'id_cotizacion' => $cotizacionDestino->id,
                    'id_contenedor' => $idContenedorCobro,
                ]);
            }
            app(SeguimientoConsolidadoDriveCellRepository::class)->reassignManualCells(
                $proveedorIds->all(),
                (int) $idContainer,
                (int) $idContainerDestino
            );

            Log::info("Iniciando proceso de envío de movimiento", [
                'id_container' => $idContainer,
                'id_container_destino' => $idContainerDestino,
                'id_container_pago_destino' => $idContainerPagoDestino,
                'id_cotizacion' => $idCotizacion,
                'proveedores' => $proveedores,
                'user_id' => $user->ID_Usuario
            ]);
            DB::commit();

            app(SeguimientoConsolidadoDriveService::class)->queueSyncIfLinked((int) $idContainer);
            app(SeguimientoConsolidadoDriveService::class)->queueSyncIfLinked((int) $idContainerDestino);

            return response()->json([
                'success' => true,
                'message' => 'Cotización movida correctamente',
                'data' => [
                    'id_cotizacion' => $idCotizacion,
                    'id_container' => $idContainer,
                    'id_container_destino' => $idContainerDestino,
                    'id_container_pago_destino' => $idContainerPagoDestino,
                    'proveedores' => $proveedores
                ]
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error en forceSendMove: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al procesar envío de movimiento',
                'error' => $e->getMessage()
            ], 500);
        } finally {
        }
    }
    public function forceSendRecordatorioDatosProveedor(Request $request)
    {
        $idCotizacion = $request->idCotizacion;
        $idContainer = $request->idContainer;
        $proveedores = $request->proveedores;

        try {
            $user = JWTAuth::parseToken()->authenticate();
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Usuario no autenticado'
                ], 401);
            }

            // Obtener dominio del frontend
            $domain = WhatsappTrait::getCurrentRequestDomain();

            // Despachar el Job para procesar el envío de manera asíncrona
            SendRecordatorioDatosProveedorJob::dispatch($idCotizacion, $idContainer, $proveedores, $domain)->onQueue('importaciones');

            return response()->json([
                'success' => true,
                'message' => 'Recordatorio de datos de proveedor programado para envío',
                'data' => [
                    'id_cotizacion' => $idCotizacion,
                    'id_container' => $idContainer,
                    'proveedores' => $proveedores
                ]
            ]);
        } catch (\Exception $e) {
            Log::error('Error en forceSendRecordatorioDatosProveedor: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al procesar envío de recordatorio de datos de proveedor',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Formatear número de teléfono para WhatsApp
     *
     * @param string $telefono
     * @return string
     */
    private function formatPhoneNumber($telefono)
    {
        // Remover espacios y caracteres especiales
        $telefono = preg_replace('/[^0-9]/', '', $telefono);

        // Si no tiene código de país, agregar +51 (Perú)
        if (strlen($telefono) === 9) {
            $telefono = '51' . $telefono;
        } elseif (strlen($telefono) === 10 && substr($telefono, 0, 1) === '0') {
            $telefono = '51' . substr($telefono, 1);
        }

        return $telefono . '@c.us';
    }
    public function downloadEmbarque($idContenedor, Request $request)
    {
        try {
            // Obtener usuario autenticado
            $user = JWTAuth::parseToken()->authenticate();
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Usuario no autenticado'
                ], 401);
            }

            $rol = $user->getNombreGrupo();

            if (!Contenedor::where('id', $idContenedor)->exists()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Contenedor no encontrado'
                ], 404);
            }

            $estadoChina = $request->estado_china ?? 'todos';
            $search = $request->search ?? '';
            $idCotizacion = $request->input('idCotizacion', $request->input('id_cotizacion'));

            // Usar la misma lógica de filtros que getContenedorCotizacionProveedores
            $query = DB::table('contenedor_consolidado_cotizacion AS main')
                ->select([
                    'main.*',
                    'U.No_Nombres_Apellidos'
                ])
                ->leftJoin('contenedor_consolidado_tipo_cliente AS TC', 'TC.id', '=', 'main.id_tipo_cliente')
                ->leftJoin('usuario AS U', 'U.ID_Usuario', '=', 'main.id_usuario')
                ->where('main.id_contenedor', $idContenedor)
                ->whereNull('main.deleted_at');

            if (!empty($search)) {
                $this->filtrarBusquedaEmbarque($query, $search);
            }
            if (!empty($idCotizacion)) {
                $query->where('main.id', $idCotizacion);
            }

            if ($request->has('estado_coordinacion') || $request->has('estado_china')) {
                $query->whereExists(function ($sub) use ($request) {
                    $sub->select(DB::raw(1))
                        ->from('contenedor_consolidado_cotizacion_proveedores as proveedores')
                        ->whereRaw('proveedores.id_cotizacion = main.id');

                    $sub->where(function ($q) use ($request) {
                        if ($request->has('estado_coordinacion') && $request->estado_coordinacion != 'todos') {
                            $q->where('proveedores.estados', $request->estado_coordinacion);
                        }
                        if ($request->has('estado_china') && $request->estado_china != 'todos') {
                            $q->orWhereIn('proveedores.estados_proveedor', \App\Support\CargaConsolidada\FiltroEstadoProveedor::valores($request->estado_china));
                        }
                    });
                });
            }

            // Aplicar filtros de rol
            switch ($rol) {
                case Usuario::ROL_COTIZADOR:
                    if (!Usuario::cotizadorVeProspectosDeTodos($user->getIdUsuario())) {
                        $query->where('main.id_usuario', $user->getIdUsuario());
                    }
                    break;

                case Usuario::ROL_DOCUMENTACION:
                    $query->where('main.estado_cotizador', 'CONFIRMADO');
                    break;

                case Usuario::ROL_COORDINACION:
                    $query->where('main.estado_cotizador', 'CONFIRMADO');
                    break;

                case Usuario::ROL_ALMACEN_CHINA:
                case Usuario::ROL_ENCARGADO_CHINA:
                    ClientesVisibility::applyConfirmadoParaBd($query, 'main');
                    break;
            }

            // Aplicar filtro whereNull después de los filtros de rol
            $query->whereNull('main.id_cliente_importacion');
            $query->orderBy('main.id', 'asc');

            // Obtener todas las cotizaciones sin paginación para el export
            $cotizaciones = $query->get();

            // Procesar datos igual que en getContenedorCotizacionProveedores
            $dataProcessed = collect($cotizaciones)->map(function ($item) use ($user, $estadoChina, $rol, $search) {
                // Obtener proveedores por separado
                $proveedoresQuery = DB::table('contenedor_consolidado_cotizacion_proveedores')
                    ->where('id_cotizacion', $item->id)
                    ->select([
                        'id',
                        'qty_box',
                        'qty_pallet_china',
                        'peso',
                        'peso_china',
                        'id_cotizacion',
                        'cbm_total',
                        'cbm_imo',
                        'supplier',
                        'code_supplier',
                        'estados_proveedor',
                        'estados',
                        'supplier_phone',
                        'cbm_total_china',
                        'qty_box_china',
                        'products',
                        'estado_china',
                        'arrive_date_china',
                        'send_rotulado_status'
                    ])
                    ->orderBy('id')
                    ->get()
                    ->toArray();

                // Convertir a array asociativo y agregar id_proveedor
                $proveedores = array_map(function ($proveedor) {
                    $proveedorArray = (array)$proveedor;
                    $proveedorArray['id_proveedor'] = $proveedorArray['id'];
                    return $proveedorArray;
                }, $proveedoresQuery);

                // Forzar que siempre sea un array indexado numéricamente
                $proveedores = array_values($proveedores);

                // Filtrar proveedores por estado_china si es necesario
                if (Usuario::esRolAlmacenChina($rol) && \App\Support\CargaConsolidada\FiltroEstadoProveedor::valores($estadoChina) !== []) {
                    $proveedores = array_filter($proveedores, function ($proveedor) use ($estadoChina) {
                        return in_array($proveedor['estados_proveedor'] ?? '', \App\Support\CargaConsolidada\FiltroEstadoProveedor::valores($estadoChina), true);
                    });
                    // Reindexar después del filtro para mantener índices secuenciales
                    $proveedores = array_values($proveedores);
                }

                return [
                    'id' => $item->id,
                    'id_contenedor' => $item->id_contenedor,
                    'id_usuario' => $item->id_usuario,
                    'id_contenedor_pago' => $item->id_contenedor_pago,
                    'id_tipo_cliente' => $item->id_tipo_cliente,
                    'nombre' => $item->nombre,
                    'telefono' => $item->telefono,
                    'estado_cotizador' => $item->estado_cotizador,
                    'fecha_confirmacion' => $item->fecha_confirmacion,
                    'No_Nombres_Apellidos' => $item->No_Nombres_Apellidos,
                    'proveedores' => $proveedores,
                ];
            })->filter()->values();

            // Generar el Excel usando la clase Export
            return Excel::download(new EmbarqueExport($dataProcessed->toArray()), 'embarque_' . $idContenedor . '_' . date('Y-m-d_H-i-s') . '.xlsx');
        } catch (\Exception $e) {
            Log::error('Error en downloadEmbarque: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al generar el archivo de embarque',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    public function validarRotulado(Request $request)
    {
        $idCotizacion = $request->idCotizacion ?: $request->id_cotizacion;
        $cotizacion = Cotizacion::find($idCotizacion);
        if (!$cotizacion) {
            return response()->json([
                'success' => false,
                'message' => 'Cotización no encontrada',
            ], 404);
        }

        $bloqueadoConfirmado = $this->respuestaRotuladoRequiereConfirmado($cotizacion);
        if ($bloqueadoConfirmado) {
            return $bloqueadoConfirmado;
        }

        // Socio sin Meta propio: el rotulado se descarga, no depende del flag de envíos
        $descarga = app(RotuladoDescargaService::class);
        if (!$descarga->aplicaDescarga($descarga->organizacionIdDeCotizacion($cotizacion))) {
            $bloqueado = $this->respuestaRotuladoDeshabilitado($cotizacion);
            if ($bloqueado) {
                return $bloqueado;
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'La cotización puede cambiar a rotulado.',
        ]);
    }

    public function sendRotulado(Request $request)
    {

        $idCotizacion = $request->idCotizacion;
        $proveedores = $request->proveedores;
        $cotizacion = Cotizacion::find($idCotizacion);
        $total_movilidad_personal = $request->total_movilidad_personal ?? 0;
        if (!$cotizacion) {
            return response()->json([
                'success' => false,
                'message' => 'Cotización no encontrada'
            ], 404);
        }

        if (!$proveedores) {
            return response()->json([
                'success' => false,
                'message' => 'Proveedores no encontrados'
            ], 404);
        }

        $bloqueadoConfirmado = $this->respuestaRotuladoRequiereConfirmado($cotizacion);
        if ($bloqueadoConfirmado) {
            return $bloqueadoConfirmado;
        }

        $jobResponse = $this->procesarEstadoRotuladoJob($cotizacion->nombre, $cotizacion->carga, $proveedores, $idCotizacion, $total_movilidad_personal);
        if ($jobResponse instanceof \Illuminate\Http\JsonResponse) {
            $payload = $jobResponse->getData(true);
            if (is_array($payload) && array_key_exists('success', $payload) && empty($payload['success'])) {
                return $jobResponse;
            }
            if (is_array($payload) && !empty($payload['data']['download_url'])) {
                return $jobResponse;
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Rotulado enviado correctamente'
        ]);
    }
    public function getUnsignedServiceContract($uuid)
    {
        $cotizacion = Cotizacion::where('uuid', $uuid)->first();
        if (!$cotizacion) {
            return response()->json([
                'success' => false,
                'message' => 'Cotización no encontrada'
            ], 404);
        }
        return response()->json([
            'success' => true,
            'message' => 'Contrato de servicio no firmado',
            'data' => [
                'cotizacion_contrato_url' => $this->cdnStorageUrl($cotizacion->cotizacion_contrato_url),
                'cotizacion_contrato_firmado_url' => $this->cdnStorageUrl($cotizacion->cotizacion_contrato_firmado_url),
                'uuid' => $cotizacion->uuid,
                'cod_contrato' => $cotizacion->cod_contract
            ]
        ]);
    }

    /**
     * Sirve el PDF del contrato (sin depender del CDN / CORS del navegador).
     */
    public function streamServiceContractPdf($uuid)
    {
        $cotizacion = Cotizacion::where('uuid', $uuid)->first();
        if (!$cotizacion) {
            return response()->json(['success' => false, 'message' => 'Cotización no encontrada'], 404);
        }

        $dbPath = $cotizacion->cotizacion_contrato_firmado_url ?: $cotizacion->cotizacion_contrato_url;
        if (empty($dbPath)) {
            return response()->json(['success' => false, 'message' => 'Contrato no disponible'], 404);
        }

        $uploadPath = $this->storageUploadPathFromDb($dbPath);
        if ($uploadPath === null || $uploadPath === '') {
            return response()->json(['success' => false, 'message' => 'Ruta de contrato inválida'], 404);
        }

        if (!$this->objectStorage()->exists($uploadPath)) {
            return response()->json(['success' => false, 'message' => 'Archivo de contrato no encontrado'], 404);
        }

        $stream = $this->objectStorage()->readStream($uploadPath);
        if ($stream === false || $stream === null) {
            return response()->json(['success' => false, 'message' => 'No se pudo leer el contrato'], 500);
        }

        $origin = request()->header('origin');
        $allowedOrigin = '*';
        if ($origin && (
            preg_match('#^https?://(.*\.)?probusiness\.pe(:\d+)?$#i', $origin)
            || preg_match('#^http://localhost(:\d+)?$#i', $origin)
        )) {
            $allowedOrigin = $origin;
        }

        $filename = 'contrato_' . ($cotizacion->cod_contract ?: $uuid) . '.pdf';

        return response()->stream(function () use ($stream) {
            fpassthru($stream);
            if (is_resource($stream)) {
                fclose($stream);
            }
        }, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $filename . '"',
            'Access-Control-Allow-Origin' => $allowedOrigin,
            'Access-Control-Allow-Methods' => 'GET, OPTIONS',
            'Access-Control-Allow-Headers' => 'Content-Type, Authorization, Range',
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    public function signServiceContract($uuid, Request $request)
    {
        try {
            $cotizacion = Cotizacion::where('uuid', $uuid)->first();
            if (!$cotizacion) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cotización no encontrada'
                ], 404);
            }

            // Validar que se haya enviado el archivo firmado
            if (!$request->hasFile('signed_file')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Archivo firmado requerido'
                ], 400);
            }

            $signedFile = $request->file('signed_file');

            // Validar que sea un archivo válido
            if (!$signedFile->isValid()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Archivo inválido'
                ], 400);
            }
            // Verificar si es una imagen para generar contrato con firma
            $mimeType = $signedFile->getMimeType();
            $isImage = in_array($mimeType, ['image/png', 'image/jpeg', 'image/jpg', 'image/gif']);
            $pdfFilename = sprintf('%s_signed_contract_%s.pdf', $uuid, now()->format('Y-m-d_H-i-s'));

            if ($isImage) {
                // Generar contrato completo con firma
                $relativePath = 'contratos/' . $pdfFilename;

                // Obtener información del contenedor para el contrato
                $contenedor = \App\Models\CargaConsolidada\Contenedor::find($cotizacion->id_contenedor);
                $carga = $contenedor ? $contenedor->carga : 'N/A';

                // Convertir firma a base64
                $imagePath = $signedFile->getPathname();
                $imageData = base64_encode(file_get_contents($imagePath));
                $signatureBase64 = 'data:' . $mimeType . ';base64,' . $imageData;

                // Datos para la vista del contrato firmado
                $viewData = [
                    'fecha' => date('d-m-Y'),
                    'cliente_nombre' => $cotizacion->nombre,
                    'cliente_documento' => $cotizacion->documento,
                    'cliente_domicilio' => $cotizacion->direccion ?? null,
                    'carga' => $carga,
                    'logo_contrato_url' => BrandLogoPaths::contrato(),
                    'signature_base64' => $signatureBase64,
                    'cod_contract' => $cotizacion->cod_contract,
                    'cod_contract_calculator' => optional($cotizacion->calculadoraImportacion)->cod_cotizacion,
                ];

                // Renderizar vista del contrato con firma
                $contractHtml = view('contracts.contrato_firmado', $viewData)->render();

                // Configurar DomPDF
                if (function_exists('set_time_limit')) {
                    @set_time_limit(120);
                }
                ini_set('memory_limit', '512M');

                $options = new \Dompdf\Options();
                $options->set('isHtml5ParserEnabled', true);
                $options->set('defaultFont', 'DejaVu Sans');

                $dompdf = new \Dompdf\Dompdf($options);
                $dompdf->loadHtml($contractHtml);
                $dompdf->setPaper('A4', 'portrait');

                Log::info('Iniciando renderizado PDF firmado para cotizacion ' . $cotizacion->id);
                $start = microtime(true);
                $dompdf->render();
                $duration = microtime(true) - $start;
                Log::info('Renderizado PDF firmado completado en ' . round($duration, 2) . 's para cotizacion ' . $cotizacion->id);

                $pdfContent = $dompdf->output();

                if ($pdfContent === '' || $pdfContent === false) {
                    throw new \RuntimeException('DomPDF no generó el contrato firmado');
                }

                $uploadPath = $relativePath;
                $cdnDbPath = $this->storagePutContentsForCdn($uploadPath, $pdfContent);
                $filename = $pdfFilename;
            } else {
                $filename = $pdfFilename;
                $uploadPath = $this->storageStoreUpload(
                    $signedFile,
                    'contratos',
                    $filename
                );
                $cdnDbPath = $this->storageFinalizeCdnPath($uploadPath);
            }

            $cotizacion->cotizacion_contrato_firmado_url = $cdnDbPath;
            $cotizacion->save();
            // Enviar mensaje de WhatsApp con el contrato firmado
            $telefono = $cotizacion->telefono;
            $telefono = preg_replace('/\s+/', '', $telefono);
            $telefono = $telefono ? $telefono . '@c.us' : '';

            $message = 'Hola ' . $cotizacion->nombre . ', te envío el contrato de servicio firmado.';

            $finalFilePath = $this->storageLocalPath($uploadPath);
            $fileName = 'contrato_' . $cotizacion->cod_contract . '.pdf';
            $this->setWhatsappFlujo('cotizacion_pdf');
            $this->sendMedia($finalFilePath, 'application/pdf', $message, $telefono, 10, 'ventas', $fileName);

            Log::info('Contrato firmado guardado exitosamente', [
                'uuid' => $uuid,
                'filename' => $filename,
                'cotizacion_id' => $cotizacion->id,
                'mime_type' => $mimeType,
                'is_image' => $isImage,
                'upload_path' => $uploadPath,
                'cdn_db_path' => $cdnDbPath,
                'final_file_path' => $finalFilePath
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Contrato de servicio firmado correctamente',
                'data' => [
                    'signed_contract_url' => $this->cdnStorageUrl($cdnDbPath)
                ]
            ]);
        } catch (\Exception $e) {
            Log::error('Error al firmar contrato: ' . $e->getMessage(), [
                'uuid' => $uuid,
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Error al procesar el contrato firmado',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Crea notificaciones para Coordinación y Cotizador cuando se contacta a un proveedor en China
     */
    private function crearNotificacionesProveedorContactado($cotizacion, $proveedor, $supplierCode, $carga, $arriveDate, $usuarioActual)
    {
        try {
            if (!$usuarioActual) {
                Log::warning('Usuario actual no encontrado al contactar proveedor en China');
                return;
            }

            // Crear la notificación para Coordinación
            $rolCoordinacion = Usuario::ROL_COORDINACION;
            Log::info('Creando notificación para Coordinación', [
                'rol_coordinacion' => $rolCoordinacion,
                'rol_constante' => Usuario::ROL_COORDINACION,
                'supplier_code' => $supplierCode,
                'cotizacion_id' => $cotizacion->id
            ]);

            $notificacionCoordinacion = Notificacion::create([
                'titulo' => 'Proveedor Contactado en China',
                'mensaje' => "El usuario {$usuarioActual->No_Nombres_Apellidos} contactó al proveedor con código {$supplierCode} del cliente {$cotizacion->nombre}",
                'descripcion' => "Cliente: {$cotizacion->nombre} | Código Proveedor: {$supplierCode} | Contenedor: #{$carga} | Fecha de llegada: {$arriveDate}",
                'modulo' => Notificacion::MODULO_CARGA_CONSOLIDADA,
                'rol_destinatario' => Usuario::ROL_COORDINACION,
                'navigate_to' => 'cargaconsolidada/abiertos/cotizaciones',
                'navigate_params' => json_encode([
                    'idContenedor' => $cotizacion->id_contenedor,
                    'tab' => 'prospectos',
                    'idCotizacion' => $cotizacion->id
                ]),
                'tipo' => Notificacion::TIPO_INFO,
                'icono' => 'mdi:phone-outgoing',
                'prioridad' => Notificacion::PRIORIDAD_MEDIA,
                'referencia_tipo' => 'proveedor',
                'referencia_id' => $proveedor->id,
                'activa' => true,
                'creado_por' => $usuarioActual->ID_Usuario,
                'configuracion_roles' => json_encode([
                    Usuario::ROL_COORDINACION => [
                        'titulo' => 'Proveedor Contactado - China',
                        'mensaje' => "Proveedor {$supplierCode} contactado del cliente {$cotizacion->nombre}",
                        'descripcion' => "Fecha de llegada: {$arriveDate} | Contenedor: #{$carga}"
                    ]
                ])
            ]);

            // Crear la notificación para Cotizador
            $notificacionCotizador = Notificacion::create([
                'titulo' => 'Proveedor Contactado en China',
                'mensaje' => "El usuario {$usuarioActual->No_Nombres_Apellidos} contactó al proveedor con código {$supplierCode} del cliente {$cotizacion->nombre}",
                'descripcion' => "Cliente: {$cotizacion->nombre} | Código Proveedor: {$supplierCode} | Contenedor: #{$carga} | Fecha de llegada: {$arriveDate}",
                'modulo' => Notificacion::MODULO_CARGA_CONSOLIDADA,
                'rol_destinatario' => Usuario::ROL_COTIZADOR,
                'navigate_to' => 'cargaconsolidada/abiertos/cotizaciones',
                'navigate_params' => json_encode([
                    'idContenedor' => $cotizacion->id_contenedor,
                    'tab' => 'prospectos',
                    'idCotizacion' => $cotizacion->id
                ]),
                'tipo' => Notificacion::TIPO_INFO,
                'icono' => 'mdi:phone-outgoing',
                'prioridad' => Notificacion::PRIORIDAD_MEDIA,
                'referencia_tipo' => 'proveedor',
                'referencia_id' => $proveedor->id,
                'activa' => true,
                'creado_por' => $usuarioActual->ID_Usuario,
                'configuracion_roles' => json_encode([
                    Usuario::ROL_COTIZADOR => [
                        'titulo' => 'Proveedor Contactado - China',
                        'mensaje' => "Proveedor {$supplierCode} contactado del cliente {$cotizacion->nombre}",
                        'descripcion' => "Fecha de llegada: {$arriveDate} | Contenedor: #{$carga}"
                    ]
                ])
            ]);
            //notificar tambien al jefe de ventas
            $notificacionJefeVentas = Notificacion::create([
                'titulo' => 'Proveedor Contactado en China',
                'mensaje' => "El usuario {$usuarioActual->No_Nombres_Apellidos} contactó al proveedor con código {$supplierCode} del cliente {$cotizacion->nombre}",
                'descripcion' => "Cliente: {$cotizacion->nombre} | Código Proveedor: {$supplierCode} | Contenedor: #{$carga} | Fecha de llegada: {$arriveDate}",
                'modulo' => Notificacion::MODULO_CARGA_CONSOLIDADA,
                'usuario_destinatario' => Usuario::ID_JEFE_VENTAS,
                'rol_destinatario' => Usuario::ROL_COTIZADOR,
                'navigate_to' => 'cargaconsolidada/abiertos/cotizaciones',
                'navigate_params' => json_encode([
                    'idContenedor' => $cotizacion->id_contenedor,
                    'tab' => 'prospectos',
                    'idCotizacion' => $cotizacion->id
                ]),
                'tipo' => Notificacion::TIPO_INFO,
                'icono' => 'mdi:phone-outgoing',
                'prioridad' => Notificacion::PRIORIDAD_MEDIA,
                'referencia_tipo' => 'proveedor',
                'referencia_id' => $proveedor->id,
                'activa' => true,
                'creado_por' => $usuarioActual->ID_Usuario,
                'configuracion_roles' => json_encode([
                    Usuario::ROL_COTIZADOR => [
                        'titulo' => 'Proveedor Contactado - China',
                        'mensaje' => "Proveedor {$supplierCode} contactado del cliente {$cotizacion->nombre}",
                        'descripcion' => "Fecha de llegada: {$arriveDate} | Contenedor: #{$carga}"
                    ]
                ])
            ]);
            //notificar tambien a RRHH (mismos accesos que jefe de ventas)
            $notificacionRRHH = Notificacion::create([
                'titulo' => 'Proveedor Contactado en China',
                'mensaje' => "El usuario {$usuarioActual->No_Nombres_Apellidos} contactó al proveedor con código {$supplierCode} del cliente {$cotizacion->nombre}",
                'descripcion' => "Cliente: {$cotizacion->nombre} | Código Proveedor: {$supplierCode} | Contenedor: #{$carga} | Fecha de llegada: {$arriveDate}",
                'modulo' => Notificacion::MODULO_CARGA_CONSOLIDADA,
                'rol_destinatario' => Usuario::ROL_RRHH,
                'navigate_to' => 'cargaconsolidada/abiertos/cotizaciones',
                'navigate_params' => json_encode([
                    'idContenedor' => $cotizacion->id_contenedor,
                    'tab' => 'prospectos',
                    'idCotizacion' => $cotizacion->id
                ]),
                'tipo' => Notificacion::TIPO_INFO,
                'icono' => 'mdi:phone-outgoing',
                'prioridad' => Notificacion::PRIORIDAD_MEDIA,
                'referencia_tipo' => 'proveedor',
                'referencia_id' => $proveedor->id,
                'activa' => true,
                'creado_por' => $usuarioActual->ID_Usuario,
                'configuracion_roles' => json_encode([
                    Usuario::ROL_RRHH => [
                        'titulo' => 'Proveedor Contactado - China',
                        'mensaje' => "Proveedor {$supplierCode} contactado del cliente {$cotizacion->nombre}",
                        'descripcion' => "Fecha de llegada: {$arriveDate} | Contenedor: #{$carga}"
                    ]
                ])
            ]);

            Log::info('Notificaciones de proveedor contactado en China creadas para Coordinación y Cotizador:', [
                'notificacion_coordinacion_id' => $notificacionCoordinacion->id,
                'notificacion_coordinacion_rol_destinatario' => $notificacionCoordinacion->rol_destinatario,
                'notificacion_coordinacion_rol_destinatario_encoded' => base64_encode($notificacionCoordinacion->rol_destinatario),
                'notificacion_coordinacion_rol_constante' => Usuario::ROL_COORDINACION,
                'notificacion_coordinacion_rol_constante_encoded' => base64_encode(Usuario::ROL_COORDINACION),
                'notificacion_coordinacion_coinciden' => $notificacionCoordinacion->rol_destinatario === Usuario::ROL_COORDINACION,
                'notificacion_coordinacion_usuario_destinatario' => $notificacionCoordinacion->usuario_destinatario,
                'notificacion_coordinacion_activa' => $notificacionCoordinacion->activa,
                'notificacion_cotizador_id' => $notificacionCotizador->id,
                'notificacion_cotizador_rol_destinatario' => $notificacionCotizador->rol_destinatario,
                'notificacion_cotizador_usuario_destinatario' => $notificacionCotizador->usuario_destinatario,
                'notificacion_cotizador_activa' => $notificacionCotizador->activa,
                'cotizacion_id' => $cotizacion->id,
                'proveedor_id' => $proveedor->id,
                'supplier_code' => $supplierCode,
                'usuario_actual' => $usuarioActual->No_Nombres_Apellidos
            ]);

            // Verificar que la notificación de Coordinación se guardó correctamente
            $verificacionCoordinacion = Notificacion::find($notificacionCoordinacion->id);
            Log::info('Verificación de notificación de Coordinación en BD:', [
                'existe' => $verificacionCoordinacion !== null,
                'id' => $verificacionCoordinacion ? $verificacionCoordinacion->id : null,
                'rol_destinatario' => $verificacionCoordinacion ? $verificacionCoordinacion->rol_destinatario : null,
                'activa' => $verificacionCoordinacion ? $verificacionCoordinacion->activa : null
            ]);

            return [$notificacionCoordinacion, $notificacionCotizador, $notificacionRRHH];
        } catch (\Exception $e) {
            Log::error('Error al crear notificaciones de proveedor contactado en China', [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString()
            ]);
            // No lanzar excepción para no afectar el flujo principal
            return null;
        }
    }

    /**
     * Dispara el evento CotizacionChinaReceived y crea notificaciones para Coordinación y Cotizador
     */
    private function dispararEventoYNotificacionProveedorRecibido($cotizacion, $proveedor, $supplierCode, $qtyBox, $cbmTotal, $carga, $usuarioActual)
    {
        try {
            if (!$usuarioActual) {
                Log::warning('Usuario actual no encontrado al recibir proveedor en China');
                return;
            }

            // Disparar evento
            try {
                $message = "El usuario {$usuarioActual->No_Nombres_Apellidos} recibió el proveedor con código {$supplierCode} del cliente {$cotizacion->nombre} en el contenedor {$carga}";
                CotizacionChinaReceived::dispatch($cotizacion, $proveedor, $supplierCode, $qtyBox, $cbmTotal, $message);
            } catch (\Exception $e) {
                Log::error('Error al disparar evento CotizacionChinaReceived: ' . $e->getMessage());
            }

            // Crear notificaciones en la base de datos
            $this->crearNotificacionesProveedorRecibido($cotizacion, $proveedor, $supplierCode, $qtyBox, $cbmTotal, $carga, $usuarioActual);
        } catch (\Exception $e) {
            Log::error('Error al disparar evento y crear notificaciones de proveedor recibido en China: ' . $e->getMessage());
        }
    }

    /**
     * Crea notificaciones para Coordinación y Cotizador cuando se recibe un proveedor en China
     */
    private function crearNotificacionesProveedorRecibido($cotizacion, $proveedor, $supplierCode, $qtyBox, $cbmTotal, $carga, $usuarioActual)
    {
        try {
            if (!$usuarioActual) {
                Log::warning('Usuario actual no encontrado al recibir proveedor en China');
                return;
            }

            // Crear la notificación para Coordinación
            $notificacionCoordinacion = Notificacion::create([
                'titulo' => 'Proveedor Recibido en China',
                'mensaje' => "El usuario {$usuarioActual->No_Nombres_Apellidos} recibió el proveedor con código {$supplierCode} del cliente {$cotizacion->nombre}",
                'descripcion' => "Cliente: {$cotizacion->nombre} | Código Proveedor: {$supplierCode} | Contenedor: #{$carga} | Cajas: {$qtyBox} | Volumen: {$cbmTotal} m³",
                'modulo' => Notificacion::MODULO_CARGA_CONSOLIDADA,
                'rol_destinatario' => Usuario::ROL_COORDINACION,
                'navigate_to' => 'cargaconsolidada/abiertos/cotizaciones',
                'navigate_params' => json_encode([
                    'idContenedor' => $cotizacion->id_contenedor,
                    'tab' => 'prospectos',
                    'idCotizacion' => $cotizacion->id
                ]),
                'tipo' => Notificacion::TIPO_SUCCESS,
                'icono' => 'mdi:package-variant',
                'prioridad' => Notificacion::PRIORIDAD_MEDIA,
                'referencia_tipo' => 'proveedor',
                'referencia_id' => $proveedor->id,
                'activa' => true,
                'creado_por' => $usuarioActual->ID_Usuario,
                'configuracion_roles' => json_encode([
                    Usuario::ROL_COORDINACION => [
                        'titulo' => 'Proveedor Recibido - China',
                        'mensaje' => "Proveedor {$supplierCode} recibido del cliente {$cotizacion->nombre}",
                        'descripcion' => "Cajas: {$qtyBox} | Volumen: {$cbmTotal} m³ | Contenedor: #{$carga}"
                    ]
                ])
            ]);

            // Crear la notificación para Cotizador
            $notificacionCotizador = Notificacion::create([
                'titulo' => 'Proveedor Recibido en China',
                'mensaje' => "El usuario {$usuarioActual->No_Nombres_Apellidos} recibió el proveedor con código {$supplierCode} del cliente {$cotizacion->nombre}",
                'descripcion' => "Cliente: {$cotizacion->nombre} | Código Proveedor: {$supplierCode} | Contenedor: #{$carga} | Cajas: {$qtyBox} | Volumen: {$cbmTotal} m³",
                'modulo' => Notificacion::MODULO_CARGA_CONSOLIDADA,
                'rol_destinatario' => Usuario::ROL_COTIZADOR,
                'navigate_to' => 'cargaconsolidada/abiertos/cotizaciones',
                'navigate_params' => json_encode([
                    'idContenedor' => $cotizacion->id_contenedor,
                    'tab' => 'prospectos',
                    'idCotizacion' => $cotizacion->id
                ]),
                'tipo' => Notificacion::TIPO_SUCCESS,
                'icono' => 'mdi:package-variant',
                'prioridad' => Notificacion::PRIORIDAD_MEDIA,
                'referencia_tipo' => 'proveedor',
                'referencia_id' => $proveedor->id,
                'activa' => true,
                'creado_por' => $usuarioActual->ID_Usuario,
                'configuracion_roles' => json_encode([
                    Usuario::ROL_COTIZADOR => [
                        'titulo' => 'Proveedor Recibido - China',
                        'mensaje' => "Proveedor {$supplierCode} recibido del cliente {$cotizacion->nombre}",
                        'descripcion' => "Cajas: {$qtyBox} | Volumen: {$cbmTotal} m³ | Contenedor: #{$carga}"
                    ]
                ])
            ]);

            Log::info('Notificaciones de proveedor recibido en China creadas para Coordinación y Cotizador:', [
                'notificacion_coordinacion_id' => $notificacionCoordinacion->id,
                'notificacion_cotizador_id' => $notificacionCotizador->id,
                'cotizacion_id' => $cotizacion->id,
                'proveedor_id' => $proveedor->id,
                'supplier_code' => $supplierCode
            ]);

            return [$notificacionCoordinacion, $notificacionCotizador];
        } catch (\Exception $e) {
            Log::error('Error al crear notificaciones de proveedor recibido en China: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Dispara el evento CotizacionChinaInspected y crea notificaciones para Coordinación y Cotizador
     */
    private function dispararEventoYNotificacionProveedorInspeccionado($cotizacion, $proveedor, $supplierCode, $carga, $usuarioActual)
    {
        try {
            if (!$usuarioActual) {
                Log::warning('Usuario actual no encontrado al inspeccionar proveedor en China');
                return;
            }

            // Disparar evento
            try {
                $message = "El usuario {$usuarioActual->No_Nombres_Apellidos} inspeccionó el proveedor con código {$supplierCode} del cliente {$cotizacion->nombre} en el contenedor {$carga}";
                CotizacionChinaInspected::dispatch($cotizacion, $proveedor, $supplierCode, $message);
            } catch (\Exception $e) {
                Log::error('Error al disparar evento CotizacionChinaInspected: ' . $e->getMessage());
            }

            // Crear notificaciones en la base de datos
            $this->crearNotificacionesProveedorInspeccionado($cotizacion, $proveedor, $supplierCode, $carga, $usuarioActual);
        } catch (\Exception $e) {
            Log::error('Error al disparar evento y crear notificaciones de proveedor inspeccionado en China: ' . $e->getMessage());
        }
    }

    /**
     * Crea notificaciones para Coordinación y Cotizador cuando se inspecciona un proveedor en China
     */
    private function crearNotificacionesProveedorInspeccionado($cotizacion, $proveedor, $supplierCode, $carga, $usuarioActual)
    {
        try {
            if (!$usuarioActual) {
                Log::warning('Usuario actual no encontrado al inspeccionar proveedor en China');
                return;
            }

            // Crear la notificación para Coordinación
            $notificacionCoordinacion = Notificacion::create([
                'titulo' => 'Proveedor Inspeccionado en China',
                'mensaje' => "El usuario {$usuarioActual->No_Nombres_Apellidos} inspeccionó el proveedor con código {$supplierCode} del cliente {$cotizacion->nombre}",
                'descripcion' => "Cliente: {$cotizacion->nombre} | Código Proveedor: {$supplierCode} | Contenedor: #{$carga}",
                'modulo' => Notificacion::MODULO_CARGA_CONSOLIDADA,
                'rol_destinatario' => Usuario::ROL_COORDINACION,
                'navigate_to' => 'cargaconsolidada/abiertos/cotizaciones',
                'navigate_params' => json_encode([
                    'idContenedor' => $cotizacion->id_contenedor,
                    'tab' => 'prospectos',
                    'idCotizacion' => $cotizacion->id
                ]),
                'tipo' => Notificacion::TIPO_INFO,
                'icono' => 'mdi:clipboard-check',
                'prioridad' => Notificacion::PRIORIDAD_MEDIA,
                'referencia_tipo' => 'proveedor',
                'referencia_id' => $proveedor->id,
                'activa' => true,
                'creado_por' => $usuarioActual->ID_Usuario,
                'configuracion_roles' => json_encode([
                    Usuario::ROL_COORDINACION => [
                        'titulo' => 'Proveedor Inspeccionado - China',
                        'mensaje' => "Proveedor {$supplierCode} inspeccionado del cliente {$cotizacion->nombre}",
                        'descripcion' => "Contenedor: #{$carga}"
                    ]
                ])
            ]);

            // Crear la notificación para Cotizador
            $notificacionCotizador = Notificacion::create([
                'titulo' => 'Proveedor Inspeccionado en China',
                'mensaje' => "El usuario {$usuarioActual->No_Nombres_Apellidos} inspeccionó el proveedor con código {$supplierCode} del cliente {$cotizacion->nombre}",
                'descripcion' => "Cliente: {$cotizacion->nombre} | Código Proveedor: {$supplierCode} | Contenedor: #{$carga}",
                'modulo' => Notificacion::MODULO_CARGA_CONSOLIDADA,
                'rol_destinatario' => Usuario::ROL_COTIZADOR,
                'navigate_to' => 'cargaconsolidada/abiertos/cotizaciones',
                'navigate_params' => json_encode([
                    'idContenedor' => $cotizacion->id_contenedor,
                    'tab' => 'prospectos',
                    'idCotizacion' => $cotizacion->id
                ]),
                'tipo' => Notificacion::TIPO_INFO,
                'icono' => 'mdi:clipboard-check',
                'prioridad' => Notificacion::PRIORIDAD_MEDIA,
                'referencia_tipo' => 'proveedor',
                'referencia_id' => $proveedor->id,
                'activa' => true,
                'creado_por' => $usuarioActual->ID_Usuario,
                'configuracion_roles' => json_encode([
                    Usuario::ROL_COTIZADOR => [
                        'titulo' => 'Proveedor Inspeccionado - China',
                        'mensaje' => "Proveedor {$supplierCode} inspeccionado del cliente {$cotizacion->nombre}",
                        'descripcion' => "Contenedor: #{$carga}"
                    ]
                ])
            ]);

            Log::info('Notificaciones de proveedor inspeccionado en China creadas para Coordinación y Cotizador:', [
                'notificacion_coordinacion_id' => $notificacionCoordinacion->id,
                'notificacion_cotizador_id' => $notificacionCotizador->id,
                'cotizacion_id' => $cotizacion->id,
                'proveedor_id' => $proveedor->id,
                'supplier_code' => $supplierCode
            ]);

            return [$notificacionCoordinacion, $notificacionCotizador];
        } catch (\Exception $e) {
            Log::error('Error al crear notificaciones de proveedor inspeccionado en China: ' . $e->getMessage());
            return null;
        }
    }
}
