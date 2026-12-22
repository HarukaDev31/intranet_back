<?php

namespace App\Http\Controllers\CargaConsolidada;

use App\Http\Controllers\Controller;
use App\Traits\UserGroupsTrait;
use App\Traits\FileTrait;
use App\Traits\UsesObjectStorage;
use Illuminate\Http\Request;
use App\Models\CargaConsolidada\Cotizacion;
use App\Models\CargaConsolidada\TipoCliente;
use App\Models\CargaConsolidada\CotizacionProveedor;
use App\Models\CargaConsolidada\CotizacionProveedorArchivoIa;
use App\Models\CargaConsolidada\Contenedor;
use App\Models\CargaConsolidada\ConsolidadoCotizacionAduanaTramite;
use App\Services\CalculadoraImportacion\CbmFacturable;
use App\Services\CargaConsolidada\CotizacionService;
use App\Services\CargaConsolidada\CustomersHeadersService;
use App\Services\CargaConsolidada\CotizacionExportService;
use App\Services\CargaConsolidada\ThirdPartyCotizacionExportCacheService;
use App\Services\CargaConsolidada\SeguimientoConsolidadoDriveService;
use App\Models\Usuario;
use App\Models\PaisFlag;
use App\Models\Notificacion;
use App\Traits\WhatsappTrait;
use App\Support\WhatsApp\CoordinacionWhatsappPayload;
use App\Support\CargaConsolidada\ResumenCostoClasificador;
use App\Support\CargaConsolidada\ResumenFormato;
use App\Support\Organizacion\OrganizacionPortalUrls;
use Tymon\JWTAuth\Facades\JWTAuth;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Illuminate\Support\Str;
use Exception;
use Dompdf\Dompdf;
use Dompdf\Options;
use App\Support\BrandLogoPaths;
use App\Support\Organizacion\SocioOplogistics;


class CotizacionController extends Controller
{
    protected $cotizacionService;
    protected $cotizacionExportService;
    protected $thirdPartyCotizacionExportCacheService;

    public function __construct(
        CotizacionService $cotizacionService,
        CotizacionExportService $cotizacionExportService,
        ThirdPartyCotizacionExportCacheService $thirdPartyCotizacionExportCacheService
    ) {
        $this->cotizacionService = $cotizacionService;
        $this->cotizacionExportService = $cotizacionExportService;
        $this->thirdPartyCotizacionExportCacheService = $thirdPartyCotizacionExportCacheService;
    }

    use UserGroupsTrait, WhatsappTrait, FileTrait, UsesObjectStorage;

    /**
     * Format a numeric value as currency string, e.g., $1,234.56
     */
    private function formatCurrency($value, $symbol = '$')
    {
        return $this->formatCurrencyWithSign($value, false, $symbol);
    }

    private function formatCurrencyWithSign($value, $forcePlus = false, $symbol = '$')
    {
        $num = is_numeric($value) ? (float) $value : 0.0;
        $abs = number_format(abs($num), 2, '.', ',');
        if ($num < 0) {
            return '-' . $symbol . $abs;
        }
        if ($forcePlus && $num > 0) {
            return '+' . $symbol . $abs;
        }
        return $symbol . $abs;
    }

    private function esArchivoPdf($path, $nombre = null)
    {
        $haystack = strtolower(trim((string) ($nombre ?: $path)));
        if ($haystack === '') {
            return false;
        }
        return (bool) preg_match('/\.pdf($|\?)/', $haystack);
    }

    /**
     * Apply currency formatting directly to the 'value' of CBM and logística totals.
     */
    private function applyCurrencyToHeaders(array $headers)
    {
        foreach ($headers as $key => $item) {
            if (!is_array($item) || !array_key_exists('value', $item)) {
                continue;
            }
            if (in_array($key, [
                'total_logistica',
                'total_logistica_pagado',
                'total_diferencia_logistica',
                'total_fob',
                'total_isd',
                'total_impuestos',
            ], true)) {
                $headers[$key]['value'] = $this->formatCurrency($item['value']);
            }
        }
        return $headers;
    }

    /**
     * Saldos de logística sin netear: pendiente vs a favor por cotización.
     *
     * @return array{pendiente: float, favor: float}
     */
    private function computeSaldosLogisticaCotizaciones($idContenedor)
    {
        $idContenedor = (int) $idContenedor;
        $rows = DB::select(
            'SELECT
                COALESCE(cc.monto, 0) AS monto,
                COALESCE((
                    SELECT SUM(p.monto)
                    FROM contenedor_consolidado_cotizacion_coordinacion_pagos p
                    INNER JOIN cotizacion_coordinacion_pagos_concept pc
                        ON p.id_concept = pc.id AND pc.name = \'LOGISTICA\'
                    WHERE p.id_cotizacion = cc.id
                ), 0) AS total_pagado
            FROM contenedor_consolidado_cotizacion cc
            WHERE cc.id_contenedor = ?
              AND cc.deleted_at IS NULL
              AND cc.estado_cotizador = \'CONFIRMADO\'
              AND cc.id_cliente_importacion IS NULL
              AND (cc.id_contenedor_pago = ? OR cc.id_contenedor_pago IS NULL)',
            [$idContenedor, $idContenedor]
        );

        $pendiente = 0.0;
        $favor = 0.0;
        foreach ($rows as $row) {
            $diff = round((float) $row->total_pagado - (float) $row->monto, 2);
            if ($diff > 0) {
                $favor += $diff;
            } elseif ($diff < 0) {
                $pendiente += abs($diff);
            }
        }

        return [
            'pendiente' => round($pendiente, 2),
            'favor' => round($favor, 2),
        ];
    }

    /**
     * Un solo KPI con pendiente (−) y a favor (+) juntos.
     *
     * @param array{pendiente: float, favor: float} $saldos
     * @return array
     */
    private function buildSaldoLogisticaHeader(array $saldos)
    {
        $pendienteTxt = $this->formatCurrencyWithSign(
            $saldos['pendiente'] > 0 ? -1 * $saldos['pendiente'] : 0,
            false
        );
        $favorTxt = $this->formatCurrencyWithSign($saldos['favor'], true);

        return [
            'saldos' => [
                'value' => $pendienteTxt . ' · ' . $favorTxt,
                'label' => 'Saldos',
                'hint' => 'Pendiente · A favor',
                'icon' => 'cryptocurrency-color:soc',
                'sublines' => [
                    ['label' => 'Saldo pendiente', 'value' => $pendienteTxt],
                    ['label' => 'Saldo a favor', 'value' => $favorTxt],
                ],
            ],
        ];
    }

    /**
     * Métricas de headers en 4 consultas indexables (evita JOIN masivo + docenas de subselects).
     *
     * @param  int  $idContenedor
     * @param  int  $userId
     * @return object|null
     */
    private function fetchContenedorHeadersMetrics($idContenedor, $userId)
    {
        $idContenedor = (int) $idContenedor;
        $userId = (int) $userId;

        $cotizacionEnContenedor = DB::selectOne(
            'SELECT
                COALESCE(SUM(CASE WHEN cc.estado_cotizador = ? THEN cc.volumen ELSE 0 END), 0) AS cbm_total_peru,
                COALESCE(SUM(CASE WHEN cc.estado_cotizador = ? AND cc.id_usuario = ? THEN cc.volumen ELSE 0 END), 0) AS cbm_vendido,
                COALESCE(SUM(CASE WHEN cc.estado_cotizador != ? AND cc.id_usuario = ? THEN cc.volumen ELSE 0 END), 0) AS cbm_pendiente,
                COALESCE(SUM(CASE
                    WHEN cc.estado_resumen = ? OR cc.estado_cotizador = ?
                    THEN cc.volumen ELSE 0
                END), 0) AS cbm_destino_confirmado,
                COALESCE(SUM(CASE
                    WHEN COALESCE(cc.estado_resumen, \'\') != ? AND cc.estado_cotizador != ?
                    THEN cc.volumen ELSE 0
                END), 0) AS cbm_pendiente_total,
                COALESCE(SUM(cc.fob), 0) AS total_fob,
                COALESCE(SUM(cc.isd), 0) AS total_isd,
                COALESCE(SUM(cc.impuestos), 0) AS total_impuestos,
                COALESCE(SUM(cc.monto), 0) AS total_logistica_todas,
                COALESCE(SUM(CASE
                    WHEN cc.estado_cotizador = ? AND cc.id_cliente_importacion IS NULL
                    THEN cc.monto ELSE 0
                END), 0) AS total_logistica,
                COALESCE(SUM(CASE
                    WHEN cc.estado_cotizador = ? AND cc.es_imo = 1
                    THEN cc.volumen ELSE 0
                END), 0) AS cbm_imo_cotizacion
            FROM contenedor_consolidado_cotizacion AS cc
            WHERE cc.id_contenedor = ?
              AND cc.deleted_at IS NULL',
            [
                'CONFIRMADO',
                'CONFIRMADO',
                $userId,
                'CONFIRMADO',
                $userId,
                'CONFIRMADO',
                'CONFIRMADO',
                'CONFIRMADO',
                'CONFIRMADO',
                'CONFIRMADO',
                'CONFIRMADO',
                $idContenedor,
            ]
        );

        $imo = DB::selectOne(
            'SELECT ROUND(COALESCE(SUM(cip.cbm), 0), 2) AS cbm_total_imo
            FROM contenedor_consolidado_cotizacion AS cci
            INNER JOIN calculadora_importacion AS ci
                ON ci.id_cotizacion = cci.id
                AND ci.es_imo = 1
            INNER JOIN calculadora_importacion_proveedores AS cip
                ON ci.id = cip.id_calculadora_importacion
            WHERE cci.id_contenedor = ?
              AND cci.deleted_at IS NULL
              AND cci.estado_cotizador = ?',
            [$idContenedor, 'CONFIRMADO']
            );

        // Logística: mismas filas que la tabla del tab Pagos (confirmadas del contenedor), ver total_logistica arriba
        $cotizacionConProveedor = DB::selectOne(
            'SELECT
                COALESCE(SUM(CASE WHEN cc.estado_cotizador = ? THEN cc.qty_item ELSE 0 END), 0) AS total_qty_items
            FROM contenedor_consolidado_cotizacion AS cc
            INNER JOIN (
                SELECT DISTINCT id_cotizacion
                FROM contenedor_consolidado_cotizacion_proveedores
                WHERE id_contenedor = ?
            ) AS p ON p.id_cotizacion = cc.id
            WHERE cc.deleted_at IS NULL',
            ['CONFIRMADO', $idContenedor]
        );

        $proveedores = DB::selectOne(
            'SELECT
                COALESCE(SUM(CASE WHEN cc.estado_cotizador = ? THEN cccp.cbm_total_china ELSE 0 END), 0) AS cbm_total_china,
                COALESCE(SUM(cccp.cbm_total_china), 0) AS cbm_total_china_all,
                COALESCE(SUM(CASE WHEN cc.estado_cotizador = ? THEN cccp.cbm_imo ELSE 0 END), 0) AS cbm_imo_proveedores,
                COALESCE(SUM(
                    CASE
                        WHEN cccp.estados_proveedor = ? AND cc.id_usuario = ?
                        THEN cccp.cbm_total_china
                        ELSE 0
                    END
                ), 0) AS cbm_embarcado
            FROM contenedor_consolidado_cotizacion_proveedores AS cccp
            INNER JOIN contenedor_consolidado_cotizacion AS cc
                ON cc.id = cccp.id_cotizacion
                AND cc.deleted_at IS NULL
            WHERE cccp.id_contenedor = ?',
            ['CONFIRMADO', 'CONFIRMADO', 'LOADED', $userId, $idContenedor]
        );

        $pagos = DB::selectOne(
            'SELECT COALESCE(SUM(cccp.monto), 0) AS total_logistica_pagado
            FROM contenedor_consolidado_cotizacion_coordinacion_pagos AS cccp
            INNER JOIN cotizacion_coordinacion_pagos_concept AS pc
                ON cccp.id_concept = pc.id
                AND pc.name = ?
            INNER JOIN contenedor_consolidado_cotizacion AS cc
                ON cc.id = cccp.id_cotizacion
                AND cc.id_contenedor = ?
                AND cc.estado_cotizador = ?
                AND cc.id_cliente_importacion IS NULL
                AND cc.deleted_at IS NULL',
            ['LOGISTICA', $idContenedor, 'CONFIRMADO']
        );

        if (!$cotizacionEnContenedor && !$cotizacionConProveedor && !$proveedores && !$pagos && !$imo) {
            return null;
        }

        return (object) array_merge(
            (array) ($cotizacionEnContenedor ?? []),
            (array) ($imo ?? []),
            (array) ($cotizacionConProveedor ?? []),
            (array) ($proveedores ?? []),
            (array) ($pagos ?? [])
        );
    }

    /**
     * @OA\Get(
     *     path="/carga-consolidada/contenedores/{idContenedor}/cotizaciones",
     *     tags={"Carga Consolidada"},
     *     summary="Listar cotizaciones de un contenedor",
     *     description="Obtiene las cotizaciones asociadas a un contenedor específico",
     *     operationId="getCotizacionesByContenedor",
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(
     *         name="idContenedor",
     *         in="path",
     *         description="ID del contenedor",
     *         required=true,
     *         @OA\Schema(type="integer")
     *     ),
     *     @OA\Parameter(
     *         name="search",
     *         in="query",
     *         description="Buscar por nombre, documento o teléfono",
     *         required=false,
     *         @OA\Schema(type="string")
     *     ),
     *     @OA\Parameter(
     *         name="idCotizacion",
     *         in="query",
     *         description="Filtrar por ID de cotización específica",
     *         required=false,
     *         @OA\Schema(type="integer")
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Cotizaciones obtenidas exitosamente",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=true),
     *             @OA\Property(property="data", type="array", @OA\Items(type="object")),
     *             @OA\Property(property="pagination", type="object"),
     *             @OA\Property(property="headers", type="object")
     *         )
     *     ),
     *     @OA\Response(response=401, description="No autenticado"),
     *     @OA\Response(response=404, description="Contenedor no encontrado")
     * )
     */
    /**
     * Cotizaciones de todos los contenedores abiertos (por defecto) o completados.
     * Endpoint aparte porque las rutas con {idContenedor} exigen un contenedor existente.
     */
    public function indexTodos(Request $request)
    {
        $alcance = strtolower((string) $request->input('alcance', 'abiertos'));
        $request->merge([
            'alcance' => in_array($alcance, ['abiertos', 'completados'], true) ? $alcance : 'abiertos',
        ]);

        return $this->index($request, 0);
    }

    public function index(Request $request, $idContenedor)
    {
        try {
            $user = JWTAuth::parseToken()->authenticate();

            // Vista Jefe de Ventas: cotizaciones de todos los contenedores abiertos o completados juntos.
            $alcance = strtolower((string) $request->input('alcance', ''));
            $esAgregado = in_array($alcance, ['abiertos', 'completados'], true);
            if ($esAgregado && !$user->esJefeVentasOEquivalente()) {
                return response()->json([
                    'success' => false,
                    'message' => 'No tienes permisos para ver las cotizaciones de todos los contenedores'
                ], 403);
            }

            $query = Cotizacion::with(['calculadoraImportacion', 'tipoCliente'])
                ->whereNull('id_cliente_importacion')
                ->where(function ($q) {
                    $q->whereDoesntHave('calculadoraImportacion')
                        ->orWhereHas('calculadoraImportacion', function ($q) {
                            $q->where('estado', '!=', 'PENDIENTE');
                        });
                });
            if ($esAgregado) {
                $contenedoresAlcance = Contenedor::query()
                    ->select('id')
                    ->where('empresa', '!=', 1)
                    ->where('organizacion_id', (int) $user->getAttribute('ID_Organizacion'))
                    ->where('estado_china', $alcance === 'completados' ? '=' : '!=', Contenedor::CONTEDOR_CERRADO);
                $query->whereIn('id_contenedor', $contenedoresAlcance);
            } else {
                $query->where('id_contenedor', $idContenedor);
            }
            $rol = $user->getNombreGrupo();
            
            // Filtrar por ID de cotización si se proporciona
            if ($request->has('idCotizacion') && !empty($request->idCotizacion)) {
                $query->where('id', $request->idCotizacion);
            }
            
            // Aplicar filtros básicos
            if ($request->has('search')) {
                $search = $request->search;
                $query->where(function ($q) use ($search) {
                    $like = "%{$search}%";
                    $q->where('nombre', 'LIKE', $like)
                        ->orWhere('documento', 'LIKE', $like)
                        ->orWhereHas('proveedores', function ($sub) use ($like) {
                            $sub->where('code_supplier', 'LIKE', $like)
                                ->orWhere('supplier', 'LIKE', $like);
                        })
                        ->orWhereExists(function ($sub) use ($like) {
                            $sub->select(DB::raw(1))
                                ->from('organizacion as org')
                                ->whereColumn('org.ID_Organizacion', 'contenedor_consolidado_cotizacion.organizacion_id')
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
                                ->whereColumn('cli.id', 'contenedor_consolidado_cotizacion.id_cliente')
                                ->where(function ($inner) use ($like) {
                                    $inner->where('cli.nombre', 'LIKE', $like)
                                        ->orWhere('cli.documento', 'LIKE', $like)
                                        ->orWhere('cli.ruc', 'LIKE', $like)
                                        ->orWhere('cli.empresa', 'LIKE', $like)
                                        ->orWhere('cli.correo', 'LIKE', $like);
                                });
                        });

                    // Mejorar búsqueda de teléfono
                    if (preg_match('/^[\d\s\-\(\)\.\+]+$/', $search)) {
                        $telefonoNormalizado = preg_replace('/[\s\-\(\)\.\+]/', '', $search);

                        // Si empieza con 51 y tiene más de 9 dígitos, remover prefijo
                        if (preg_match('/^51(\d{9})$/', $telefonoNormalizado, $matches)) {
                            $telefonoNormalizado = $matches[1];
                        }

                        if (!empty($telefonoNormalizado)) {
                            $q->orWhere(function ($subQuery) use ($telefonoNormalizado, $search) {
                                $subQuery->whereRaw('REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(telefono, " ", ""), "-", ""), "(", ""), ")", ""), "+", "") LIKE ?', ["%{$telefonoNormalizado}%"])
                                    ->orWhereRaw('REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(telefono, " ", ""), "-", ""), "(", ""), ")", ""), "+", "") LIKE ?', ["%51{$telefonoNormalizado}%"])
                                    ->orWhere('telefono', 'LIKE', "%{$search}%");
                            });
                        }
                    } else {
                        $q->orWhere('telefono', 'LIKE', "%{$search}%");
                    }
                });
            }

            // Filtrar por estado si se proporciona
            if ($request->has('estado') && !empty($request->estado)) {
                $query->where('estado', $request->estado);
            }

            if ($request->has('fecha_inicio')) {
                $query->whereDate('fecha', '>=', $request->fecha_inicio);
            }
            if ($request->has('fecha_fin')) {
                $query->whereDate('fecha', '<=', $request->fecha_fin);
            }
            // Siempre filtrar cotizaciones que tengan al menos un proveedor
            $query->whereHas('proveedores');

            //if request has estado_coordinacion or estado_china or estado_cotizador  then query with  proveedores  and just get cotizaciones with at least one proveedor with the state
            if ($request->has('estado_coordinacion') || $request->has('estado_china')) {
                $query->whereHas('proveedores', function ($query) use ($request) {
                    $query->where('estados', $request->estado_coordinacion)
                        ->when(\App\Support\CargaConsolidada\FiltroEstadoProveedor::valores($request->estado_china), fn ($q, $estados) => $q->orWhereIn('estados_proveedor', $estados), fn ($q) => $q->orWhere('estados_proveedor', $request->estado_china));
                });
            }
            // filtrar por estado_cotizador (socio: COTIZADO/CONFIRMADO = estado_resumen)
            if ($request->has('estado_cotizador') && !empty($request->estado_cotizador) && $request->estado_cotizador !== 'todos') {
                if ($request->estado_cotizador === 'COTIZADO') {
                    $query->where(function ($q) {
                        $q->where('estado_resumen', 'COTIZADO')
                            ->orWhere(function ($q2) {
                                $q2->where(function ($q3) {
                                    $q3->whereNull('estado_resumen')
                                        ->orWhere('estado_resumen', '');
                                })->where(function ($q4) {
                                    $q4->whereNull('estado_cotizador')
                                        ->orWhere('estado_cotizador', '!=', 'CONFIRMADO');
                                });
                            });
                    });
                } elseif ($request->estado_cotizador === 'CONFIRMADO') {
                    $query->where(function ($q) {
                        $q->where('estado_resumen', 'CONFIRMADO')
                            ->orWhere('estado_cotizador', 'CONFIRMADO');
                    });
                } else {
                    $query->where('estado_cotizador', $request->estado_cotizador);
                }
            }
            // Aplicar filtros según el rol del usuario
            switch ($rol) {
                case Usuario::ROL_SOCIO:
                    break;

                case Usuario::ROL_COTIZADOR:
                    if (!Usuario::cotizadorVeProspectosDeTodos($user->getIdUsuario())) {
                        $query->where('id_usuario', $user->getIdUsuario());
                    }
                    break;

                case Usuario::ROL_RRHH:
                    // RRHH ve las mismas cotizaciones (incluidas Pendiente) que el Jefe de Ventas.
                    break;

                case Usuario::ROL_DOCUMENTACION:
                case Usuario::ROL_JEFE_IMPORTACION:
                case Usuario::ROL_COORDINACION:
                case Usuario::ROL_CONTABILIDAD:
                case Usuario::ROL_ALMACEN_CHINA:
                case Usuario::ROL_ENCARGADO_CHINA:
                case Usuario::JEFE_MARKETING:
                    $query->where('estado_cotizador', 'CONFIRMADO');
                    break;
            }
            $query->whereNull('id_cliente_importacion');
            if ($esAgregado && !$request->filled('sort_by')) {
                $query->orderBy('id_contenedor', 'desc');
            }
            $sortField = $request->input('sort_by', 'id');
            $sortOrder = $request->input('sort_order', 'asc');
            $query->orderBy($sortField, $sortOrder);

            // Paginación
            $perPage = $request->input('limit', 100);
            $page = $request->input('page', 1);
            $results = $query->paginate($perPage, ['*'], 'page', $page);

            // Estado permiso por tipo, por cotización (para roles Coordinación, Documentación, Jefe Importación, Cotizador)
            $estadoPermisoPorCotizacion = [];
            $effectiveRole = $rol;
            if ($user->usuarioEquivaleJefeImportacion() && $request->filled('role')) {
                $requestedRole = trim((string) $request->role);
                if (in_array($requestedRole, [Usuario::ROL_COORDINACION, Usuario::ROL_DOCUMENTACION], true)) {
                    $effectiveRole = $requestedRole;
                }
            }
            $idTramitePorCotizacion = [];
            if (in_array($effectiveRole, array_merge([Usuario::ROL_COORDINACION, Usuario::ROL_DOCUMENTACION, Usuario::ROL_COTIZADOR], Usuario::rolesEquivalentesJefeImportacion()), true)) {
                $cotizacionIds = $results->pluck('id')->filter()->values()->all();
                if (!empty($cotizacionIds)) {
                    $tramites = ConsolidadoCotizacionAduanaTramite::query()
                        ->when(
                            $esAgregado,
                            function ($q) use ($results) {
                                $q->whereIn('id_consolidado', $results->pluck('id_contenedor')->unique()->filter()->values()->all());
                            },
                            function ($q) use ($idContenedor) {
                                $q->where('id_consolidado', (int) $idContenedor);
                            }
                        )
                        ->whereIn('id_cotizacion', $cotizacionIds)
                        ->with(['tiposPermiso' => function ($q) { $q->withTrashed(); }])
                        ->get();
                    foreach ($tramites as $tramite) {
                        $idCot = $tramite->id_cotizacion;
                        if ($idCot === null) {
                            continue;
                        }
                        $idTramitePorCotizacion[$idCot] = $tramite->id;
                        foreach ($tramite->tiposPermiso as $tipo) {
                            $pivot = $tipo->pivot;
                            $estado = $pivot->estado ?? 'PENDIENTE';
                            if (!isset($estadoPermisoPorCotizacion[$idCot][$tipo->id])) {
                                $estadoPermisoPorCotizacion[$idCot][$tipo->id] = [
                                    'id_tipo_permiso' => $tipo->id,
                                    'nombre_permiso' => $tipo->nombre ?? 'Permiso',
                                    'estado' => $estado,
                                ];
                            } else {
                                $orden = ['PENDIENTE' => 0, 'SD' => 1, 'EN_TRAMITE' => 2, 'PAGADO' => 3, 'RECHAZADO' => 4, 'COMPLETADO' => 5];
                                $actual = $estadoPermisoPorCotizacion[$idCot][$tipo->id]['estado'];
                                if (($orden[$estado] ?? 99) < ($orden[$actual] ?? 99)) {
                                    $estadoPermisoPorCotizacion[$idCot][$tipo->id]['estado'] = $estado;
                                }
                            }
                        }
                    }
                    foreach ($estadoPermisoPorCotizacion as $idC => $porTipo) {
                        $estadoPermisoPorCotizacion[$idC] = array_values($porTipo);
                    }
                }
            }

            $userId = auth()->id();

            $files = $esAgregado
                ? null
                : Contenedor::where('id', $idContenedor)
                    ->select('bl_file_url', 'lista_embarque_url', 'lista_embarque_real_url')
                    ->first();

            $contenedoresPorId = Contenedor::query()
                ->whereIn('id', $results->pluck('id_contenedor')->unique()->filter()->values()->all())
                ->get()
                ->keyBy('id');

            if (!$files) {
                $files = (object) [
                    'bl_file_url' => null,
                    'lista_embarque_url' => null,
                    'lista_embarque_real_url' => null,
                ];
            }

            $listaEmbarqueUrl = $this->cdnStorageUrl($files->lista_embarque_url);
            $listaEmbarqueRealUrl = $this->cdnStorageUrl($files->lista_embarque_real_url ?? null);

            $archivosIaPorCotizacion = collect();
            $idsPagina = $results->pluck('id')->filter()->values()->all();
            if (!empty($idsPagina)) {
                $archivosIaPorCotizacion = CotizacionProveedorArchivoIa::query()
                    ->whereIn('id_cotizacion', $idsPagina)
                    ->orderBy('id')
                    ->get()
                    ->groupBy(function ($a) {
                        return $a->getAttribute('id_cotizacion');
                    });
            }

            // Bolivia: montos de la proforma por cotización (Fob, Comisión, Logística en USD; Impuestos, Despacho, Genuino en Bs)
            $boliviaPorCotizacion = $this->columnasBoliviaPorCotizacion($results, $contenedoresPorId);

            // Transformar los datos para la respuesta
            $data = $results->map(function ($cotizacion) use ($files, $listaEmbarqueUrl, $listaEmbarqueRealUrl, $estadoPermisoPorCotizacion, $idTramitePorCotizacion, $archivosIaPorCotizacion, $contenedoresPorId, $boliviaPorCotizacion) {
                $contenedorFila = $contenedoresPorId->get($cotizacion->id_contenedor);
                $archivoIa = optional($archivosIaPorCotizacion->get($cotizacion->id, collect())->first());
                $archivoPath = $archivoIa ? $archivoIa->getAttribute('archivo_path') : null;
                $archivoNombre = $archivoIa ? $archivoIa->getAttribute('archivo_nombre_original') : null;
                $excelPath = $cotizacion->cotizacion_file_url;
                $pdfPath = optional($cotizacion->calculadoraImportacion)->url_cotizacion_pdf;
                if ($archivoPath) {
                    if ($this->esArchivoPdf($archivoPath, $archivoNombre)) {
                        if (!$pdfPath) {
                            $pdfPath = $archivoPath;
                        }
                        if ($excelPath && $this->esArchivoPdf($excelPath, null)) {
                            $excelPath = null;
                        }
                    } elseif (!$excelPath) {
                        $excelPath = $archivoPath;
                    }
                }
                $urlCotizacionPdf = $this->cdnStorageUrl($pdfPath);

                return [
                    'id' => $cotizacion->id,
                    'id_contenedor' => $cotizacion->id_contenedor,
                    'carga' => $contenedorFila ? $contenedorFila->formatCargaLabel() : null,
                    'uuid' => $cotizacion->uuid,
                    'nombre' => $cotizacion->nombre,
                    'documento' => $cotizacion->documento,
                    'telefono' => $cotizacion->telefono,
                    'correo' => $cotizacion->correo,
                    'fecha' => $cotizacion->fecha,
                    'estado' => $cotizacion->estado,
                    'estado_cliente' => $cotizacion->name,
                    'estado_cotizador' => $cotizacion->estado_cotizador,
                    'estado_resumen' => $cotizacion->estado_resumen,
                    'cotizacion_contrato_autosigned_url' => $this->cdnStorageUrl($cotizacion->cotizacion_contrato_autosigned_url),
                    'cotizacion_contrato_firmado_url' => $this->cdnStorageUrl($cotizacion->cotizacion_contrato_firmado_url),
                    'cotizacion_contrato_url' => $this->cdnStorageUrl($cotizacion->cotizacion_contrato_url),
                    'cod_contract' => $cotizacion->cod_contract,
                    'monto' => $cotizacion->monto,
                    'monto_final' => $cotizacion->monto_final,
                    'volumen' => $cotizacion->volumen_neto ?? $cotizacion->volumen,
                    'volumen_neto' => $cotizacion->volumen_neto,
                    'volumen_final' => $cotizacion->volumen_final,
                    'tarifa' => $cotizacion->tarifa,
                    'qty_item' => $cotizacion->qty_item,
                    'fob' => $cotizacion->fob,
                    'isd' => $cotizacion->isd,
                    'bolivia' => $boliviaPorCotizacion[$cotizacion->id] ?? null,
                    'cotizacion_file_url' => $this->cdnStorageUrl($excelPath),
                    'impuestos' => $cotizacion->impuestos,
                    'tipo_cliente' => optional($cotizacion->tipoCliente)->name,
                    'origen_marketing' => $cotizacion->origen_marketing,
                    'bl_file_url' => $files->bl_file_url ? $files->bl_file_url : null,
                    'lista_embarque_url' => $listaEmbarqueUrl,
                    'lista_embarque_label' => 'Packing China',
                    'lista_embarque_real_url' => $listaEmbarqueRealUrl,
                    'lista_embarque_real_label' => 'Packing Real',
                    'lista_embarque_real_required' => false,
                    'url_cotizacion_pdf' => $urlCotizacionPdf,
                    'from_calculator' => $cotizacion->from_calculator,
                    'cod_contract_calculator' => optional($cotizacion->calculadoraImportacion)->cod_cotizacion,
                    'tarifa_descuento' => optional($cotizacion->calculadoraImportacion)->tarifa_descuento,
                    'cargos_extra' => optional($cotizacion->calculadoraImportacion)->cargos_extra,
                    'estado_permiso_por_tipo' => $estadoPermisoPorCotizacion[$cotizacion->id] ?? [],
                    'id_tramite' => $idTramitePorCotizacion[$cotizacion->id] ?? null,
                ];
            });


            $contenedorPacking = !$esAgregado
                ? Contenedor::find($idContenedor)
                : null;

            return response()->json(array_merge([
                'success' => true,
                'data' => $data,
                'pagination' => [
                    'current_page' => $results->currentPage(),
                    'per_page' => $results->perPage(),
                    'total' => $results->total(),
                    'last_page' => $results->lastPage()
                ],
                'bl_file_url' => $files->bl_file_url,
            ], $contenedorPacking
                ? $contenedorPacking->packingEmbarquePayload(fn ($u) => $this->cdnStorageUrl($u))
                : [
                    'lista_embarque_url' => $listaEmbarqueUrl,
                    'lista_embarque_label' => 'Packing China',
                    'lista_embarque_required' => true,
                    'lista_embarque_real_url' => $listaEmbarqueRealUrl,
                    'lista_embarque_real_label' => 'Packing Real',
                    'lista_embarque_real_required' => false,
                    'packing_files' => [],
                ]));
        } catch (\Exception $e) {
            Log::error('Error en index de cotizaciones: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al obtener cotizaciones: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Banderas reales (tabla pais_flags / flagcdn) para China y el país del contenedor.
     */
    private function resolveContenedorHeaderFlags($contenedor)
    {
        $flagChina = PaisFlag::urlForIso('cn');
        if (!$flagChina) {
            $flagChina = PaisFlag::flagCdnUrl('cn');
        }

        $flagDestino = null;
        $nombreDestino = 'Destino';
        if ($contenedor && $contenedor->id_pais) {
            $flagDestino = PaisFlag::urlForPaisId($contenedor->id_pais);
        }
        if ($contenedor && $contenedor->pais && $contenedor->pais->No_Pais) {
            $nombreDestino = function_exists('mb_convert_case')
                ? mb_convert_case(mb_strtolower($contenedor->pais->No_Pais, 'UTF-8'), MB_CASE_TITLE, 'UTF-8')
                : ucwords(strtolower($contenedor->pais->No_Pais));
            if (!$flagDestino) {
                $iso = PaisFlag::isoDesdeNombre($nombreDestino);
                $flagDestino = $iso ? PaisFlag::urlForIso($iso) : null;
            }
        }
        if (!$flagDestino) {
            $flagDestino = 'mage:box-3d';
        }

        return [
            'china' => $flagChina,
            'destino' => $flagDestino,
            'nombre_destino' => $nombreDestino,
        ];
    }

    /**
     * CBM IMO del header. Org 1 (misma regla que el listado de contenedores):
     * volumen completo de las cotizaciones es_imo (sin desglose por proveedor/item).
     * Resto de orgs: sin cambios (calculadora es_imo).
     *
     * @param  object|null  $headers
     * @param  Contenedor  $contenedor
     * @return mixed
     */
    private function cbmImoHeaderValue($headers, $contenedor)
    {
        if (!$headers) {
            return 0;
        }
        if ((int) $contenedor->getAttribute('organizacion_id') === 1) {
            return number_format((float) ($headers->cbm_imo_cotizacion ?? 0), 2, '.', '');
        }

        return $headers->cbm_total_imo;
    }

    /**
     * Headers de Prospectos y Embarcados para socios: bandera + "CBM",
     * Pendiente, IMO, Fob, Total ISD, Logística e Impuestos. Sin nombre de país.
     */
    private function buildSocioHeadersData($headers, array $paisFlags, $contenedor = null)
    {
        $china = 0;
        $destino = 0;
        $pendiente = 0;
        $imoCalc = 0;
        $imoProv = 0;
        $fob = 0;
        $isd = 0;
        $logistica = 0;
        $impuestos = 0;
        if ($headers) {
            $china = isset($headers->cbm_total_china_all) ? $headers->cbm_total_china_all : $headers->cbm_total_china;
            $destino = isset($headers->cbm_destino_confirmado) ? $headers->cbm_destino_confirmado : $headers->cbm_total_peru;
            $pendiente = isset($headers->cbm_pendiente_total) ? $headers->cbm_pendiente_total : $headers->cbm_pendiente;
            $imoCalc = isset($headers->cbm_total_imo) ? $headers->cbm_total_imo : 0;
            $imoProv = isset($headers->cbm_imo_proveedores) ? $headers->cbm_imo_proveedores : 0;
            $fob = isset($headers->total_fob) ? $headers->total_fob : 0;
            $isd = isset($headers->total_isd) ? $headers->total_isd : 0;
            $logistica = isset($headers->total_logistica_todas) ? $headers->total_logistica_todas : $headers->total_logistica;
            $impuestos = isset($headers->total_impuestos) ? $headers->total_impuestos : 0;
        }

        $data = [
            'cbm_total_china' => [
                'value' => number_format((float) $china, 2, '.', ''),
                'label' => 'CBM',
                'icon' => $paisFlags['china'],
            ],
            'cbm_total_peru' => [
                'value' => number_format((float) $destino, 2, '.', ''),
                'label' => 'CBM',
                'icon' => $paisFlags['destino'],
            ],
            'cbm_pendiente' => [
                'value' => number_format((float) $pendiente, 2, '.', ''),
                'label' => 'CBM Pendiente',
                'icon' => 'mage:box-3d',
            ],
            'cbm_total_imo' => [
                'value' => number_format((float) $imoCalc + (float) $imoProv, 2, '.', ''),
                'label' => 'CBM IMO',
                'icon' => 'mdi:biohazard',
            ],
            'total_fob' => [
                'value' => $fob,
                'label' => 'Fob',
                'icon' => 'cryptocurrency-color:soc',
            ],
            'total_isd' => [
                'value' => $isd,
                'label' => 'Total ISD',
                'icon' => 'cryptocurrency-color:soc',
            ],
            'total_logistica' => [
                'value' => $logistica,
                'label' => 'Logística',
                'icon' => 'cryptocurrency-color:soc',
            ],
            'total_impuestos' => [
                'value' => $impuestos,
                'label' => 'Impuestos',
                'icon' => 'cryptocurrency-color:soc',
            ],
        ];

        // Proyección 60/65/67 CBM y Total CBM con fechas por Arrive Date China (todas las orgs).
        if ($contenedor) {
            $data['cbm_total_china']['sublines'] = app(CustomersHeadersService::class)
                ->sublineasProyeccionCbm((int) $contenedor->getAttribute('id'));
        }

        if ($contenedor && SocioOplogistics::es($contenedor->getAttribute('organizacion_id'))) {
            unset($data['total_isd']);
        }

        // Bolivia: sin ISD; Fob, Comisión, Logística (USD) e Impuestos, Despacho, Genuino (Bs).
        if ($contenedor && ResumenFormato::esBolivia(ResumenFormato::deOrganizacion($contenedor->getAttribute('organizacion_id')))) {
            $cols = $this->columnasBoliviaContenedor((int) $contenedor->getAttribute('id'));
            unset($data['total_isd'], $data['total_fob'], $data['total_logistica'], $data['total_impuestos']);
            $icono = 'cryptocurrency-color:soc';
            $data['total_fob'] = ['value' => $cols['fob_usd'], 'label' => 'Fob', 'icon' => $icono];
            $data['total_comision'] = ['value' => $this->formatCurrency($cols['comision_giro_usd']), 'label' => 'Comision', 'icon' => $icono];
            $data['total_logistica'] = ['value' => $cols['logistica_usd'], 'label' => 'Logistica', 'icon' => $icono];
            $data['total_impuestos_bs'] = ['value' => $this->formatBs($cols['impuesto_bs']), 'label' => 'Impuestos', 'icon' => $icono];
            $data['total_despacho_bs'] = ['value' => $this->formatBs($cols['despacho_bs']), 'label' => 'Despacho', 'icon' => $icono];
            $data['total_genuino_bs'] = ['value' => $this->formatBs($cols['comision_genuino_bs']), 'label' => 'Genuino', 'icon' => $icono];
        }

        return $data;
    }

    /**
     * Montos de la proforma de Bolivia del contenedor (todas las cotizaciones resumen no eliminadas).
     *
     * @return array<string, float>
     */
    private function columnasBoliviaContenedor($idContenedor)
    {
        $columnas = ['k.concepto', 'k.valor'];
        if (Schema::hasColumn('cotizacion_proveedor_resumen_costo', 'valor_bs')) {
            $columnas[] = 'k.valor_bs';
            $columnas[] = 'k.tasa_cambio';
        }
        $filas = DB::table('cotizacion_proveedor_resumen_costo as k')
            ->join('cotizacion_proveedor_resumen as r', 'r.id', '=', 'k.id_cotizacion_proveedor_resumen')
            ->join('contenedor_consolidado_cotizacion as cc', 'cc.id', '=', 'r.id_cotizacion')
            ->where('cc.id_contenedor', (int) $idContenedor)
            ->whereNull('cc.deleted_at')
            ->get($columnas);

        return ResumenCostoClasificador::sumarColumnasBolivia($filas);
    }

    /**
     * Montos Bolivia por cotización de la página (solo cotizaciones de contenedores de orgs Bolivia).
     *
     * @param  iterable  $cotizaciones
     * @param  \Illuminate\Support\Collection  $contenedoresPorId
     * @return array<int, array<string, float>>
     */
    private function columnasBoliviaPorCotizacion($cotizaciones, $contenedoresPorId)
    {
        $ids = [];
        foreach ($cotizaciones as $c) {
            $contenedor = $contenedoresPorId->get($c->id_contenedor);
            if ($contenedor && ResumenFormato::esBolivia(ResumenFormato::deOrganizacion($contenedor->getAttribute('organizacion_id')))) {
                $ids[] = (int) $c->id;
            }
        }
        if (empty($ids)) {
            return [];
        }

        $columnas = ['r.id_cotizacion', 'k.concepto', 'k.valor'];
        if (Schema::hasColumn('cotizacion_proveedor_resumen_costo', 'valor_bs')) {
            $columnas[] = 'k.valor_bs';
            $columnas[] = 'k.tasa_cambio';
        }
        $filas = DB::table('cotizacion_proveedor_resumen_costo as k')
            ->join('cotizacion_proveedor_resumen as r', 'r.id', '=', 'k.id_cotizacion_proveedor_resumen')
            ->whereIn('r.id_cotizacion', $ids)
            ->get($columnas)
            ->groupBy('id_cotizacion');

        $out = [];
        foreach ($ids as $id) {
            $out[$id] = ResumenCostoClasificador::sumarColumnasBolivia($filas->get($id, collect()));
        }

        return $out;
    }

    private function formatBs($value)
    {
        return 'Bs ' . number_format((float) $value, 2, ',', '.');
    }

    public function getHeadersData($idContenedor)
    {
        $idContenedor = (int) $idContenedor;
        $userId = (int) auth()->id();
        $user = JWTAuth::parseToken()->authenticate();
        $usergroup = $user->getNombreGrupo();

        $headers = $this->fetchContenedorHeadersMetrics($idContenedor, $userId);
        $contenedor = Contenedor::with('pais')->find($idContenedor);
        if (!$contenedor) {
            return response()->json([
                'success' => false,
                'message' => 'Contenedor no encontrado'
            ], 404);
        }
        $paisFlags = $this->resolveContenedorHeaderFlags($contenedor);

        // Preparar los headers
        $headersData = [
            'cbm_total_china' => [
                'value' => $headers ? $headers->cbm_total_china : 0,
                'label' => 'CBM',
                'icon' => $paisFlags['china']
            ],
            'cbm_total_peru' => [
                'value' => $headers ? $headers->cbm_total_peru : 0,
                'label' => 'CBM',
                'icon' => $paisFlags['destino']
            ],
            'cbm_total_imo' => [
                'value' => $this->cbmImoHeaderValue($headers, $contenedor),
                'label' => 'CBM IMO',
                'icon' => 'mdi:biohazard'
            ],
            'cbm_vendido' => [
                'value' => $headers ? $headers->cbm_vendido : 0,
                'label' => 'CBM Vendido',
                'icon' => 'mage:box-3d'
            ],
            'cbm_pendiente' => [
                'value' => $headers ? $headers->cbm_pendiente : 0,
                'label' => 'CBM Pendiente',
                'icon' => 'mage:box-3d'
            ],
            'cbm_embarcado' => [
                'value' => $headers ? $headers->cbm_embarcado : 0,
                'label' => 'CBM Embarcado',
                'icon' => 'mage:box-3d'
            ],
            'qty_items' => [
                'value' => $headers ? $headers->total_qty_items : 0,
                'label' => 'Items',
                'icon' => 'bi:boxes'
            ],
            'total_logistica_pagado' => [
                'value' => $headers ? $headers->total_logistica_pagado : 0,
                'label' => 'Logist. Pagado',
                'icon' => 'cryptocurrency-color:soc'
            ],
            'total_logistica' => [
                'value' => $headers ? $headers->total_logistica : 0,
                'label' => 'Logist.',
                'icon' => 'cryptocurrency-color:soc'
            ],
            //total_diferencia_impuestos_logistica (reemplazado por saldos juntos, sin netear)
            'total_fob' => [
                'value' => $headers ? $headers->total_fob : 0,
                'label' => 'Fob',
                'icon' => 'cryptocurrency-color:soc'
            ],
            'total_impuestos' => [
                'value' => $headers ? $headers->total_impuestos : 0,
                'label' => 'Impuestos',
                'icon' => 'cryptocurrency-color:soc'
            ],
        ];

        $headersData = array_merge(
            $headersData,
            $this->buildSaldoLogisticaHeader($this->computeSaldosLogisticaCotizaciones($idContenedor))
        );

        // Conteo NUEVO / ANTIGUO (tipo_cliente) — solo para Jefe Marketing en prospectos
        if ($usergroup === Usuario::JEFE_MARKETING) {
            $tipoCounts = DB::table('contenedor_consolidado_cotizacion as c')
                ->leftJoin('contenedor_consolidado_tipo_cliente as t', 't.id', '=', 'c.id_tipo_cliente')
                ->where('c.id_contenedor', $idContenedor)
                ->whereNull('c.deleted_at')
                ->where('c.estado_cotizador', 'CONFIRMADO')
                ->whereNull('c.id_cliente_importacion')
                ->selectRaw("
                    SUM(CASE WHEN UPPER(TRIM(COALESCE(t.name, ''))) = 'NUEVO' THEN 1 ELSE 0 END) as total_nuevo,
                    SUM(CASE WHEN UPPER(TRIM(COALESCE(t.name, ''))) = 'ANTIGUO' THEN 1 ELSE 0 END) as total_antiguo
                ")
                ->first();

            $headersData['clientes_nuevo'] = [
                'value' => (int) ($tipoCounts->total_nuevo ?? 0),
                'label' => 'Nuevo',
                'icon' => 'i-heroicons-user-plus',
            ];
            $headersData['clientes_antiguo'] = [
                'value' => (int) ($tipoCounts->total_antiguo ?? 0),
                'label' => 'Antiguo',
                'icon' => 'i-heroicons-user',
            ];
        }

        if (Usuario::esRolAlmacenChina($usergroup)) {
            $headersData = app(CustomersHeadersService::class)->buildForContenedor($idContenedor);
            if (isset($headersData['cbm_pais'])) {
                $headersData['cbm_pais']['label'] = 'CBM';
                $headersData['cbm_pais']['icon'] = $paisFlags['destino'];
            }

            return response()->json(array_merge([
                'success' => true,
                'data' => $headersData,
                'data_pagos' => [],
                'f_cierre' => $contenedor->fecha_cierre ?? $contenedor->f_cierre,
                'carga' => $contenedor->cargaConParte(),
                'excel_seguimiento_drive' => $this->excelSeguimientoDrivePayload($idContenedor, $user),
                'url_clientes' => OrganizacionPortalUrls::urlClientes(
                    OrganizacionPortalUrls::orgIdFromParent($contenedor)
                ),
            ], $contenedor->packingEmbarquePayload(fn ($u) => $this->cdnStorageUrl($u))));
        }

        $roleAllowedMap = [
            Usuario::ROL_COTIZADOR => ['cbm_vendido', 'cbm_pendiente', 'cbm_embarcado', 'qty_items', 'cbm_total_peru', 'cbm_total_china','cbm_total_imo'],
            Usuario::ROL_SOCIO => ['cbm_total_china', 'cbm_total_peru', 'cbm_pendiente', 'cbm_total_imo', 'total_fob', 'total_isd', 'total_logistica', 'total_impuestos'],
            Usuario::ROL_ALMACEN_CHINA => ['cbm_total_china', 'cbm_total_peru'],
            Usuario::ROL_ENCARGADO_CHINA => ['cbm_total_china', 'cbm_total_peru'],
            Usuario::ROL_ADMINISTRACION => ['cbm_total_china', 'cbm_total_peru', 'qty_items', 'total_logistica', 'total_logistica_pagado', 'saldos'],
            Usuario::ROL_COORDINACION => ['cbm_total_china', 'cbm_total_peru', 'qty_items', 'total_logistica', 'total_logistica_pagado'],
            Usuario::ROL_CONTABILIDAD => ['cbm_total_china', 'cbm_total_peru', 'qty_items', 'total_logistica', 'total_logistica_pagado', 'saldos'],
            Usuario::ROL_JEFE_IMPORTACION => ['cbm_total_china', 'cbm_total_peru', 'qty_items', 'total_logistica', 'total_logistica_pagado'],
            Usuario::ROL_COORDINADOR_GENERAL => ['cbm_total_china', 'cbm_total_peru', 'qty_items', 'total_logistica', 'total_logistica_pagado'],
            Usuario::JEFE_MARKETING => ['cbm_total_china', 'cbm_total_peru', 'qty_items', 'total_logistica', 'total_logistica_pagado'],
            Usuario::ROL_RRHH => ['cbm_vendido', 'cbm_pendiente', 'cbm_embarcado', 'qty_items', 'cbm_total_peru', 'cbm_total_china', 'cbm_total_imo'],
        ];
        $userIdCheck = $user->ID_Usuario;
        $esHeadersSocio = $usergroup === Usuario::ROL_SOCIO
            || (int) $user->getAttribute('ID_Organizacion') !== 1;

        if ($esHeadersSocio) {
            $headersData = $this->buildSocioHeadersData($headers, $paisFlags, $contenedor);
        } elseif (array_key_exists($usergroup, $roleAllowedMap)) {
            $allowedKeys = $roleAllowedMap[$usergroup];
            $headersData = array_filter($headersData, function ($key) use ($allowedKeys) {
                return in_array($key, $allowedKeys);
            }, ARRAY_FILTER_USE_KEY);
        } else {
            $allowedKeys = $roleAllowedMap[Usuario::ROL_COTIZADOR];
            $headersData = array_filter($headersData, function ($key) use ($allowedKeys) {
                return in_array($key, $allowedKeys);
            }, ARRAY_FILTER_USE_KEY);
        }

        // Fechas proyectadas a 60/65/67 CBM bajo el indicador CBM China en todos los perfiles.
        if (isset($headersData['cbm_total_china']) && empty($headersData['cbm_total_china']['sublines'])) {
            $headersData['cbm_total_china']['sublines'] = app(CustomersHeadersService::class)
                ->sublineasProyeccionCbm($idContenedor);
        }

        // Headers exclusivos para el tab de pagos (solo contabilidad) - solo en cotizacion-final
        $headersDataPagos = [];

        if (Usuario::cotizadorVeProspectosDeTodos($userIdCheck) || $usergroup === Usuario::ROL_RRHH) {
            // CBM Vendido por usuario (estado CONFIRMADO)
            //remove cbm_vendido 
            unset($headersData['cbm_vendido']);
            $vendidoRows = DB::table('contenedor_consolidado_cotizacion as c')
                ->leftJoin('usuario as u', 'u.ID_Usuario', '=', 'c.id_usuario')
                ->where('c.id_contenedor', $idContenedor)
                ->whereNull('c.deleted_at')
                ->where('c.estado_cotizador', 'CONFIRMADO')
                ->select(
                    DB::raw('u.No_Nombres_Apellidos as nombre'),
                    DB::raw('COALESCE(SUM(c.volumen),0) as cbm_vendido'),
                    (DB::raw('SUM(c.volumen) as cbm_vendido_total'))
                )
                ->groupBy('u.No_Nombres_Apellidos')
                ->get();
            $vendidoMap = [];
            foreach ($vendidoRows as $r) {
                $nombre = is_string($r->nombre) ? trim($r->nombre) : '';
                if ($nombre === '' || $nombre === null) {
                    continue; // skip empty/null names
                }
                $vendidoMap[$nombre] = (float) $r->cbm_vendido;
            }

            // CBM Pendiente por usuario (estado != CONFIRMADO)
            $pendienteRows = DB::table('contenedor_consolidado_cotizacion as c')
                ->leftJoin('usuario as u', 'u.ID_Usuario', '=', 'c.id_usuario')
                ->where('c.id_contenedor', $idContenedor)
                ->whereNull('c.deleted_at')
                ->where('c.estado_cotizador', '!=', 'CONFIRMADO')
                ->select(DB::raw('u.No_Nombres_Apellidos as nombre'), DB::raw('COALESCE(SUM(c.volumen),0) as cbm_pendiente'))
                ->groupBy('u.No_Nombres_Apellidos')
                ->get();
            $pendienteMap = [];
            foreach ($pendienteRows as $r) {
                $nombre = is_string($r->nombre) ? trim($r->nombre) : '';
                if ($nombre === '' || $nombre === null) {
                    continue; // skip empty/null names
                }
                $pendienteMap[$nombre] = (float) $r->cbm_pendiente;
            }

            // CBM Embarcado por usuario (proveedores LOADED)
            $embarcadoRows = DB::table('contenedor_consolidado_cotizacion_proveedores as cccp')
                ->join('contenedor_consolidado_cotizacion as cc', 'cc.id', '=', 'cccp.id_cotizacion')
                ->leftJoin('usuario as u', 'u.ID_Usuario', '=', 'cc.id_usuario')
                ->where('cccp.id_contenedor', $idContenedor)
                ->whereNull('cc.deleted_at')
                ->where('cccp.estados_proveedor', 'LOADED')
                ->select(DB::raw('u.No_Nombres_Apellidos as nombre'), DB::raw('COALESCE(SUM(cccp.cbm_total_china),0) as cbm_embarcado'))
                ->groupBy('u.No_Nombres_Apellidos')
                ->get();
            $embarcadoMap = [];
            foreach ($embarcadoRows as $r) {
                $nombre = is_string($r->nombre) ? trim($r->nombre) : '';
                if ($nombre === '' || $nombre === null) {
                    continue; // skip empty/null names
                }
                $embarcadoMap[$nombre] = (float) $r->cbm_embarcado;
            }
            // Formatear valores por usuario como moneda (dólares) para mostrar
            $vendidoMapFormatted = [];
            foreach ($vendidoMap as $nombre => $valor) {
                $vendidoMapFormatted[$nombre] = number_format((float)$valor, 2, '.', '');
            }
            $pendienteMapFormatted = [];
            foreach ($pendienteMap as $nombre => $valor) {
                $pendienteMapFormatted[$nombre] = number_format((float)$valor, 2, '.', '');
            }
            $embarcadoMapFormatted = [];
            foreach ($embarcadoMap as $nombre => $valor) {
                $embarcadoMapFormatted[$nombre] = number_format((float)$valor, 2, '.', '');
            }
            // Adjuntar el desglose por usuario dentro de los mismos headersData
            if (isset($headersData['cbm_total_peru'])) {
                $headersData['cbm_total_peru']['por_usuario'] = $vendidoMapFormatted;
                $headersData['cbm_total_peru']['value'] = number_format(array_sum($vendidoMap), 2, '.', '');
            } else {
                $headersData['cbm_total_peru'] = [
                    'value' => number_format(array_sum($vendidoMap), 2, '.', ''),
                    'label' => 'CBM Vendido',
                    'icon' => 'i-heroicons-currency-dollar',
                    'por_usuario' => $vendidoMapFormatted
                ];
            }
            if (isset($headersData['cbm_pendiente'])) {
                $headersData['cbm_pendiente']['por_usuario'] = $pendienteMapFormatted;
                $headersData['cbm_pendiente']['value'] = number_format(array_sum($pendienteMap), 2, '.', '');
            } else {
                $headersData['cbm_pendiente'] = [
                    'value' => number_format(array_sum($pendienteMap), 2, '.', ''),
                    'label' => 'CBM Pendiente',
                    'icon' => 'i-heroicons-currency-dollar',
                    'por_usuario' => $pendienteMapFormatted
                ];
            }
            if (isset($headersData['cbm_embarcado'])) {
                $headersData['cbm_embarcado']['por_usuario'] = $embarcadoMapFormatted;
                $headersData['cbm_embarcado']['value'] = number_format(array_sum($embarcadoMap), 2, '.', '');
            } else {
                $headersData['cbm_embarcado'] = [
                    'value' => number_format(array_sum($embarcadoMap), 2, '.', ''),
                    'label' => 'CBM Embarcado',
                    'icon' => 'i-heroicons-currency-dollar',
                    'por_usuario' => $embarcadoMapFormatted
                ];
            }

            $headersData['total_logistica'] = [
                'value' => $headers ? $headers->total_logistica : 0,
                'label' => 'Logist.',
                'icon' => 'cryptocurrency-color:soc',
            ];

            // Format values as currency where applicable before returning
            $headersData = $this->applyCurrencyToHeaders($headersData);
            return response()->json(array_merge([
                'success' => true,
                'data' => $headersData,
                'data_pagos' => $headersDataPagos,
                'carga' => $contenedor->cargaConParte(),
                'f_cierre' => $contenedor->fecha_cierre??$contenedor->f_cierre,
                'excel_seguimiento_drive' => $this->excelSeguimientoDrivePayload($idContenedor, $user),
                'url_clientes' => OrganizacionPortalUrls::urlClientes(
                    OrganizacionPortalUrls::orgIdFromParent($contenedor)
                ),
            ], $contenedor->packingEmbarquePayload(fn ($u) => $this->cdnStorageUrl($u))));
        }

        // Format values as currency where applicable before returning
        $headersData = $this->applyCurrencyToHeaders($headersData);
        return response()->json(array_merge([
            'success' => true,
            'data' => $headersData,
            'data_pagos' => $headersDataPagos,
            'f_cierre' => $contenedor->fecha_cierre??$contenedor->f_cierre,
            'carga' => $contenedor->cargaConParte(),
            'excel_seguimiento_drive' => $this->excelSeguimientoDrivePayload($idContenedor, $user),
            'url_clientes' => OrganizacionPortalUrls::urlClientes(
                OrganizacionPortalUrls::orgIdFromParent($contenedor)
            ),
        ], $contenedor->packingEmbarquePayload(fn ($u) => $this->cdnStorageUrl($u))));
    }

    /**
     * @param int $idContenedor
     * @param \App\Models\Usuario $user
     * @return array<string, mixed>|null
     */
    private function excelSeguimientoDrivePayload($idContenedor, $user)
    {
        $driveService = app(SeguimientoConsolidadoDriveService::class);
        $driveService->ensureVinculadoIfEligible((int) $idContenedor);

        $status = $driveService->getStatus((int) $idContenedor);

        return !empty($status['success']) ? ($status['data'] ?? null) : null;
    }
    
    /**
     * @OA\Post(
     *     path="/carga-consolidada/contenedor/cotizaciones",
     *     tags={"Cotizaciones"},
     *     summary="Crear cotización",
     *     description="Crea una nueva cotización para un contenedor subiendo un archivo Excel",
     *     operationId="storeCotizacion",
     *     security={{"bearerAuth":{}}},
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\MediaType(
     *             mediaType="multipart/form-data",
     *             @OA\Schema(
     *                 @OA\Property(property="id_contenedor", type="integer"),
     *                 @OA\Property(property="cotizacion", type="string", format="binary")
     *             )
     *         )
     *     ),
     *     @OA\Response(response=200, description="Cotización creada exitosamente"),
     *     @OA\Response(response=400, description="Datos inválidos"),
     *     @OA\Response(response=404, description="Contenedor no encontrado")
     * )
     */
    public function store(Request $request)
    {
        try {
            // Validar los datos requeridos
            if (!$request->has('id_contenedor')) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'El ID del contenedor es requerido'
                ], 400);
            }

            // Validar que el contenedor existe
            $contenedor = Contenedor::find($request->id_contenedor);
            if (!$contenedor) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'El contenedor especificado no existe'
                ], 404);
            }

            // Validar el archivo subido
            if (!$request->hasFile('cotizacion')) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'No se ha proporcionado ningún archivo'
                ], 400);
            }

            $file = $request->file('cotizacion');

            // Crear un directorio temporal si no existe
            $tempPath = storage_path('app/temp');
            if (!file_exists($tempPath)) {
                mkdir($tempPath, 0755, true);
            }

            // Mover el archivo a nuestro directorio temporal
            $tempFileName = uniqid('cotizacion_') . '.' . $file->getClientOriginalExtension();
            $tempFilePath = $tempPath . '/' . $tempFileName;

            // Copiar el archivo al directorio temporal
            copy($file->getRealPath(), $tempFilePath);


            $cotizacion = [
                'name' => $file->getClientOriginalName(),
                'type' => $file->getMimeType(),
                'tmp_name' => $tempFilePath,
                'error' => 0,
                'size' => $file->getSize()
            ];

            // Iniciar transacción de base de datos para todo el flujo
            DB::beginTransaction();

            try {
                // Subir archivo usando el sistema de almacenamiento de Laravel
                $fileName = time() . '_' . $file->getClientOriginalName();
                $storedPath = $this->storageStoreUpload($file, 'assets/images/agentecompra', $fileName);

                Log::info('Cotizacion: ' . json_encode($cotizacion));
                Log::info('Data: ' . $storedPath);

                $dataToInsert = $this->getCotizacionData($cotizacion);

                // Verificar si getCotizacionData devolvió un error
                if (!is_array($dataToInsert)) {
                    DB::rollBack();
                    $this->objectStorage()->delete($storedPath);
                    return response()->json([
                        'status' => 'error',
                        'success' => false,
                        'message' => 'Error al procesar el archivo: ' . $dataToInsert
                    ], 500);
                }

                $dataToInsert['cotizacion_file_url'] = $storedPath;
                $dataToInsert['id_contenedor'] = $request->id_contenedor;
                $dataToInsert['id_usuario'] = Auth::id();
                $dataToInsert['uuid'] = Str::uuid();
                // Crear la cotización
                $cotizacionModel = Cotizacion::create($dataToInsert);

                if (!$cotizacionModel) {
                    DB::rollBack();
                    $this->objectStorage()->delete($storedPath);
                    return response()->json([
                        'status' => 'error',
                        'success' => false,
                        'message' => 'No se pudo crear la cotización'
                    ], 500);
                }

                $idCotizacion = $cotizacionModel->id;
                $dataToInsert['id_cotizacion'] = $idCotizacion;

                // Obtener datos de proveedores
                $dataEmbarque = $this->getEmbarqueData($cotizacion, $dataToInsert);

                // Insertar proveedores (uno por uno) y sus items si existen
                if (!empty($dataEmbarque)) {
                    try {
                        $insertedCount = 0;
                        foreach ($dataEmbarque as $prov) {
                            $items = isset($prov['items']) ? $prov['items'] : [];
                            if (isset($prov['items'])) {
                                unset($prov['items']);
                            }
                            $provModel = CotizacionProveedor::create($prov);
                            $insertedCount++;
                            if ($provModel && !empty($items)) {
                                foreach ($items as $item) {
                                    \App\Models\CargaConsolidada\CotizacionProveedorItem::create([
                                        'id_contenedor' => $provModel->id_contenedor,
                                        'id_cotizacion' => $provModel->id_cotizacion,
                                        'id_proveedor' => $provModel->id,
                                        'initial_price' => $item['initial_price'] ?? null,
                                        'initial_qty' => $item['initial_qty'] ?? null,
                                        'initial_name' => $item['initial_name'] ?? null,
                                        'final_price' => $item['final_price'] ?? null,
                                        'final_qty' => $item['final_qty'] ?? null,
                                        'final_name' => $item['final_name'] ?? null,
                                        'tipo_producto' => $item['tipo_producto'] ?? 'GENERAL',
                                    ]);
                                }
                            }
                        }
                        Log::info('Proveedores insertados correctamente: ' . $insertedCount);
                    } catch (\Exception $e) {
                        Log::error('Error al insertar proveedores: ' . $e->getMessage());
                        DB::rollBack();
                        $this->objectStorage()->delete($storedPath);
                        return response()->json([
                            'status' => 'error',
                            'success' => false,
                            'message' => 'Error al insertar proveedores: ' . $e->getMessage()
                        ], 500);
                    }
                }

                $nombre = $dataToInsert['nombre'];

                // Ya tenemos el contenedor validado desde el inicio
                $f_cierre = $contenedor->f_cierre;

                $message = 'Hola ' . $nombre . ' pudiste revisar la cotización enviada? 
                Te comento que cerramos nuestro consolidado este ' . $f_cierre . ' Por favor si cuentas con alguna duda me avisas y puedo llamarte para aclarar tus dudas.';

                $telefono = preg_replace('/\s+/', '', $dataToInsert['telefono']);
                $telefono = $telefono ? $telefono . '@c.us' : '';

                $data_json = [
                    'message' => $message,
                    'phoneNumberId' => $telefono,
                ];

                // Aquí podrías agregar la lógica para guardar en la tabla de crons si es necesario

                // Si todo salió bien, confirmar la transacción
                DB::commit();

                // Crear notificación para Coordinación
                $this->crearNotificacionCoordinacion($cotizacionModel, $contenedor);

                // Limpiar el archivo temporal
                if (file_exists($cotizacion['tmp_name'])) {
                    unlink($cotizacion['tmp_name']);
                }

                return response()->json([
                    'id' => $idCotizacion,
                    'status' => 'success',
                    'success' => true,
                    'message' => 'Cotización creada exitosamente'
                ]);
            } catch (\Exception $e) {
                // En caso de cualquier error, hacer rollback y limpiar archivos
                DB::rollBack();

                if (isset($storedPath)) {
                    $this->objectStorage()->delete($storedPath);
                }

                // Limpiar archivo temporal
                if (file_exists($cotizacion['tmp_name'])) {
                    unlink($cotizacion['tmp_name']);
                }

                Log::error('Error en store de cotizaciones: ' . $e->getMessage());
                return response()->json([
                    'status' => 'error',
                    'success' => false,
                    'message' => 'Error al procesar la cotización: ' . $e->getMessage()
                ], 500);
            }
        } catch (\Exception $e) {
            Log::error('Error en store de cotizaciones: ' . $e->getMessage());
            return response()->json([
                'status' => 'error',
                'success' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }
    /**
     * @OA\Post(
     *     path="/carga-consolidada/contenedor/cotizaciones/from-calculadora",
     *     tags={"Cotizaciones"},
     *     summary="Crear cotización desde calculadora",
     *     description="Crea una nueva cotización desde calculadora subiendo un archivo Excel",
     *     operationId="storeFromCalculadora",
     *     security={{"bearerAuth":{}}},
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\MediaType(
     *             mediaType="multipart/form-data",
     *             @OA\Schema(
     *                 @OA\Property(property="id_contenedor", type="integer"),
     *                 @OA\Property(property="cotizacion", type="string", format="binary")
     *             )
     *         )
     *     ),
     *     @OA\Response(response=200, description="Cotización creada exitosamente"),
     *     @OA\Response(response=400, description="Datos inválidos"),
     *     @OA\Response(response=404, description="Contenedor no encontrado")
     * )
     */
    public function storeFromCalculadora(Request $request)
    {
        try {
            // Validar los datos requeridos
            if (!$request->has('id_contenedor')) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'El ID del contenedor es requerido'
                ], 400);
            }

            // Validar que el contenedor existe
            $contenedor = Contenedor::find($request->id_contenedor);
            if (!$contenedor) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'El contenedor especificado no existe'
                ], 404);
            }

            // Validar el archivo subido
            if (!$request->hasFile('cotizacion')) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'No se ha proporcionado ningún archivo'
                ], 400);
            }

            $file = $request->file('cotizacion');

            // Crear un directorio temporal si no existe
            $tempPath = storage_path('app/temp');
            if (!file_exists($tempPath)) {
                mkdir($tempPath, 0755, true);
            }

            // Mover el archivo a nuestro directorio temporal
            $tempFileName = uniqid('cotizacion_') . '.' . $file->getClientOriginalExtension();
            $tempFilePath = $tempPath . '/' . $tempFileName;

            // Copiar el archivo al directorio temporal
            copy($file->getRealPath(), $tempFilePath);


            $cotizacion = [
                'name' => $file->getClientOriginalName(),
                'type' => $file->getMimeType(),
                'tmp_name' => $tempFilePath,
                'error' => 0,
                'size' => $file->getSize()
            ];

            // Iniciar transacción de base de datos para todo el flujo
            DB::beginTransaction();

            try {
                $fileName = time() . '_' . $file->getClientOriginalName();
                $storedPath = $this->storageStoreUpload($file, 'assets/images/agentecompra', $fileName);

                Log::info('Cotizacion desde calculadora: ' . json_encode($cotizacion));
                Log::info('Data: ' . $storedPath);

                $dataToInsert = $this->getCotizacionDataFromCalculadora($cotizacion);

                // Verificar si getCotizacionDataFromCalculadora devolvió un error
                if (!is_array($dataToInsert)) {
                    DB::rollBack();
                    $this->objectStorage()->delete($storedPath); // Limpiar el archivo si hay error
                    return response()->json([
                        'status' => 'error',
                        'success' => false,
                        'message' => 'Error al procesar el archivo: ' . $dataToInsert
                    ], 500);
                }

                $dataToInsert['cotizacion_file_url'] = $storedPath;
                $dataToInsert['id_contenedor'] = $request->id_contenedor;
                $dataToInsert['id_usuario'] = Auth::id();
                $dataToInsert['uuid'] = Str::uuid();
                // Crear la cotización
                $cotizacionModel = Cotizacion::create($dataToInsert);

                if (!$cotizacionModel) {
                    DB::rollBack();
                    $this->objectStorage()->delete($storedPath);
                    return response()->json([
                        'status' => 'error',
                        'success' => false,
                        'message' => 'No se pudo crear la cotización'
                    ], 500);
                }

                $idCotizacion = $cotizacionModel->id;
                $dataToInsert['id_cotizacion'] = $idCotizacion;

                // Obtener datos de proveedores
                $dataEmbarque = $this->getEmbarqueData($cotizacion, $dataToInsert);

                // Insertar proveedores (uno por uno) y sus items si existen
                if (!empty($dataEmbarque)) {
                    try {
                        $insertedCount = 0;
                        foreach ($dataEmbarque as $prov) {
                            $items = isset($prov['items']) ? $prov['items'] : [];
                            if (isset($prov['items'])) {
                                unset($prov['items']);
                            }
                            $provModel = CotizacionProveedor::create($prov);
                            $insertedCount++;
                            if ($provModel && !empty($items)) {
                                foreach ($items as $item) {
                                    \App\Models\CargaConsolidada\CotizacionProveedorItem::create([
                                        'id_contenedor' => $provModel->id_contenedor,
                                        'id_cotizacion' => $provModel->id_cotizacion,
                                        'id_proveedor' => $provModel->id,
                                        'initial_price' => $item['initial_price'] ?? null,
                                        'initial_qty' => $item['initial_qty'] ?? null,
                                        'initial_name' => $item['initial_name'] ?? null,
                                        'final_price' => $item['final_price'] ?? null,
                                        'final_qty' => $item['final_qty'] ?? null,
                                        'final_name' => $item['final_name'] ?? null,
                                        'tipo_producto' => $item['tipo_producto'] ?? 'GENERAL',
                                    ]);
                                }
                            }
                        }
                        Log::info('Proveedores insertados correctamente: ' . $insertedCount);
                    } catch (\Exception $e) {
                        Log::error('Error al insertar proveedores: ' . $e->getMessage());
                        DB::rollBack();
                        $this->objectStorage()->delete($storedPath);
                        return response()->json([
                            'status' => 'error',
                            'success' => false,
                            'message' => 'Error al insertar proveedores: ' . $e->getMessage()
                        ], 500);
                    }
                }

                $nombre = $dataToInsert['nombre'];

                // Ya tenemos el contenedor validado desde el inicio
                $f_cierre = $contenedor->f_cierre;

                $message = 'Hola ' . $nombre . ' pudiste revisar la cotización enviada? 
                Te comento que cerramos nuestro consolidado este ' . $f_cierre . ' Por favor si cuentas con alguna duda me avisas y puedo llamarte para aclarar tus dudas.';

                $telefono = preg_replace('/\s+/', '', $dataToInsert['telefono']);
                $telefono = $telefono ? $telefono . '@c.us' : '';

                $data_json = [
                    'message' => $message,
                    'phoneNumberId' => $telefono,
                ];

                // Aquí podrías agregar la lógica para guardar en la tabla de crons si es necesario

                // Si todo salió bien, confirmar la transacción
                DB::commit();

                // Crear notificación para Coordinación
                $this->crearNotificacionCoordinacion($cotizacionModel, $contenedor);

                // Limpiar el archivo temporal
                if (file_exists($cotizacion['tmp_name'])) {
                    unlink($cotizacion['tmp_name']);
                }

                return response()->json([
                    'id' => $idCotizacion,
                    'status' => 'success',
                    'success' => true,
                    'message' => 'Cotización creada exitosamente'
                ]);
            } catch (\Exception $e) {
                // En caso de cualquier error, hacer rollback y limpiar archivos
                DB::rollBack();

                if (isset($storedPath)) {
                    $this->objectStorage()->delete($storedPath);
                }

                // Limpiar archivo temporal
                if (file_exists($cotizacion['tmp_name'])) {
                    unlink($cotizacion['tmp_name']);
                }

                Log::error('Error en store de cotizaciones: ' . $e->getMessage());
                return response()->json([
                    'status' => 'error',
                    'success' => false,
                    'message' => 'Error al procesar la cotización: ' . $e->getMessage()
                ], 500);
            }
        } catch (\Exception $e) {
            Log::error('Error en store de cotizaciones: ' . $e->getMessage());
            return response()->json([
                'status' => 'error',
                'success' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }
  
    /**
     * @OA\Delete(
     *     path="/carga-consolidada/contenedor/cotizaciones/{id}",
     *     tags={"Cotizaciones"},
     *     summary="Eliminar cotización",
     *     description="Elimina una cotización y sus proveedores asociados",
     *     operationId="destroyCotizacion",
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Cotización eliminada exitosamente"),
     *     @OA\Response(response=500, description="Error al eliminar")
     * )
     */
    public function destroy(Request $request, $id)
    {
        try {
            $validated = $request->validate([
                'deleted_reason_id' => 'nullable|integer|exists:reason_delete_cotizacion,id',
            ]);

            $cotizacion = Cotizacion::find($id);
            if (!$cotizacion) {
                return response()->json(['message' => 'Cotización no encontrada', 'success' => false], 404);
            }

            $esResumen = CotizacionProveedor::where('id_cotizacion', $id)
                ->where('modo_cotizacion', 'resumen')
                ->exists();
            $estadoResumen = (string) ($cotizacion->getAttribute('estado_resumen') ?: '');
            if ($esResumen && $estadoResumen === 'CONFIRMADO') {
                return response()->json([
                    'success' => false,
                    'message' => 'Solo se puede eliminar una cotización en estado COTIZADO.',
                ], 422);
            }

            DB::statement('SET FOREIGN_KEY_CHECKS = 0');
            $cotizacionProveedor = CotizacionProveedor::where('id_cotizacion', $id);
            $cotizacionProveedor->delete();
            $cotizacion->deleted_reason_id = $validated['deleted_reason_id'] ?? null;
            $cotizacion->save();
            $cotizacion->delete();
            DB::statement('SET FOREIGN_KEY_CHECKS = 1');
            return response()->json(['message' => 'Cotizacion borrada correctamente', 'success' => true]);
        } catch (\Exception $e) {
            return response()->json(['message' => 'Error al borrar cotizacion: ' . $e->getMessage()], 500);
        }
    }

    /**
     * @OA\Get(
     *     path="/carga-consolidada/cotizaciones/filter-options",
     *     tags={"Cotización"},
     *     summary="Obtener opciones de filtro",
     *     description="Obtiene las opciones de filtro disponibles para cotizaciones",
     *     operationId="filterOptionsCotizacion",
     *     security={{"bearerAuth":{}}},
     *     @OA\Response(response=200, description="Opciones obtenidas exitosamente")
     * )
     */
    public function filterOptions()
    {
        // Implementación básica
        return response()->json(['message' => 'Cotizacion filter options']);
    }

    /**
     * @OA\Get(
     *     path="/carga-consolidada/cotizaciones/{id}/documentacion",
     *     tags={"Cotización"},
     *     summary="Obtener documentación de cliente",
     *     description="Obtiene la documentación completa de una cotización para el cliente",
     *     operationId="showClientesDocumentacion",
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Documentación obtenida exitosamente"),
     *     @OA\Response(response=404, description="Cotización no encontrada")
     * )
     *
     * Obtener documentación de clientes para una cotización específica
     * Replica la funcionalidad del método showClientesDocumentacion de CodeIgniter
     */
    public function showClientesDocumentacion($id)
    {
        try {
            // Obtener la cotización principal con todas sus relaciones
            $cotizacion = Cotizacion::with([
                'documentacion',
                'proveedores',
                'documentacionAlmacen',
                'inspeccionAlmacen'
            ])
                ->where('id', $id)
                ->whereNotNull('estado')
                ->first();

            if (!$cotizacion) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cotización no encontrada'
                ], 404);
            }

            if ($cotizacion->proveedores->count() > 0) {
                $firstProvider = $cotizacion->proveedores->first();
                Log::info('Primer proveedor:', [
                    'id' => $firstProvider->id,
                    'code_supplier' => $firstProvider->code_supplier,
                    'volumen_doc' => $firstProvider->volumen_doc,
                    'valor_doc' => $firstProvider->valor_doc,
                    'id_cotizacion' => $firstProvider->id_cotizacion
                ]);
            }

            // Transformar los datos para mantener la estructura original
            $files = $cotizacion->documentacion->map(function ($file) {
                return [
                    'id' => $file->id,
                    'file_url' => $file->file_url,
                    'folder_name' => $file->name,
                    'id_proveedor' => $file->id_proveedor
                ];
            });

            $filesAlmacenDocumentacion = $cotizacion->documentacionAlmacen->map(function ($file) {
                return [
                    'id' => $file->id,
                    'file_url' => $file->file_path,
                    'folder_name' => $file->file_name,
                    'file_name' => $file->file_name,
                    'id_proveedor' => $file->id_proveedor,
                    'file_ext' => $file->file_ext
                ];
            });

            $providers = $cotizacion->proveedores->map(function ($provider) {
                return [
                    'code_supplier' => $provider->code_supplier,
                    'id' => $provider->id,
                    'volumen_doc' => $provider->volumen_doc ? (float) $provider->volumen_doc : null,
                    'valor_doc' => $provider->valor_doc ? (float) $provider->valor_doc : null,
                    'factura_comercial' => $this->cdnStorageUrl($provider->factura_comercial),
                    'excel_confirmacion' => $this->cdnStorageUrl($provider->excel_confirmacion),
                    'packing_list' => $this->cdnStorageUrl($provider->packing_list),
                ];
            });

            $filesAlmacenInspection = $cotizacion->inspeccionAlmacen->map(function ($file) {
                return [
                    'id' => $file->id,
                    'file_url' => $file->file_path,
                    'file_name' => $file->file_name,
                    'id_proveedor' => $file->id_proveedor,
                    'file_ext' => $file->file_type
                ];
            });

            // Debug: Verificar datos transformados
            Log::info('Files transformados:', ['count' => $files->count()]);
            Log::info('Providers transformados:', ['count' => $providers->count()]);
            if ($providers->count() > 0) {
                Log::info('Primer provider transformado:', $providers->first());
            }

            // Construir la respuesta similar a la original
            $result = [
                'id' => $cotizacion->id,
                'id_contenedor' => $cotizacion->id_contenedor,
                'organizacion_id' => $cotizacion->organizacion_id,
                'id_tipo_cliente' => $cotizacion->id_tipo_cliente,
                'id_cliente' => $cotizacion->id_cliente,
                'fecha' => $cotizacion->fecha,
                'nombre' => $cotizacion->nombre,
                'documento' => $cotizacion->documento,
                'correo' => $cotizacion->correo,
                'telefono' => $cotizacion->telefono,
                'volumen' => $cotizacion->volumen,
                'cotizacion_file_url' =>$this->generateImageUrl($cotizacion->cotizacion_file_url),
                'cotizacion_final_file_url' => $this->generateImageUrl($cotizacion->cotizacion_final_file_url),
                'estado' => $cotizacion->estado,
                'volumen_doc' => $cotizacion->volumen_doc,
                'valor_doc' => $cotizacion->valor_doc,
                'valor_cot' => $cotizacion->valor_cot,
                'volumen_china' => $cotizacion->volumen_china,
                'factura_comercial' => $this->cdnStorageUrl($cotizacion->factura_comercial),
                'id_usuario' => $cotizacion->id_usuario,
                'monto' => $cotizacion->monto,
                'fob' => $cotizacion->fob,
                'impuestos' => $cotizacion->impuestos,
                'tarifa' => $cotizacion->tarifa,
                'excel_comercial' => $cotizacion->excel_comercial,
                'excel_confirmacion' => $this->cdnStorageUrl($cotizacion->excel_confirmacion),
                'vol_selected' => $cotizacion->vol_selected,
                'estado_cliente' => $cotizacion->estado_cliente,
                'peso' => $cotizacion->peso,
                'tarifa_final' => $cotizacion->tarifa_final,
                'monto_final' => $cotizacion->monto_final,
                'volumen_final' => $cotizacion->volumen_final,
                'guia_remision_url' => $cotizacion->guia_remision_url,
                'factura_general_url' => $cotizacion->factura_general_url,
                'cotizacion_final_url' => $this->generateImageUrl($cotizacion->cotizacion_final_url),
                'estado_cotizador' => $cotizacion->estado_cotizador,
                'fecha_confirmacion' => $cotizacion->fecha_confirmacion,
                'estado_pagos_coordinacion' => $cotizacion->estado_pagos_coordinacion,
                'estado_cotizacion_final' => $cotizacion->estado_cotizacion_final,
                'impuestos_final' => $cotizacion->impuestos_final,
                'fob_final' => $cotizacion->fob_final,
                'note_administracion' => $cotizacion->note_administracion,
                'status_cliente_doc' => $cotizacion->status_cliente_doc,
                'logistica_final' => $cotizacion->logistica_final,
                'qty_item' => $cotizacion->qty_item,
                'id_cliente_importacion' => $cotizacion->id_cliente_importacion,
                'files' => $files,
                'files_almacen_documentacion' => $filesAlmacenDocumentacion,
                'providers' => $providers,
                'files_almacen_inspection' => $filesAlmacenInspection
            ];

            return response()->json([
                'success' => true,
                'data' => $result,
                'message' => 'Documentación de clientes obtenida exitosamente'
            ]);
        } catch (\Exception $e) {
            Log::error('Error al obtener documentación de clientes: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al obtener documentación de clientes: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Extrae datos de una cotización desde un archivo Excel para calculadora
     * @param array $cotizacion Array con información del archivo subido
     * @return array|string Datos extraídos o mensaje de error
     */
    /**
     * Extrae datos de una cotización desde un archivo Excel
     * @param array $cotizacion Array con información del archivo subido
     * @return array|string Datos extraídos o mensaje de error
     */
    public function getCotizacionData($cotizacion)
    {
        try {
            if (!file_exists($cotizacion['tmp_name'])) {
                Log::error('Archivo no encontrado en: ' . $cotizacion['tmp_name']);
                return 'Archivo no encontrado: ' . $cotizacion['tmp_name'];
            }

            Log::info('Intentando cargar archivo desde: ' . $cotizacion['tmp_name']);

            try {
                $objPHPExcel = IOFactory::load($cotizacion['tmp_name']);
            } catch (\Exception $e) {
                Log::error('Error al cargar archivo Excel: ' . $e->getMessage());
                return 'Error al cargar archivo Excel: ' . $e->getMessage();
            }

            $sheet = $objPHPExcel->getSheet(0);
            $nombre = $sheet->getCell('B8')->getValue();
            $documento = $sheet->getCell('B9')->getValue();
            $correo = $sheet->getCell('B10')->getValue();
            $telefono = $sheet->getCell('B11')->getValue();
            $volumen = $sheet->getCell('I11')->getCalculatedValue();
            $valorCot = $sheet->getCell('J14')->getCalculatedValue();

            // Normalizar texto para evitar errores de encoding/collation
            $nombre = $this->normalizarCampoTexto($nombre);
            $documento = $this->normalizarCampoTexto($documento);
            $correo = $this->normalizarCampoTexto($correo);
            $telefono = $this->normalizarTelefono($telefono);

            //get calculated value from cell e9
            $fecha = $sheet->getCell('E9')->getValue();
            if ($fecha == "=+TODAY()") {
                $fecha = date("Y-m-d");
            } else {
                $fecha = $this->convertDateFormat($fecha);
            }

            $tipoCliente = $sheet->getCell('E11')->getValue();

            //find if exists in table contenedor_consolidado_tipo_cliente with name = $tipoCliente else create new and get id
            $tipoClienteModel = TipoCliente::where('name', $tipoCliente)->first();
            if (!$tipoClienteModel) {
                $tipoClienteModel = TipoCliente::create(['name' => $tipoCliente]);
            }
            $idTipoCliente = $tipoClienteModel->id;

            if (trim($sheet->getCell('A23')->getValue()) == "ANTIDUMPING") {
                $monto = $sheet->getCell('J31')->getOldCalculatedValue();
                $fob = $sheet->getCell('J30')->getOldCalculatedValue();
                $impuestos = $sheet->getCell('J32')->getOldCalculatedValue();

            } else {
                $monto = $sheet->getCell('J30')->getOldCalculatedValue();
                $fob = $sheet->getCell('J29')->getOldCalculatedValue();
                $impuestos = $sheet->getCell('J31')->getOldCalculatedValue();
            }

            $tarifa = $monto / (($volumen <= 0 ? 1 : $volumen) < 1.00 ? 1 : ($volumen <= 0 ? 1 : $volumen));
            $peso = $sheet->getCell('I9')->getOldCalculatedValue();
            $highestRow = $sheet->getHighestRow();
            $qtyItem = 0;

            for ($row = 36; $row <= $highestRow; $row++) {
                $cellValue = $sheet->getCell('A' . $row)->getValue();
                if (is_numeric($cellValue) && $cellValue > 0) {
                    $qtyItem++;
                }
            }

            $data = [
                'nombre' => $nombre,
                'documento' => $documento,
                'correo' => $correo,
                'telefono' => $telefono,
                'volumen' => $volumen,
                'volumen_neto' => $volumen,
                'id_tipo_cliente' => $idTipoCliente,
                'fecha' => $fecha,
                'valor_cot' => $valorCot,
                'monto' => $monto,
                'tarifa' => $tarifa,
                'peso' => $peso,
                'fob' => $fob,
                'impuestos' => $impuestos,
                'qty_item' => $qtyItem
            ];
            Log::error('Data: ' . json_encode($data));
            return $data;
        } catch (Exception $e) {
            return $e->getMessage();
        }
    }

    /**
     * Extrae datos de una cotización desde un archivo Excel para calculadora
     * @param array $cotizacion Array con información del archivo subido
     * @return array|string Datos extraídos o mensaje de error
     */
    public function getCotizacionDataFromCalculadora($cotizacion)
    {
        try {
            if (!file_exists($cotizacion['tmp_name'])) {
                Log::error('Archivo no encontrado en: ' . $cotizacion['tmp_name']);
                return 'Archivo no encontrado: ' . $cotizacion['tmp_name'];
            }

            Log::info('Intentando cargar archivo desde calculadora: ' . $cotizacion['tmp_name']);

            try {
                $objPHPExcel = IOFactory::load($cotizacion['tmp_name']);
            } catch (\Exception $e) {
                Log::error('Error al cargar archivo Excel: ' . $e->getMessage());
                return 'Error al cargar archivo Excel: ' . $e->getMessage();
            }

            $sheet = $objPHPExcel->getSheet(0);
            $nombre = $sheet->getCell('B8')->getValue();
            $documento = $sheet->getCell('B9')->getValue();
            $correo = $sheet->getCell('B10')->getValue();
            $telefono = $sheet->getCell('B11')->getValue();
            $volumen = $sheet->getCell('I11')->getCalculatedValue();
            $valorCot = $sheet->getCell('J14')->getCalculatedValue();

            // Normalizar texto para evitar errores de encoding/collation
            $nombre = $this->normalizarCampoTexto($nombre);
            $documento = $this->normalizarCampoTexto($documento);
            $correo = $this->normalizarCampoTexto($correo);
            $telefono = $this->normalizarTelefono($telefono);

            //get calculated value from cell e9
            $fecha = $sheet->getCell('E9')->getValue();
            if ($fecha == "=+TODAY()") {
                $fecha = date("Y-m-d");
            } else {
                $fecha = $this->convertDateFormat($fecha);
            }

            $tipoCliente = $sheet->getCell('E11')->getValue();

            //find if exists in table contenedor_consolidado_tipo_cliente with name = $tipoCliente else create new and get id
            $tipoClienteModel = TipoCliente::where('name', $tipoCliente)->first();
            if (!$tipoClienteModel) {
                $tipoClienteModel = TipoCliente::create(['name' => $tipoCliente]);
            }
            $idTipoCliente = $tipoClienteModel->id;

            $readFloat = function (string $cell) use ($sheet): float {
                $value = $sheet->getCell($cell)->getCalculatedValue();
                if (!is_numeric($value)) {
                    $value = $sheet->getCell($cell)->getOldCalculatedValue();
                }
                if (is_string($value)) {
                    $value = str_replace([',', ' '], ['', ''], trim($value));
                }
                return is_numeric($value) ? (float) $value : 0.0;
            };

            // Para calculadora: FOB de J14
            $fob = $readFloat('J14');

            // Detectar antidumping por valor (layout actual) con fallback a label legacy
            $antidumpingValor = $readFloat('J24');
            $antidumping = $antidumpingValor > 0.00001 || trim((string) $sheet->getCell('A23')->getValue()) == "ANTIDUMPING";
            Log::info('ANTIDUMPING: ' . ($antidumping ? '1' : '0'));

            // Layout actual (calculadora regenerada):
            // - Servicio importación (logística): J41
            // - Impuestos: J42
            // - Monto total: J43 (solo referencial)
            $logistica = $readFloat('J41');
            $impuestos = $readFloat('J42');
            $montoTotal = $readFloat('J43');

            // Fallback para layouts previos (si viniera un archivo antiguo)
            if ($impuestos <= 0) {
                $impuestos = $readFloat($antidumping ? 'J33' : 'J32');
            }
            if ($logistica <= 0) {
                // Legacy: servicio + extras - descuento
                $servicio = $readFloat('J30');
                $extra = $readFloat('J31');
                $descuento = $readFloat('J32');
                $logistica = $servicio + $extra - $descuento;
            }
            if ($montoTotal <= 0) {
                $montoTotal = $logistica + $impuestos;
            }

            // Regla de negocio: en la cotización vinculada, "monto" representa
            // servicio de importación/logística (sin impuestos).
            $monto = $logistica;

            $divisorTarifa = (($volumen <= 0 ? 1 : $volumen) < 1.00 ? 1 : ($volumen <= 0 ? 1 : $volumen));
            $tarifa = $logistica / $divisorTarifa;
            $peso = $readFloat('I9');
            $highestRow = $sheet->getHighestRow();
            $qtyItem = 0;
            for ($row = 36; $row <= $highestRow; $row++) {
                $cellValue = $sheet->getCell('A' . $row)->getValue();
                if (is_numeric($cellValue) && $cellValue > 0) {
                    $qtyItem++;
                }
            }

            $data = [
                'nombre' => $nombre,
                'documento' => $documento,
                'correo' => $correo,
                'telefono' => $telefono,
                'volumen' => $volumen,
                'volumen_neto' => $volumen,
                'id_tipo_cliente' => $idTipoCliente,
                'fecha' => $fecha,
                'valor_cot' => $valorCot,
                'monto' => $monto,
                'tarifa' => $tarifa,
                'peso' => $peso,
                'fob' => $fob,
                'impuestos' => $impuestos,
                'qty_item' => $qtyItem
            ];
            Log::info('Data desde calculadora: ' . json_encode($data));
            return $data;
        } catch (Exception $e) {
            return $e->getMessage();
        }
    }

    /**
     * Actualizar cotización desde calculadora (similar a storeFromCalculadora pero para actualización)
     * Lee el Excel, actualiza monto, tarifa, impuestos, logística y proveedores usando códigos
     */
    public function updateFromCalculadora($id, $file)
    {
        try {
            $cotizacion = Cotizacion::find($id);
            if (!$cotizacion) {
                Log::error('Cotización no encontrada para actualizar desde calculadora', ['cotizacion_id' => $id]);
                return false;
            }

            // Extraer datos del Excel usando getCotizacionDataFromCalculadora
            $dataToInsert = $this->getCotizacionDataFromCalculadora($file);
            
            // Verificar si getCotizacionDataFromCalculadora devolvió un error
            if (!is_array($dataToInsert)) {
                Log::error('Error al extraer datos del Excel desde calculadora: ' . $dataToInsert);
                return false;
            }

            // Calcular logística desde el Excel (J30 + J31 - J32)
            try {
                $objPHPExcel = IOFactory::load($file['tmp_name']);
                $sheet = $objPHPExcel->getSheet(0);
                $readFloat = function (string $cell) use ($sheet): float {
                    $value = $sheet->getCell($cell)->getCalculatedValue();
                    if (!is_numeric($value)) {
                        $value = $sheet->getCell($cell)->getOldCalculatedValue();
                    }
                    if (is_string($value)) {
                        $value = str_replace([',', ' '], ['', ''], trim($value));
                    }
                    return is_numeric($value) ? (float) $value : 0.0;
                };

                // Layout actual: J41 ya contiene servicio de importación total.
                $logistica = $readFloat('J41');
                if ($logistica <= 0) {
                    // Fallback legacy: servicio + cargos - descuento (J30..J32).
                    $servicio = $readFloat('J30');
                    $cargosExtras = $readFloat('J31');
                    $descuento = $readFloat('J32');
                    $logistica = $servicio + $cargosExtras - $descuento;
                }
                $dataToInsert['logistica_final'] = $logistica;
            } catch (\Exception $e) {
                Log::warning('Error al calcular logística desde Excel: ' . $e->getMessage());
                // Si no se puede calcular, usar monto - impuestos como fallback
                $dataToInsert['logistica_final'] = ($dataToInsert['monto'] ?? 0) - ($dataToInsert['impuestos'] ?? 0);
            }

            // Actualizar archivo si se proporcionó uno nuevo
            if (isset($file['tmp_name']) && file_exists($file['tmp_name'])) {
                try {
                  
                    $oldFileUrl = $cotizacion->cotizacion_file_url;
                    if ($oldFileUrl && !filter_var($oldFileUrl, FILTER_VALIDATE_URL)) {
                        $oldPath = $this->objectStorage()->normalizeRelativePath($oldFileUrl);
                        if ($oldPath && strpos($oldPath, 'templates/') === false && strpos($oldPath, 'agentecompra') !== false) {
                            $this->objectStorage()->delete($oldPath);
                        }
                    }

                    $fileName = time() . '_' . $file['name'];
                    $uploadedFile = new \Illuminate\Http\UploadedFile(
                        $file['tmp_name'],
                        $file['name'],
                        $file['type'] ?? null,
                        null,
                        true
                    );
                    $storedPath = $this->storageStoreUpload($uploadedFile, 'assets/images/agentecompra', $fileName);
                    $dataToInsert['cotizacion_file_url'] = $storedPath;
                } catch (\Exception $e) {
                    Log::warning('Error al actualizar archivo, continuando con datos del Excel: ' . $e->getMessage());
                }
            }

            $dataToInsert['updated_at'] = now();

            // Verificar si existe fecha en la BD
            if ($cotizacion->fecha) {
                unset($dataToInsert['fecha']);
            }

            DB::statement('SET FOREIGN_KEY_CHECKS = 0');

            // Actualizar datos de la cotización (monto, tarifa, impuestos, logística)
            $cotizacion->update($dataToInsert);

            Log::info('Cotización actualizada desde calculadora', [
                'cotizacion_id' => $id,
                'monto' => $dataToInsert['monto'] ?? null,
                'impuestos' => $dataToInsert['impuestos'] ?? null,
                'tarifa' => $dataToInsert['tarifa'] ?? null,
                'logistica_final' => $dataToInsert['logistica_final'] ?? null
            ]);

            // Actualizar proveedores usando códigos
            $dataToInsert['id_cotizacion'] = $id;
            $dataToInsert['id_contenedor'] = $cotizacion->id_contenedor;

            // Obtener datos de proveedores del Excel
            $dataEmbarque = $this->getEmbarqueDataModified($file, $dataToInsert);

            // Emparejar por code_supplier (orden columnas Excel), no por índice orderBy id:
            // si los ítems se mueven entre proveedores o el orden de columnas no coincide con PK, antes se pisaban filas equivocadas.
            $existingProviders = CotizacionProveedor::where('id_cotizacion', $id)->get();

            $existingByCode = [];
            foreach ($existingProviders as $ep) {
                $ck = trim((string) ($ep->code_supplier ?? ''));
                if ($ck !== '') {
                    if (!isset($existingByCode[$ck])) {
                        $existingByCode[$ck] = $ep;
                    } else {
                        Log::warning('updateFromCalculadora: code_supplier duplicado en cotización', [
                            'cotizacion_id' => $id,
                            'code_supplier' => $ck,
                        ]);
                    }
                }
            }

            $noCodePool = $existingProviders
                ->filter(fn (CotizacionProveedor $ep) => trim((string) ($ep->code_supplier ?? '')) === '')
                ->sortBy('id')
                ->values();

            $noCodeIndex = 0;
            $matchedProveedorIds = [];

            foreach ($dataEmbarque as $emb) {
                $items = isset($emb['items']) ? $emb['items'] : [];
                $dataRow = $emb;
                if (isset($dataRow['items'])) {
                    unset($dataRow['items']);
                }

                $codeKey = trim((string) ($dataRow['code_supplier'] ?? ''));

                $proveedor = null;
                if ($codeKey !== '' && isset($existingByCode[$codeKey])) {
                    $proveedor = $existingByCode[$codeKey];
                    unset($existingByCode[$codeKey]);
                } elseif ($noCodeIndex < $noCodePool->count()) {
                    $proveedor = $noCodePool[$noCodeIndex];
                    $noCodeIndex++;
                }

                if ($proveedor !== null) {
                    $matchedProveedorIds[$proveedor->id] = true;
                    CotizacionProveedor::where('id', $proveedor->id)->update($dataRow);

                    \App\Models\CargaConsolidada\CotizacionProveedorItem::where('id_proveedor', $proveedor->id)->delete();
                    if (!empty($items)) {
                        foreach ($items as $item) {
                            \App\Models\CargaConsolidada\CotizacionProveedorItem::create([
                                'id_contenedor' => $dataRow['id_contenedor'] ?? $proveedor->id_contenedor,
                                'id_cotizacion' => $proveedor->id_cotizacion,
                                'id_proveedor' => $proveedor->id,
                                'initial_price' => $item['initial_price'] ?? null,
                                'initial_qty' => $item['initial_qty'] ?? null,
                                'initial_name' => $item['initial_name'] ?? null,
                                'final_price' => $item['final_price'] ?? null,
                                'final_qty' => $item['final_qty'] ?? null,
                                'final_name' => $item['final_name'] ?? null,
                                'tipo_producto' => $item['tipo_producto'] ?? 'GENERAL',
                            ]);
                        }
                    }
                } else {
                    Log::info('Insertando nuevo proveedor desde calculadora: ' . json_encode($dataRow));
                    $provModel = CotizacionProveedor::create($dataRow);
                    if ($provModel && !empty($items)) {
                        foreach ($items as $item) {
                            \App\Models\CargaConsolidada\CotizacionProveedorItem::create([
                                'id_contenedor' => $provModel->id_contenedor,
                                'id_cotizacion' => $provModel->id_cotizacion,
                                'id_proveedor' => $provModel->id,
                                'initial_price' => $item['initial_price'] ?? null,
                                'initial_qty' => $item['initial_qty'] ?? null,
                                'initial_name' => $item['initial_name'] ?? null,
                                'final_price' => $item['final_price'] ?? null,
                                'final_qty' => $item['final_qty'] ?? null,
                                'final_name' => $item['final_name'] ?? null,
                                'tipo_producto' => $item['tipo_producto'] ?? 'GENERAL',
                            ]);
                        }
                    }
                }
            }

            foreach ($existingProviders as $ep) {
                if (!isset($matchedProveedorIds[$ep->id])) {
                    \App\Models\CargaConsolidada\CotizacionProveedorItem::where('id_proveedor', $ep->id)->delete();
                    $ep->delete();
                }
            }

            DB::statement('SET FOREIGN_KEY_CHECKS = 1');
            
            Log::info('Cotización actualizada desde calculadora exitosamente', [
                'cotizacion_id' => $id,
                'monto' => $dataToInsert['monto'] ?? null,
                'impuestos' => $dataToInsert['impuestos'] ?? null,
                'tarifa' => $dataToInsert['tarifa'] ?? null,
                'logistica_final' => $dataToInsert['logistica_final'] ?? null
            ]);
            
            return "success";
        } catch (\Exception $e) {
            Log::error('Error en updateFromCalculadora: ' . $e->getMessage(), [
                'cotizacion_id' => $id,
                'trace' => $e->getTraceAsString()
            ]);
            DB::statement('SET FOREIGN_KEY_CHECKS = 1');
            return false;
        }
    }

    /**
     * Incrementa una columna de Excel (ej: A -> B, Z -> AA)
     * @param string $column Columna actual
     * @param int $increment Cantidad a incrementar
     * @return string Nueva columna
     */
    public function incrementColumn($column, $increment = 1)
    {
        $column = strtoupper($column); // Asegurarse de que todas las letras sean mayúsculas
        $length = strlen($column);
        $number = 0;

        // Convertir la columna a un número
        for ($i = 0; $i < $length; $i++) {
            $number = $number * 26 + (ord($column[$i]) - ord('A') + 1);
        }

        // Incrementar el número
        $number += $increment;

        // Convertir el número de vuelta a una columna
        $newColumn = '';
        while ($number > 0) {
            $remainder = ($number - 1) % 26;
            $newColumn = chr(ord('A') + $remainder) . $newColumn;
            $number = intval(($number - 1) / 26);
        }

        return $newColumn;
    }

    /**
     * Convierte el formato de fecha del Excel a formato Y-m-d
     * @param mixed $fecha Fecha del Excel
     * @return string Fecha en formato Y-m-d
     */
    private function convertDateFormat($fecha)
    {
        if (is_numeric($fecha)) {
            // Si es un número de serie de Excel, convertirlo a fecha
            $timestamp = ($fecha - 25569) * 86400;
            return date('Y-m-d', $timestamp);
        }

        // Si es una cadena, intentar parsearla
        $parsedDate = date_parse($fecha);
        if ($parsedDate['error_count'] === 0) {
            return date('Y-m-d', strtotime($fecha));
        }

        // Si no se puede parsear, devolver la fecha actual
        return date('Y-m-d');
    }

    /**
     * Normaliza texto proveniente de Excel/formularios para evitar problemas de
     * encoding/collation en MySQL (p.ej. caracteres invisibles de formato).
     */
    private function normalizarCampoTexto($value): ?string
    {
        if ($value === null) {
            return null;
        }

        // Excel puede devolver números; lo pasamos a string para normalizar.
        $text = is_string($value) ? $value : (string) $value;

        // Normalizar NBSP
        $text = str_replace("\xC2\xA0", ' ', $text);

        // Eliminar cualquier carácter "format" invisible (Unicode Cf),
        // incluyendo U+2060 (WORD JOINER) que aparece en tu caso.
        $text = preg_replace('/\p{Cf}/u', '', $text);

        // Eliminar caracteres de control (fallback)
        $text = preg_replace('/[\x00-\x1F\x7F]/u', '', $text);

        // Eliminar invisibles típicos (fallback extra)
        $text = preg_replace('/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}\x{00AD}\x{FEFF}]/u', '', $text);

        // Colapsar espacios y trim
        $text = preg_replace('/\s+/u', ' ', $text);
        $text = trim($text);

        return $text === '' ? null : $text;
    }

    private function normalizarTelefono($value): ?string
    {
        $text = $this->normalizarCampoTexto($value);
        if ($text === null) {
            return null;
        }

        $digits = preg_replace('/\D+/u', '', $text);
        if ($digits === '') {
            return null;
        }
        $orgId = auth()->user() ? (int) auth()->user()->getAttribute('ID_Organizacion') : 0;
        $conPrefijo = \App\Support\Phone\CountryPhoneHelper::ensureCountryCode(
            $digits,
            \App\Support\Phone\CountryPhoneHelper::codeForOrganizacionId($orgId)
        );

        return $conPrefijo !== '' ? $conPrefijo : $digits;
    }

    /**
     * Lee la plantilla de cotización inicial desde assets/templates
     * @return array|string Datos de la plantilla o mensaje de error
     */
    public function leerPlantillaCotizacionInicial()
    {
        try {
            $plantillaPath = public_path('assets/templates/PLANTILLA_COTIZACION_INICIAL.xlsm');

            if (!file_exists($plantillaPath)) {
                Log::error('Plantilla de cotización inicial no encontrada en: ' . $plantillaPath);
                return 'Plantilla de cotización inicial no encontrada: ' . $plantillaPath;
            }

            Log::info('Leyendo plantilla de cotización inicial desde: ' . $plantillaPath);

            try {
                $objPHPExcel = IOFactory::load($plantillaPath);
            } catch (\Exception $e) {
                Log::error('Error al cargar plantilla Excel: ' . $e->getMessage());
                return 'Error al cargar plantilla Excel: ' . $e->getMessage();
            }

            $sheet = $objPHPExcel->getSheet(0);

            // Leer datos básicos de la plantilla
            $datosPlantilla = [
                'nombre_plantilla' => $sheet->getCell('A1')->getValue() ?? 'PLANTILLA_COTIZACION_INICIAL',
                'fecha_plantilla' => $sheet->getCell('E9')->getValue() ?? date('Y-m-d'),
                'tipo_cliente_default' => $sheet->getCell('E11')->getValue() ?? '',
                'volumen_default' => $sheet->getCell('I11')->getCalculatedValue() ?? 0,
                'peso_default' => $sheet->getCell('I9')->getOldCalculatedValue() ?? 0,
                'valor_cot_default' => $sheet->getCell('J14')->getCalculatedValue() ?? 0,
                'monto_default' => $sheet->getCell('J30')->getOldCalculatedValue() ?? 0,
                'fob_default' => $sheet->getCell('J29')->getOldCalculatedValue() ?? 0,
                'impuestos_default' => $sheet->getCell('J31')->getOldCalculatedValue() ?? 0,
                'tarifa_default' => 0,
                'qty_item_default' => 0
            ];

            // Calcular tarifa por defecto
            if ($datosPlantilla['volumen_default'] > 0) {
                $datosPlantilla['tarifa_default'] = $datosPlantilla['monto_default'] / $datosPlantilla['volumen_default'];
            }

            // Contar items por defecto
            $highestRow = $sheet->getHighestRow();
            for ($row = 36; $row <= $highestRow; $row++) {
                $cellValue = $sheet->getCell('A' . $row)->getValue();
                if (is_numeric($cellValue) && $cellValue > 0) {
                    $datosPlantilla['qty_item_default']++;
                }
            }

            Log::info('Plantilla leída exitosamente: ' . json_encode($datosPlantilla));
            return $datosPlantilla;
        } catch (Exception $e) {
            Log::error('Error al leer plantilla de cotización inicial: ' . $e->getMessage());
            return 'Error al leer plantilla: ' . $e->getMessage();
        }
    }

    // Propiedades de la clase
    protected $defaultHoursContactado = 60; // 1 hora por defecto

    /**
     * Almacena una nueva cotización
     */
    public function storeCotizacion($data, $cotizacion)
    {
        try {
            $fileUrl = $this->uploadSingleFile([
                "name" => $cotizacion['name'],
                "type" => $cotizacion['type'],
                "tmp_name" => $cotizacion['tmp_name'],
                "error" => $cotizacion['error'],
                "size" => $cotizacion['size']
            ], 'assets/images/agentecompra/');

            $dataToInsert = $this->getCotizacionData($cotizacion);
            $dataToInsert['cotizacion_file_url'] = $fileUrl;
            $dataToInsert['id_contenedor'] = $data['id_contenedor'];
            $dataToInsert['id_usuario'] = Auth::id();

            $cotizacionModel = Cotizacion::create($dataToInsert);

            if ($cotizacionModel) {
                $idCotizacion = $cotizacionModel->id;
                $dataToInsert['id_cotizacion'] = $idCotizacion;

                $dataEmbarque = $this->getEmbarqueData($cotizacion, $dataToInsert);
                Log::error('Data embarque: ' . json_encode($dataEmbarque));

                // Insertar proveedores y sus items
                foreach ($dataEmbarque as $proveedor) {
                    $items = isset($proveedor['items']) ? $proveedor['items'] : [];
                    if (isset($proveedor['items'])) {
                        unset($proveedor['items']);
                    }
                    $proveedorModel = CotizacionProveedor::create($proveedor);
                    if ($proveedorModel && !empty($items)) {
                        foreach ($items as $item) {
                            \App\Models\CargaConsolidada\CotizacionProveedorItem::create([
                                'id_contenedor' => $proveedorModel->id_contenedor,
                                'id_cotizacion' => $proveedorModel->id_cotizacion,
                                'id_proveedor' => $proveedorModel->id,
                                'initial_price' => $item['initial_price'] ?? null,
                                'initial_qty' => $item['initial_qty'] ?? null,
                                'initial_name' => $item['initial_name'] ?? null,
                                'final_price' => $item['final_price'] ?? null,
                                'final_qty' => $item['final_qty'] ?? null,
                                'final_name' => $item['final_name'] ?? null,
                                'tipo_producto' => $item['tipo_producto'] ?? 'GENERAL',
                            ]);
                        }
                    }
                }

                $nombre = $dataToInsert['nombre'];

                // Obtener fecha de cierre del contenedor
                $contenedor = Contenedor::find($data['id_contenedor']);
                $f_cierre = $contenedor ? $contenedor->f_cierre : 'fecha no disponible';

                $message = 'Hola ' . $nombre . ' pudiste revisar la cotización enviada? 
        Te comento que cerramos nuestro consolidado este ' . $f_cierre . ' Por favor si cuentas con alguna duda me avisas y puedo llamarte para aclarar tus dudas.';

                $telefono = preg_replace('/\s+/', '', $dataToInsert['telefono']);
                $telefono = $telefono ? $telefono . '@c.us' : '';

                $data_json = [
                    'message' => $message,
                    'phoneNumberId' => $telefono,
                ];


                return [
                    'id' => $idCotizacion,
                    'status' => "success"
                ];
            }

            return false;
        } catch (Exception $e) {
            Log::error('Error en storeCotizacion: ' . $e->getMessage());
            return [
                'status' => "error",
                'message' => $e->getMessage()
            ];
        }
    }

    /**
     * @OA\Get(
     *     path="/carga-consolidada/cotizaciones/tipos-cliente",
     *     tags={"Cotización"},
     *     summary="Obtener tipos de cliente",
     *     description="Obtiene todos los tipos de cliente disponibles para cotizaciones",
     *     operationId="getTipoClienteCotizacion",
     *     security={{"bearerAuth":{}}},
     *     @OA\Response(response=200, description="Tipos de cliente obtenidos exitosamente")
     * )
     *
     * Obtiene todos los tipos de cliente
     */
    public function getTipoCliente()
    {
        return TipoCliente::all();
    }

    /**
     * @OA\Delete(
     *     path="/carga-consolidada/cotizaciones/{id}",
     *     tags={"Cotización"},
     *     summary="Eliminar cotización",
     *     description="Elimina una cotización completa y sus archivos asociados",
     *     operationId="deleteCotizacion",
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Cotización eliminada exitosamente"),
     *     @OA\Response(response=404, description="Cotización no encontrada"),
     *     @OA\Response(response=500, description="Error al eliminar cotización")
     * )
     *
     * Elimina una cotización completa
     */
    public function deleteCotizacion($id)
    {
        try {
            DB::statement('SET FOREIGN_KEY_CHECKS = 0');

            $cotizacion = Cotizacion::find($id);
            if ($cotizacion && $cotizacion->cotizacion_file_url) {
                if (file_exists($cotizacion->cotizacion_file_url)) {
                    unlink($cotizacion->cotizacion_file_url);
                }
            }

            $deleted = Cotizacion::destroy($id);

            DB::statement('SET FOREIGN_KEY_CHECKS = 1');

            if ($deleted > 0) {
                return "success";
            }
            return false;
        } catch (Exception $e) {
            DB::statement('SET FOREIGN_KEY_CHECKS = 1');
            Log::error('Error en deleteCotizacion: ' . $e->getMessage());
            return [
                'status' => "error",
                'message' => $e->getMessage()
            ];
        }
    }

    /**
     * @OA\Post(
     *     path="/carga-consolidada/cotizaciones/{id}/refresh-file",
     *     tags={"Cotización"},
     *     summary="Refrescar archivo de cotización",
     *     description="Refresca y reprocesa el archivo de cotización desde el archivo Excel existente",
     *     operationId="refreshCotizacionFile",
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Cotización refrescada exitosamente"),
     *     @OA\Response(response=404, description="Cotización no encontrada"),
     *     @OA\Response(response=500, description="Error al refrescar cotización")
     * )
     *
     * Refresca el archivo de cotización
     */
    public function refreshCotizacionFile($id)
    {
        try {
            $cotizacion = Cotizacion::find($id);
            if (!$cotizacion) {
                return [
                    'status' => "error",
                    'message' => 'No se encontró la cotización con el ID proporcionado.'
                ];
            }

            $fileUrl = $cotizacion->cotizacion_file_url;
            if (!$fileUrl) {
                return [
                    'status' => "error",
                    'message' => 'No se encontró la URL del archivo de cotización.'
                ];
            }

            Log::info('Procesando archivo: ' . $fileUrl);

            $fileContents = $this->readFileFromMultipleSources($fileUrl);
            if ($fileContents === false || $fileContents === null || strlen($fileContents) == 0) {
                Log::error('No se pudo leer el archivo de cotización desde ninguna fuente: ' . $fileUrl);
                return [
                    'status' => "error",
                    'message' => 'El archivo de cotización no existe o no se puede leer.'
                ];
            }

            $originalExtension = pathinfo($fileUrl, PATHINFO_EXTENSION);
            $tempFile = sys_get_temp_dir() . '/' . uniqid('cotizacion_', true) . '.' . $originalExtension;

            Log::info('Creando archivo temporal: ' . $tempFile);

            $bytesWritten = file_put_contents($tempFile, $fileContents);
            if ($bytesWritten === false) {
                Log::error('No se pudo crear el archivo temporal: ' . $tempFile);
                return [
                    'status' => "error",
                    'message' => 'Error al crear archivo temporal.'
                ];
            }

            if (!file_exists($tempFile) || !is_readable($tempFile)) {
                Log::error('El archivo temporal no es accesible: ' . $tempFile);
                return [
                    'status' => "error",
                    'message' => 'El archivo temporal no es accesible.'
                ];
            }

            $cotizacionFile = [
                'tmp_name' => $tempFile,
                'name' => basename($fileUrl),
                'size' => $bytesWritten,
                'type' => $this->getMimeType($originalExtension)
            ];

            DB::statement('SET FOREIGN_KEY_CHECKS = 0');

            try {
                $dataToInsert = $this->getCotizacionData($cotizacionFile);
                if (!$dataToInsert) {
                    throw new Exception('No se pudieron extraer datos del archivo de cotización');
                }

                if (isset($dataToInsert['fecha'])) {
                    unset($dataToInsert['fecha']);
                }

                $dataToInsert['updated_at'] = now();

                Log::info('Datos extraídos del archivo: ' . json_encode($dataToInsert));

                $cotizacion->update($dataToInsert);

                if (file_exists($tempFile)) {
                    unlink($tempFile);
                    Log::info('Archivo temporal eliminado: ' . $tempFile);
                }

                DB::statement('SET FOREIGN_KEY_CHECKS = 1');

                return [
                    'status' => "success",
                    'message' => 'Cotización actualizada exitosamente.'
                ];
            } catch (Exception $e) {
                if (isset($tempFile) && file_exists($tempFile)) {
                    unlink($tempFile);
                }
                DB::statement('SET FOREIGN_KEY_CHECKS = 1');
                throw $e;
            }
        } catch (Exception $e) {
            Log::error('Error en refreshCotizacionFile: ' . $e->getMessage());
            return [
                'status' => "error",
                'message' => 'Error al procesar la cotización: ' . $e->getMessage()
            ];
        }
    }

    /**
     * Obtiene cargas disponibles
     */
    public function getCargasDisponibles()
    {
        $hoy = now()->format('Y-m-d');
        return Contenedor::where('f_cierre', '>=', $hoy)
            ->orderBy('carga', 'desc')
            ->get();
    }

    /**
     * Mueve una cotización a otro contenedor
     */
    public function moveCotizacionToConsolidado($idCotizacion, $idContenedorDestino)
    {
        try {
            DB::beginTransaction();

            $cotizacion = Cotizacion::find($idCotizacion);
            if ($cotizacion) {
                $cotizacion->update([
                    'id_contenedor' => $idContenedorDestino,
                    'estado_cotizador' => 'CONFIRMADO',
                    'updated_at' => now()
                ]);
            }

            CotizacionProveedor::where('id_cotizacion', $idCotizacion)
                ->update(['id_contenedor' => $idContenedorDestino]);
            $contenedorDestino = Contenedor::find($idContenedorDestino);
            $telefono = preg_replace('/\s+/', '', (string) ($cotizacion->telefono ?? ''));
            $phone = $telefono !== '' ? $telefono . '@c.us' : '';
            $message = "Hola @nombrecliente, segun lo conversado estamos pasando su carga para el consolidado @contenedorDestino.
                Le estaré informando cualquier avance 🫡.";
            $message = str_replace('@nombrecliente', $cotizacion->nombre, $message);
            $message = str_replace('@contenedorDestino', '#' . $contenedorDestino->carga, $message);
            if ($phone !== '') {
                $this->setWhatsappFlujo('cambio_consolidado');
                $this->sendMessage(
                    $message,
                    $phone,
                    3,
                    'consolidado',
                    CoordinacionWhatsappPayload::generalCliente($phone, $message, $message)
                );
            }
            DB::commit();
            return true;
        } catch (Exception $e) {
            DB::rollBack();
            Log::error('Error en moveCotizacionToConsolidado: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Lee archivo desde múltiples fuentes
     */
    private function readFileFromMultipleSources($fileUrl)
    {
        Log::error('Intentando leer archivo: ' . $fileUrl);

        // 1. Ruta absoluta
        if (file_exists($fileUrl)) {
            Log::error('Leyendo archivo desde ruta absoluta: ' . $fileUrl);
            $content = file_get_contents($fileUrl);
            if ($content !== false) {
                Log::error('Archivo leído exitosamente, tamaño: ' . strlen($content) . ' bytes');
                return $content;
            }
        }

        // 2. Ruta local
        $localPath = base_path() . '/' . ltrim($fileUrl, '/');
        if (file_exists($localPath)) {
            Log::error('Leyendo archivo desde ruta local: ' . $localPath);
            $content = file_get_contents($localPath);
            if ($content !== false) {
                Log::error('Archivo leído exitosamente, tamaño: ' . strlen($content) . ' bytes');
                return $content;
            }
        }

        $relative = $this->objectStorage()->normalizeRelativePath($fileUrl);
        if ($relative && $this->objectStorage()->exists($relative)) {
            $local = $this->storageLocalPath($relative);
            Log::error('Leyendo archivo desde object storage: ' . $local);
            $content = file_get_contents($local);
            if ($content !== false) {
                Log::error('Archivo leído exitosamente, tamaño: ' . strlen($content) . ' bytes');
                return $content;
            }
        }

        // 4. URL remota
        if (filter_var($fileUrl, FILTER_VALIDATE_URL)) {
            Log::error('Intentando leer archivo remoto: ' . $fileUrl);

            $context = stream_context_create([
                'http' => [
                    'timeout' => 60,
                    'method' => 'GET',
                    'header' => [
                        'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
                        'Accept: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,application/vnd.ms-excel,*/*',
                        'Accept-Language: es-ES,es;q=0.9,en;q=0.8',
                        'Cache-Control: no-cache'
                    ],
                    'follow_location' => true,
                    'max_redirects' => 5
                ],
                'ssl' => [
                    'verify_peer' => false,
                    'verify_peer_name' => false
                ]
            ]);

            $content = @file_get_contents($fileUrl, false, $context);
            if ($content !== false && strlen($content) > 0) {
                Log::error('Archivo remoto leído exitosamente, tamaño: ' . strlen($content) . ' bytes');
                return $content;
            }

            // Fallback con cURL
            if (function_exists('curl_init')) {
                Log::error('Intentando con cURL...');
                $ch = curl_init();
                curl_setopt($ch, CURLOPT_URL, $fileUrl);
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
                curl_setopt($ch, CURLOPT_TIMEOUT, 60);
                curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36');
                curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
                curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
                curl_setopt($ch, CURLOPT_HTTPHEADER, [
                    'Accept: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,application/vnd.ms-excel,*/*',
                    'Accept-Language: es-ES,es;q=0.9,en;q=0.8',
                    'Cache-Control: no-cache'
                ]);

                $content = curl_exec($ch);
                $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $error = curl_error($ch);
                curl_close($ch);

                if ($content !== false && $httpCode == 200 && strlen($content) > 0) {
                    Log::error('Archivo remoto leído exitosamente con cURL, tamaño: ' . strlen($content) . ' bytes');
                    return $content;
                } else {
                    Log::error('Error cURL: ' . $error . ', HTTP Code: ' . $httpCode);
                }
            }
        }

        Log::error('No se pudo encontrar el archivo en ninguna ubicación: ' . $fileUrl);
        return false;
    }

    /**
     * Obtiene el tipo MIME basado en la extensión
     */
    private function getMimeType($extension)
    {
        $mimeTypes = [
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'xlsm' => 'application/vnd.ms-excel.sheet.macroEnabled.12',
            'xls' => 'application/vnd.ms-excel',
            'csv' => 'text/csv'
        ];

        return isset($mimeTypes[strtolower($extension)]) ? $mimeTypes[strtolower($extension)] : 'application/octet-stream';
    }

    /**
     * Sube un nuevo archivo de cotización
     */
    public function uploadCotizacionFile($id, $file)
    {
        try {
            $cotizacion = Cotizacion::find($id);
            if (!$cotizacion) {
                return false;
            }

            try {
                // Eliminar archivo antiguo si existe
                $oldFileUrl = $cotizacion->cotizacion_file_url;
                if ($oldFileUrl) {
                    // Convertir la URL pública a ruta de storage
                    $oldStoragePath = str_replace('/storage/', 'public/', parse_url($oldFileUrl, PHP_URL_PATH));
                    Storage::delete($oldStoragePath);
                }

                // Subir nuevo archivo
                $fileName = time() . '_' . $file['name'];
                $fileUrl = Storage::putFileAs('public/agentecompra', $file['tmp_name'], $fileName);

                if (!$fileUrl) {
                    Log::error('Error al subir el nuevo archivo');
                    return false;
                }

                // Convertir a URL pública
                $fileUrl = Storage::url($fileUrl);
                // Convertir a ruta con CORS habilitado
                $fileUrl = route('storage.file', ['path' => str_replace('public/', '', $fileUrl)]);
                Log::info('Nuevo archivo subido exitosamente:', ['url' => $fileUrl]);
            } catch (\Exception $e) {
                Log::error('Error al procesar el archivo: ' . $e->getMessage());
                return false;
            }

            $dataToInsert = $this->getCotizacionData($file);
            $dataToInsert['cotizacion_file_url'] = $fileUrl;
            $dataToInsert['updated_at'] = now();

            // Verificar si existe fecha en la BD
            if ($cotizacion->fecha) {
                unset($dataToInsert['fecha']);
            }

            DB::statement('SET FOREIGN_KEY_CHECKS = 0');

            $cotizacion->update($dataToInsert);

            if ($cotizacion->wasChanged()) {
                $dataToInsert['id_cotizacion'] = $id;
                $dataToInsert['id_contenedor'] = $cotizacion->id_contenedor;

                // Obtener proveedores existentes
                $existingProviders = CotizacionProveedor::where('id_cotizacion', $id)->whereNotNull('code_supplier')
                    ->pluck('code_supplier')
                    ->toArray();
                //delete existing providers with code_supplier null
                CotizacionProveedor::where('id_cotizacion', $id)->whereNull('code_supplier')->delete();
                $dataEmbarque = $this->getEmbarqueDataModified($file, $dataToInsert);
                $newProviders = array_column($dataEmbarque, 'code_supplier');

                // Actualizar proveedores existentes
                foreach ($existingProviders as $code) {
                    if (in_array($code, $newProviders)) {
                        $key = array_search($code, $newProviders);
                        $dataToUpdate = $dataEmbarque[$key];
                        $items = isset($dataToUpdate['items']) ? $dataToUpdate['items'] : [];
                        if (isset($dataToUpdate['items'])) {
                            unset($dataToUpdate['items']);
                        }
                        
                        // Actualizar proveedor (mantener lógica original)
                        CotizacionProveedor::where('code_supplier', $code)
                            ->where('id_cotizacion', $id)
                            ->update($dataToUpdate);
                        
                        // Obtener el proveedor actualizado para manejar items
                        $proveedor = CotizacionProveedor::where('code_supplier', $code)
                            ->where('id_cotizacion', $id)
                            ->first();
                        
                        // Manejar items del proveedor actualizado
                        if ($proveedor) {
                            // Eliminar items antiguos del proveedor
                            \App\Models\CargaConsolidada\CotizacionProveedorItem::where('id_proveedor', $proveedor->id)->delete();
                            
                            // Insertar nuevos items
                            if (!empty($items)) {
                                foreach ($items as $item) {
                                    \App\Models\CargaConsolidada\CotizacionProveedorItem::create([
                                        'id_contenedor' => $proveedor->id_contenedor,
                                        'id_cotizacion' => $proveedor->id_cotizacion,
                                        'id_proveedor' => $proveedor->id,
                                        'initial_price' => $item['initial_price'] ?? null,
                                        'initial_qty' => $item['initial_qty'] ?? null,
                                        'initial_name' => $item['initial_name'] ?? null,
                                        'final_price' => $item['final_price'] ?? null,
                                        'final_qty' => $item['final_qty'] ?? null,
                                        'final_name' => $item['final_name'] ?? null,
                                        'tipo_producto' => $item['tipo_producto'] ?? 'GENERAL',
                                    ]);
                                }
                            }
                        }
                    } else {
                        // Eliminar proveedor y sus items
                        $proveedorToDelete = CotizacionProveedor::where('code_supplier', $code)
                            ->where('id_cotizacion', $id)
                            ->first();
                        
                        if ($proveedorToDelete) {
                            \App\Models\CargaConsolidada\CotizacionProveedorItem::where('id_proveedor', $proveedorToDelete->id)->delete();
                            $proveedorToDelete->delete();
                        }
                    }
                }

                // Insertar nuevos proveedores
                foreach ($dataEmbarque as $data) {
                    if (!in_array($data['code_supplier'], $existingProviders)) {
                        $items = isset($data['items']) ? $data['items'] : [];
                        if (isset($data['items'])) {
                            unset($data['items']);
                        }
                        
                        Log::info('Insertando nuevo proveedor: ' . json_encode($data));
                        $provModel = CotizacionProveedor::create($data);
                        
                        // Insertar items del nuevo proveedor
                        if ($provModel && !empty($items)) {
                            foreach ($items as $item) {
                                \App\Models\CargaConsolidada\CotizacionProveedorItem::create([
                                    'id_contenedor' => $provModel->id_contenedor,
                                    'id_cotizacion' => $provModel->id_cotizacion,
                                    'id_proveedor' => $provModel->id,
                                    'initial_price' => $item['initial_price'] ?? null,
                                    'initial_qty' => $item['initial_qty'] ?? null,
                                    'initial_name' => $item['initial_name'] ?? null,
                                    'final_price' => $item['final_price'] ?? null,
                                    'final_qty' => $item['final_qty'] ?? null,
                                    'final_name' => $item['final_name'] ?? null,
                                    'tipo_producto' => $item['tipo_producto'] ?? 'GENERAL',
                                ]);
                            }
                        }
                    }
                }

                DB::statement('SET FOREIGN_KEY_CHECKS = 1');
                return "success";
            }

            DB::statement('SET FOREIGN_KEY_CHECKS = 1');
            return false;
        } catch (Exception $e) {
            Log::error('Error en uploadCotizacionFile: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * @OA\Post(
     *     path="/carga-consolidada/cotizaciones/{id}/update-file",
     *     tags={"Cotización"},
     *     summary="Actualizar archivo de cotización",
     *     description="Sube y actualiza el archivo Excel de una cotización existente",
     *     operationId="updateCotizacionFile",
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\MediaType(
     *             mediaType="multipart/form-data",
     *             @OA\Schema(
     *                 @OA\Property(property="cotizacion", type="string", format="binary", description="Archivo Excel de cotización")
     *             )
     *         )
     *     ),
     *     @OA\Response(response=200, description="Archivo actualizado exitosamente"),
     *     @OA\Response(response=400, description="Archivo no proporcionado"),
     *     @OA\Response(response=404, description="Cotización no encontrada"),
     *     @OA\Response(response=500, description="Error al actualizar archivo")
     * )
     *
     * Actualiza el archivo de una cotización existente
     * @param Request $request
     * @param int $id ID de la cotización
     * @return \Illuminate\Http\JsonResponse
     */
    public function updateCotizacionFile(Request $request, $id)
    {
        try {
            // Validar que la cotización existe
            $cotizacion = Cotizacion::find($id);
            if (!$cotizacion) {
                return response()->json([
                    'status' => 'error',
                    'success' => false,
                    'message' => 'Cotización no encontrada'
                ], 404);
            }

            // Validar el archivo
            if (!$request->hasFile('cotizacion')) {
                return response()->json([
                    'status' => 'error',
                    'success' => false,
                    'message' => 'No se ha proporcionado ningún archivo'
                ], 400);
            }

            $file = $request->file('cotizacion');

            // Preparar el archivo para el método uploadCotizacionFile
            $fileData = [
                'name' => $file->getClientOriginalName(),
                'type' => $file->getMimeType(),
                'tmp_name' => $file->getPathname(),
                'error' => 0,
                'size' => $file->getSize()
            ];

            // Intentar actualizar el archivo
            $result = $this->uploadCotizacionFile($id, $fileData);

            if ($result === "success") {
                return response()->json([
                    'status' => 'success',
                    'success' => true,
                    'message' => 'Archivo actualizado correctamente'
                ]);
            }

            return response()->json([
                'status' => 'error',
                'success' => false,
                'message' => 'Error al actualizar el archivo'
            ], 500);
        } catch (\Exception $e) {
            Log::error('Error al actualizar archivo de cotización: ' . $e->getMessage());
            return response()->json([
                'status' => 'error',
                'success' => false,
                'message' => 'Error al procesar la solicitud: ' . $e->getMessage()
            ], 500);
        }
    }

    public function updateCotizacion($data, $cotizacion)
    {
        try {
            $cotizacionModel = Cotizacion::find($data['id']);
            if (!$cotizacionModel) {
                return false;
            }

            $oldFileUrl = $cotizacionModel->cotizacion_file_url;
            if ($oldFileUrl && file_exists($oldFileUrl)) {
                unlink($oldFileUrl);
            }

            $fileUrl = $this->uploadSingleFile([
                "name" => $cotizacion['name'],
                "type" => $cotizacion['type'],
                "tmp_name" => $cotizacion['tmp_name'],
                "error" => $cotizacion['error'],
                "size" => $cotizacion['size']
            ], 'assets/images/agentecompra/');

            $data['cotizacion_file_url'] = $fileUrl;

            $updated = $cotizacionModel->update($data);
            return $updated ? "success" : false;
        } catch (Exception $e) {
            Log::error('Error en updateCotizacion: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * @OA\Put(
     *     path="/carga-consolidada/cotizaciones/{id}/estado",
     *     tags={"Cotización"},
     *     summary="Actualizar estado de cotización",
     *     description="Actualiza el estado de una cotización (CONTACTADO, INTERESADO, CONFIRMADO, etc.)",
     *     operationId="updateEstadoCotizacion",
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             required={"estado"},
     *             @OA\Property(property="estado", type="string", example="CONFIRMADO", description="Estado de la cotización")
     *         )
     *     ),
     *     @OA\Response(response=200, description="Estado actualizado exitosamente"),
     *     @OA\Response(response=400, description="No se puede cambiar estado - proveedores sin productos"),
     *     @OA\Response(response=500, description="Error al actualizar estado")
     * )
     *
     * Actualiza el estado de una cotización
     */
    public function updateEstadoCotizacion($id, Request $request)
    {
        try {
            $estado = $request->estado;
            Log::info('estado: ' . $estado);
            Log::info('id: ' . $id);
            // Verificar si hay proveedores sin productos
            $proveedoresConProductos = CotizacionProveedor::where('id_cotizacion', $id)
                ->whereNotNull('products')
                ->where('products', '!=', '')
                ->count();

            $proveedoresSinProductos = CotizacionProveedor::where('id_cotizacion', $id)
                ->where(function ($query) {
                    $query->whereNull('products')
                        ->orWhere('products', '');
                })->count();




            if ($proveedoresSinProductos > 0 && $estado == 'CONFIRMADO') {
                return response()->json([
                    'status' => 'error',
                    'success' => false,
                    'message' => 'No se puede cambiar el estado a CONFIRMADO hasta que todos los proveedores tengan productos'
                ], 400);
            }

            $cotizacion = Cotizacion::findOrFail($id);
            $cotizacion->update([
                'estado_cotizador' => $estado,

            ]);
            if ($estado == 'INTERESADO') {
                // Obtener datos necesarios
                $contenedor = $cotizacion->contenedor;

                // Preparar mensaje WhatsApp
                $message = "Hola {$cotizacion->nombre}, sabemos que está interesad@ en el consolidado #{$contenedor->carga}, " .
                    "y no queremos que te quedes sin espacio, deseas confirmar tu participación? \n\n";

                $telefono = preg_replace('/\s+/', '', $cotizacion->telefono);
                $telefono = $telefono ? $telefono . '@c.us' : '';

                // Crear entrada en la tabla de crons
                DB::table('contenedor_consolidado_cotizacion_crons')->insert([
                    'id_contenedor' => $contenedor->id,
                    'id_cotizacion' => $id,
                    'created_at' => now(),
                    'data_json' => json_encode([
                        'message' => $message,
                        'phoneNumberId' => $telefono,
                    ]),
                    'execution_at' => now()->addMinutes(config('app.default_hours_interesado', 60)),
                    'time_between' => config('app.default_hours_interesado', 60),
                    'status' => 'PENDING',
                ]);
            }

            if (
                $estado == 'CONFIRMADO'  
                
            ) {


                $message = "El cliente {$cotizacion->nombre} ha pasado a confirmado, por favor contactar.";
                try {
                    $usuarioActual = Auth::user();
                    \App\Events\CotizacionStatusUpdated::dispatch($cotizacion, $estado, $message, $usuarioActual);
                } catch (\Exception $e) {
                    Log::error('Error en updateEstadoCotizacion: Pusher error: ' . $e->getMessage());
                }

                $this->crearNotificacionCotizacionConfirmada($cotizacion);

                // Generar código de contrato automáticamente
                try {
                    $lastCotizacion = Cotizacion::where('cod_contract', 'like', 'PRO%')
                        ->where('uuid', '!=', $cotizacion->uuid)
                        ->orderBy('id', 'desc')
                        ->first();
                    
                    $lastSequentialNumber = 0;
                    if ($lastCotizacion && preg_match('/(\d{4})$/', $lastCotizacion->cod_contract, $matches)) {
                        $lastSequentialNumber = intval($matches[1]);
                    }
                    
                    $newSequentialNumber = $lastSequentialNumber + 1;
                    $newCotizacionCode = 'PRO' . date('m') . date('y') . str_pad($newSequentialNumber, 4, '0', STR_PAD_LEFT);
                    $cotizacion->update(['cod_contract' => $newCotizacionCode]);
                    Log::info('Código de contrato generado: ' . $newCotizacionCode . ' para cotización ' . $cotizacion->id);
                } catch (\Exception $ex) {
                    Log::warning('Error generando código de contrato para cotización ' . $cotizacion->id . ': ' . $ex->getMessage());
                }

                //if current env not is production, send message to whatsapp
                /*
                $wspMessage = "Hola {$cotizacion->nombre} gracias por formar parte de nuestra comunidad de importadores; antes de derivarte con el equipo de Coordinaciones por favor recuerda lo siguiente:\n\n" .
                    "1. Envío el contrato para formalizar el servicio de importación. Tiene dos (2) días hábiles para enviar observaciones. De no recibirlas, daremos el contrato por aceptado.\n" .
                    "2. Si el producto tiene marca, logo y/o contiene una imagen de una marca o personaje conocido o patentado en INDECOPI no se podrá transportar.\n" .
                    "3. Igualmente si el producto tiene alguna restricción de importación (Como juguetes, llantas, productos con conexión a Internet, etc.) se necesita gestionar el permiso con anticipación.\n" .
                    "4. Recuerda que las tarifas que te brindé son válidas solo para esta importación.\n" .
                    "5. Te recuerdo que en el escenario en el que llegue menor y/o mayor carga a lo cotizado, existirá un ajuste en el precio final.\n" .
                    "6. Al mismo tiempo si deseas una nueva importación, no dudes en comunicarte conmigo.";
                */

                try {
                    $contenedor = isset($cotizacion->contenedor) ? $cotizacion->contenedor : Contenedor::find($cotizacion->id_contenedor);
                    $carga = $contenedor ? $contenedor->carga : '';

                    $viewData = [
                        'fecha' => date('d-m-Y'),
                        'cliente_nombre' => $cotizacion->nombre,
                        'cliente_documento' => $cotizacion->documento,
                        'cliente_domicilio' => $cotizacion->direccion ?? null,
                        'carga' => $carga,
                        'logo_contrato_url' => BrandLogoPaths::contrato(),
                        'cod_contract' => $cotizacion->cod_contract,
                        'cod_contract_calculator' => optional($cotizacion->calculadoraImportacion)->cod_cotizacion,
                    ];

                    $contractHtml = view('contracts.contrato', $viewData)->render();

                    if (function_exists('set_time_limit')) {
                        @set_time_limit(120);
                    }
                    ini_set('memory_limit', '512M');

                    $options = new Options();
                    $options->set('isHtml5ParserEnabled', true);
                    $options->set('defaultFont', 'DejaVu Sans');

                    $dompdf = new Dompdf($options);
                    $dompdf->loadHtml($contractHtml);
                    $dompdf->setPaper('A4', 'portrait');

                    Log::info('Iniciando renderizado PDF para cotizacion ' . $cotizacion->id);
                    $start = microtime(true);
                    $dompdf->render();
                    $duration = microtime(true) - $start;
                    Log::info('Renderizado PDF completado en ' . round($duration, 2) . 's para cotizacion ' . $cotizacion->id);

                    $pdfContent = $dompdf->output();

                    try {
                        $oldContract = $cotizacion->cotizacion_contrato_url ?? null;
                        if ($oldContract) {
                            $oldPath = parse_url($oldContract, PHP_URL_PATH) ?: $oldContract;
                            $oldPath = preg_replace('#^/storage/#', '', $oldPath);
                            $oldPath = ltrim($oldPath, '/');
                            if (!empty($oldPath) && $this->objectStorage()->exists($oldPath)) {
                                $this->objectStorage()->delete($oldPath);
                            }
                        }
                    } catch (Exception $e) {
                        Log::warning('Error eliminando contrato anterior: ' . $e->getMessage());
                    }

                    $safeName = preg_replace('/[^A-Za-z0-9_\-]/', '_', $cotizacion->nombre);
                    $filename = 'contrato_cotizacion_' . $cotizacion->id . '_' . time() . '_' . $safeName . '.pdf';
                    $storageRelative = 'contratos/' . $filename;

                    $cdnDbPath = $this->storagePutContentsForCdn($storageRelative, $pdfContent);

                    try {
                        $cotizacion->update(['cotizacion_contrato_url' => $cdnDbPath]);
                        Log::info('Contrato guardado en storage', [
                            'upload_path' => $storageRelative,
                            'cdn_db_path' => $cdnDbPath,
                        ]);
                    } catch (Exception $e) {
                        Log::error('No se pudo actualizar cotizacion_contrato_url: ' . $e->getMessage());
                    }
                } catch (\Throwable $ex) {
                    Log::error('Excepción al generar/enviar PDF por WhatsApp: ' . $ex->getMessage(), [
                        'cotizacion_id' => $cotizacion->id,
                        'file' => $ex->getFile(),
                        'line' => $ex->getLine(),
                        'trace' => $ex->getTraceAsString(),
                    ]);
                    return response()->json([
                        'status' => 'error',
                        'success' => false,
                        'message' => 'Estado CONFIRMADO, pero falló la generación del contrato: ' . $ex->getMessage(),
                    ], 500);
                }
            }

            return response()->json([
                'status' => 'success',
                'success' => true,
                'message' => 'Estado actualizado correctamente'
            ]);
        } catch (Exception $e) {
            Log::error('Error en updateEstadoCotizacion: ' . $e->getMessage());
            return response()->json([
                'status' => 'error',
                'success' => false,
                'message' => 'Error al actualizar el estado de la cotización'
            ], 500);
        }
    }

    /**
     * Actualiza el origen de marketing de una cotización (perfil Jefe Marketing).
     */
    public function updateOrigenMarketing($id, Request $request)
    {
        try {
            $allowed = [
                'Facebook',
                'Instagram',
                'Tiktok',
                'Landing CC',
                'Landing CI',
                'Pagina web CC',
                'Pagina web CI',
            ];

            $origen = $request->input('origen_marketing');
            if ($origen === '' || $origen === null) {
                $origen = null;
            } elseif (!in_array($origen, $allowed, true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Origen de marketing inválido',
                ], 422);
            }

            $cotizacion = Cotizacion::findOrFail($id);
            $cotizacion->update([
                'origen_marketing' => $origen,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Origen de marketing actualizado correctamente',
                'data' => [
                    'id' => $cotizacion->id,
                    'origen_marketing' => $cotizacion->origen_marketing,
                ],
            ]);
        } catch (\Exception $e) {
            Log::error('Error en updateOrigenMarketing: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al actualizar el origen de marketing',
            ], 500);
        }
    }

    /**
     * Actualiza el estado general
     */
    public function updateEstado($id, $estado)
    {
        try {
            $user = Auth::user();
            $contenedor = Contenedor::find($id);

            if (!$contenedor) {
                return false;
            }

            if (in_array($user->No_Grupo, ['roleContenedorAlmacen'])) {
                $contenedor->update(['estado_china' => $estado]);
            } else {
                $contenedor->update(['estado' => $estado]);
            }

            return "success";
        } catch (Exception $e) {
            Log::error('Error en updateEstado: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Actualiza el estado de documentación
     */
    public function updateEstadoDocumentacion($id, $estado)
    {
        try {
            $contenedor = Contenedor::find($id);
            if ($contenedor) {
                $updated = $contenedor->update(['estado_documentacion' => $estado]);
                return $updated ? "success" : false;
            }
            return false;
        } catch (Exception $e) {
            Log::error('Error en updateEstadoDocumentacion: ' . $e->getMessage());
            return false;
        }
    }



    /**
     * Obtiene datos de embarque (placeholder - implementar según necesidades)
     */
    private function getEmbarqueData($file, $data)
    {
        try {
            if (!file_exists($file['tmp_name'])) {
                Log::error('Archivo no encontrado en getEmbarqueData: ' . $file['tmp_name']);
                return [];
            }

            $objPHPExcel = IOFactory::load($file['tmp_name']);
            $rowProveedores = 4;
            $nameCliente = $objPHPExcel->getSheet(0)->getCell('B8')->getValue();
            $sheet2 = $objPHPExcel->getSheet(1);
            $columnStart = "C";
            $columnTotales = "";

            // Convertir array a objeto si es necesario
            if (is_array($data)) {
                $data = (object)$data;
            }

            $idContenedor = $data->id_contenedor;

            // Obtener campo carga de la tabla contenedor
            $contenedor = DB::table('carga_consolidada_contenedor')
                ->select('carga')
                ->where('id', $idContenedor)
                ->first();

            if (!$contenedor) {
                Log::error('Contenedor no encontrado con ID: ' . $idContenedor);
                return [];
            }

            $carga = $contenedor->carga;

            // Completar a 2 dígitos si se puede convertir a número, sino usar últimos 2 caracteres
            $count = is_numeric($carga) ? str_pad($carga, 2, "0", STR_PAD_LEFT) : substr($carga, -2);
            $stop = false;

            // Buscar la columna "TOTALES"
            while (!$stop) {
                $cell = $sheet2->getCell($columnStart . "3")->getValue();
                if (strtoupper(trim($cell)) == "TOTALES") {
                    $columnTotales = $columnStart;
                    $stop = true;
                } else {
                    $columnStart = $this->incrementColumn($columnStart);
                }
            }

            $rowCajasProveedor = 5;
            $rowPesoProveedor = 6;
            $rowVolProveedor = 8;

            // Iterar desde C hasta $columnTotales y obtener valores de las filas 5,6,8
            $columnStart = "C"; // Columna inicial
            $stop = false;
            $provider = 1;
            $currentRange = null;
            $processedRanges = []; // Almacena los rangos procesados
            $proveedores = []; // Lista de proveedores

            while (!$stop) {
                // Verifica si la columna actual es la última
                if ($columnStart == $columnTotales) {
                    $stop = true;
                } else {
                    // Obtiene el rango combinado de la celda actual
                    $cell = $sheet2->getCell($columnStart . $rowProveedores);
                    $currentRange = $cell->getMergeRange();

                    // Si el rango ya fue procesado, pasa a la siguiente columna
                    if ($currentRange && in_array($currentRange, $processedRanges)) {
                        $columnStart = $this->incrementColumn($columnStart);
                        continue;
                    }

                    // Agrega el rango actual a los rangos procesados
                    if ($currentRange) {
                        $processedRanges[] = $currentRange;
                    }

                    // Genera el código del proveedor usando tu función
                    $codeSupplier = $this->sanitizeCodeSupplier(
                        $this->generateCodeSupplier($nameCliente, $carga, $count, $provider)
                    );
                    // Obtener valores de las celdas
                    $qtyBox = $sheet2->getCell($columnStart . $rowCajasProveedor)->getValue();
                    $peso = $sheet2->getCell($columnStart . $rowPesoProveedor)->getValue();
                    $cbmTotal = $sheet2->getCell($columnStart . $rowVolProveedor)->getValue();

                    // Extraer items dentro del rango del proveedor (filas fijas 11,15,17)
                    $items = [];
                    $rowName = 11; // nombre
                    $rowPrice = 15; // initial_price
                    $rowQty = 17; // initial_qty

                    // Determinar columnas del rango (ej: "C4:F4" => C..F)
                    $startCol = $columnStart;
                    $endCol = $columnStart;
                    if ($currentRange) {
                        $parts = explode(':', $currentRange);
                        if (count($parts) === 2) {
                            // Extraer letras de columna ignorando números de fila
                            $startCol = preg_replace('/\d+/', '', $parts[0]);
                            $endCol = preg_replace('/\d+/', '', $parts[1]);
                        }
                    }

                    // Iterar columnas del rango del proveedor
                    $col = $startCol;
                    while (true) {
                        $nameVal = $this->getDataCell($sheet2, $col . $rowName);
                        $priceVal = $this->getDataCell($sheet2, $col . $rowPrice);
                        $qtyVal = $this->getDataCell($sheet2, $col . $rowQty);

                        $nameVal = is_null($nameVal) ? '' : trim((string) $nameVal);
                        $priceNum = is_numeric($priceVal) ? (float)$priceVal : 0;
                        $qtyNum = is_numeric($qtyVal) ? (int)$qtyVal : 0;

                        if ($nameVal !== '' || $priceNum > 0 || $qtyNum > 0) {
                            $items[] = [
                                'initial_name' => $nameVal,
                                'initial_price' => $priceNum,
                                'initial_qty' => $qtyNum,
                                'final_name' => null,
                                'final_price' => null,
                                'final_qty' => null,
                                'tipo_producto' => 'GENERAL',
                            ];
                        }

                        if ($col === $endCol) {
                            break;
                        }
                        $col = $this->incrementColumn($col);
                    }

                    // Solo agregar proveedor si tiene datos válidos
                    if ($qtyBox > 0 || $peso > 0 || $cbmTotal > 0) {
                        $maxcbm = max((float) ($cbmTotal ?? 0), ((float) ($peso ?? 0) / 1000));
                        // Agrega los datos del proveedor con items
                        $proveedores[] = [
                            'qty_box' => $qtyBox ?? 0,
                            'peso' => $peso ?? 0,
                            'cbm_total' => $cbmTotal ?? 0,
                            'maxcbm' => $maxcbm,
                            'id_cotizacion' => $data->id_cotizacion,
                            'code_supplier' => $this->sanitizeCodeSupplier($codeSupplier),
                            'id_contenedor' => $data->id_contenedor,
                            'supplier' => '', // Campo adicional si es necesario
                            'products' => '', // Campo adicional si es necesario
                            'volumen_doc' => 0,
                            'valor_doc' => 0,
                            'factura_comercial' => '',
                            'excel_confirmacion' => '',
                            'packing_list' => '',
                            'supplier_phone' => '',
                            'estados_proveedor' => 'WAIT',
                            'estado_china' => 'PENDIENTE',
                            'qty_box_china' => 0,
                            'cbm_total_china' => 0,
                            'arrive_date_china' => null,
                            'send_rotulado_status' => 'PENDING',
                            'items' => $items,
                            'created_at' => now(),
                            'updated_at' => now()
                        ];
                    }

                    // Incrementa la columna y el contador del proveedor
                    $columnStart = $this->incrementColumn($columnStart);
                    $provider++;
                }
            }

            Log::info('Proveedores extraídos: ' . count($proveedores));
            return $this->aplicarCbmFacturable($proveedores);
        } catch (\Exception $e) {
            Log::error('Error en getEmbarqueData: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Obtiene datos de embarque modificados (placeholder - implementar según necesidades)
     */
    private function getEmbarqueDataModified($file, $data)
    {
        try {
            if (!file_exists($file['tmp_name'])) {
                Log::error('Archivo no encontrado en getEmbarqueDataModified: ' . $file['tmp_name']);
                return [];
            }

            $objPHPExcel = IOFactory::load($file['tmp_name']);
            $rowProveedores = 4;
            $nameCliente = $objPHPExcel->getSheet(0)->getCell('B8')->getValue();
            $sheet2 = $objPHPExcel->getSheet(1);
            $columnStart = "C";
            $columnTotales = "";

            // Convertir array a objeto si es necesario
            if (is_array($data)) {
                $data = (object)$data;
            }

            $idContenedor = $data->id_contenedor;

            // Obtener campo carga de la tabla contenedor
            $contenedor = DB::table('carga_consolidada_contenedor')
                ->select('carga')
                ->where('id', $idContenedor)
                ->first();

            if (!$contenedor) {
                Log::error('Contenedor no encontrado con ID: ' . $idContenedor);
                return [];
            }

            $carga = $contenedor->carga;

            // Completar a 2 dígitos si se puede convertir a número, sino usar últimos 2 caracteres
            $count = is_numeric($carga) ? str_pad($carga, 2, "0", STR_PAD_LEFT) : substr($carga, -2);
            $stop = false;

            // Buscar la columna "TOTALES"
            while (!$stop) {
                $cell = $sheet2->getCell($columnStart . "3")->getValue();
                if (strtoupper(trim($cell)) == "TOTALES") {
                    $columnTotales = $columnStart;
                    $stop = true;
                } else {
                    $columnStart = $this->incrementColumn($columnStart);
                }
            }

            $rowCodeSupplier = 3;
            $rowCajasProveedor = 5;
            $rowPesoProveedor = 6;
            $rowVolProveedor = 8;

            // Iterar desde C hasta $columnTotales y obtener valores de las filas 5,6,8
            $columnStart = "C"; // Columna inicial
            $stop = false;
            $provider = 1;
            $currentRange = null;
            $processedRanges = []; // Almacena los rangos procesados
            $proveedores = []; // Lista de proveedores
            $existingCodeIndices = []; // Sufijos N de códigos {base}-N ya presentes en el Excel

            /** @var \App\Services\CalculadoraImportacionService $calcImportSvc */
            $calcImportSvc = app(\App\Services\CalculadoraImportacionService::class);
            $codeBaseForIndices = $calcImportSvc->codeSupplierBasePrefix(trim((string) $nameCliente), $carga);
            $codeBasePattern = $codeBaseForIndices !== ''
                ? '/^' . preg_quote($codeBaseForIndices, '/') . '-(\d+)$/'
                : null;

            // Primera pasada: índices existentes solo si el código coincide con la base actual (JUPE5-7, no otro prefijo)
            $tempColumnStart = "C";
            $tempProcessedRanges = [];
            while ($tempColumnStart != $columnTotales) {
                $tempCell = $sheet2->getCell($tempColumnStart . $rowProveedores);
                $tempRange = $tempCell->getMergeRange();
                if ($tempRange && in_array($tempRange, $tempProcessedRanges)) {
                    $tempColumnStart = $this->incrementColumn($tempColumnStart);
                    continue;
                }
                if ($tempRange) {
                    $tempProcessedRanges[] = $tempRange;
                }
                $tempCode = $this->getDataCell($sheet2, $tempColumnStart . $rowCodeSupplier);
                if ($tempCode && $codeBasePattern && preg_match($codeBasePattern, trim((string) $tempCode), $matches)) {
                    $existingCodeIndices[] = (int) $matches[1];
                }
                $tempColumnStart = $this->incrementColumn($tempColumnStart);
            }
            $nextAvailableIndex = empty($existingCodeIndices) ? 1 : max($existingCodeIndices) + 1;

            while (!$stop) {
                // Verifica si la columna actual es la última
                if ($columnStart == $columnTotales) {
                    $stop = true;
                } else {
                    // Obtiene el rango combinado de la celda actual
                    $cell = $sheet2->getCell($columnStart . $rowProveedores);
                    $currentRange = $cell->getMergeRange();

                    // Si el rango ya fue procesado, pasa a la siguiente columna
                    if ($currentRange && in_array($currentRange, $processedRanges)) {
                        $columnStart = $this->incrementColumn($columnStart);
                        continue;
                    }

                    // Agrega el rango actual a los rangos procesados
                    if ($currentRange) {
                        $processedRanges[] = $currentRange;
                    }

                    $codeSupplier = $this->sanitizeCodeSupplier((string) $this->getDataCell($sheet2, $columnStart . $rowCodeSupplier));
                    $qtyBox = $this->getDataCell($sheet2, $columnStart . $rowCajasProveedor);
                    $peso = $this->getDataCell($sheet2, $columnStart . $rowPesoProveedor);
                    $cbmTotal = $this->getDataCell($sheet2, $columnStart . $rowVolProveedor);
                    if ($codeSupplier === null || trim((string) $codeSupplier) === '') {
                        // Usar el siguiente índice disponible en lugar del índice del bucle
                        $codeSupplier = $this->sanitizeCodeSupplier(
                            $this->generateCodeSupplier($nameCliente, $carga, $count, $nextAvailableIndex)
                        );
                        $nextAvailableIndex++;
                    }

                    // Extraer items dentro del rango del proveedor (filas fijas 11,15,17)
                    $items = [];
                    $rowName = 11; // nombre
                    $rowPrice = 15; // initial_price
                    $rowQty = 17; // initial_qty

                    // Determinar columnas del rango (ej: "C4:F4" => C..F)
                    $startCol = $columnStart;
                    $endCol = $columnStart;
                    if ($currentRange) {
                        $parts = explode(':', $currentRange);
                        if (count($parts) === 2) {
                            // Extraer letras de columna ignorando números de fila
                            $startCol = preg_replace('/\d+/', '', $parts[0]);
                            $endCol = preg_replace('/\d+/', '', $parts[1]);
                        }
                    }

                    // Iterar columnas del rango del proveedor
                    $col = $startCol;
                    while (true) {
                        $nameVal = $this->getDataCell($sheet2, $col . $rowName);
                        $priceVal = $this->getDataCell($sheet2, $col . $rowPrice);
                        $qtyVal = $this->getDataCell($sheet2, $col . $rowQty);

                        $nameVal = is_null($nameVal) ? '' : trim((string) $nameVal);
                        $priceNum = is_numeric($priceVal) ? (float)$priceVal : 0;
                        $qtyNum = is_numeric($qtyVal) ? (int)$qtyVal : 0;

                        if ($nameVal !== '' || $priceNum > 0 || $qtyNum > 0) {
                            $items[] = [
                                'initial_name' => $nameVal,
                                'initial_price' => $priceNum,
                                'initial_qty' => $qtyNum,
                                'final_name' => null,
                                'final_price' => null,
                                'final_qty' => null,
                                'tipo_producto' => 'GENERAL',
                            ];
                        }

                        if ($col === $endCol) {
                            break;
                        }
                        $col = $this->incrementColumn($col);
                    }

                    // Solo agregar proveedor si tiene datos válidos
                    if ($qtyBox > 0 || $peso > 0 || $cbmTotal > 0) {
                        $maxcbm = max((float) ($cbmTotal ?? 0), ((float) ($peso ?? 0) / 1000));
                        $proveedores[] = [
                            'qty_box' => $qtyBox,
                            'peso' => $peso,
                            'cbm_total' => $cbmTotal,
                            'maxcbm' => $maxcbm,
                            'id_cotizacion' => $data->id_cotizacion,
                            'id_contenedor' => $data->id_contenedor,
                            'code_supplier' => $this->sanitizeCodeSupplier($codeSupplier),
                            'volumen_doc' => 0,
                            'send_rotulado_status' => 'PENDING',
                            'items' => $items,
                            'created_at' => now(),
                            'updated_at' => now()
                        ];
                    }

                    // Incrementa la columna y el contador del proveedor
                    $columnStart = $this->incrementColumn($columnStart);
                    $provider++;
                }
            }
            Log::info('Proveedores modificados extraídos: ' . count($proveedores));
            Log::info('Proveedores modificados extraídos: ' . json_encode($proveedores));
            return $this->aplicarCbmFacturable($proveedores);
        } catch (\Exception $e) {
            Log::error('Error en getEmbarqueDataModified: ' . $e->getMessage());
            return [];
        }
    }
    public function generateCodeSupplier($string, $carga, $rowCount, $index)
    {
        if (is_numeric($carga)) {
            $carga = (string) (int) $carga;
        } elseif ($carga !== null && $carga !== '') {
            $carga = substr((string) $carga, -2);
        } else {
            $carga = '';
        }
        $carga = preg_replace('/[^A-Za-z0-9]/', '', (string) $carga);
        $carga = strtoupper((string) $carga);

        $words = explode(" ", trim($string));
        $code = "";

        // Primeras 2 letras de las primeras 2 palabras (protegido)
        foreach ($words as $word) {
            if (strlen($code) >= 4) break; // Ya tenemos 4 caracteres (2 palabras)
            $token = $this->sanitizeCodeSupplier((string) $word);
            if ($token !== null && strlen($token) >= 2) { // Solo si la palabra tiene 2+ caracteres
                $code .= substr($token, 0, 2);
            }
        }

        return $this->sanitizeCodeSupplier($code . $carga . "-" . $index) ?? ('SUP-' . (int) $index);
    }

    /**
     * Reparte el CBM facturable de la cotización: el mayor entre volumen total y peso total.
     *
     * @param array<int, array<string, mixed>> $proveedores
     * @return array<int, array<string, mixed>>
     */
    private function aplicarCbmFacturable(array $proveedores): array
    {
        $pares = array();
        foreach ($proveedores as $proveedor) {
            $pares[] = array(
                'cbm' => $proveedor['cbm_total'] ?? 0,
                'peso' => $proveedor['peso'] ?? 0,
            );
        }
        $dominaPeso = CbmFacturable::desdeProveedores($pares)['domina_peso'];
        foreach ($proveedores as $i => $proveedor) {
            $proveedores[$i]['maxcbm'] = CbmFacturable::aporte(
                (float) ($proveedor['cbm_total'] ?? 0),
                (float) ($proveedor['peso'] ?? 0),
                $dominaPeso
            );
        }

        return $proveedores;
    }

    private function sanitizeCodeSupplier(?string $code): ?string
    {
        if ($code === null) {
            return null;
        }

        $code = trim($code);
        if ($code === '') {
            return null;
        }

        $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $code);
        if ($ascii !== false && $ascii !== null) {
            $code = $ascii;
        }

        $code = strtoupper((string) $code);
        $code = preg_replace('/[^A-Z0-9-]/', '', $code);

        return $code !== '' ? $code : null;
    }
    /**
     * Obtiene el valor de una celda, manejando diferentes tipos de datos
     */
    private function getDataCell($sheet, $cell)
    {
        $value = "";
        $value = $sheet->getCell($cell)->getValue();
        if ($value == "") {
            $value = $sheet->getCell($cell)->getOldCalculatedValue();
        }
        if ($value == "") {
            $value = $sheet->getCell($cell)->getCalculatedValue();
        }
        return $value;
    }

    /**
     * @OA\Delete(
     *     path="/carga-consolidada/cotizaciones/{id}/file",
     *     tags={"Cotización"},
     *     summary="Eliminar archivo de cotización",
     *     description="Elimina el archivo Excel asociado a una cotización",
     *     operationId="deleteCotizacionFile",
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Archivo eliminado exitosamente"),
     *     @OA\Response(response=404, description="Cotización no encontrada"),
     *     @OA\Response(response=500, description="Error al eliminar archivo")
     * )
     */
    public function deleteCotizacionFile($id)
    {
        try {
            $cotizacion = Cotizacion::find($id);
            if (!$cotizacion) {
                return false;
            }

            $oldFileUrl = $cotizacion->cotizacion_file_url;
            if ($oldFileUrl) {
                // Convertir la URL pública a ruta de storage
                $storagePath = str_replace('/storage/', 'public/', parse_url($oldFileUrl, PHP_URL_PATH));
                Storage::delete($storagePath);
            }

            $cotizacion->update(['cotizacion_file_url' => null]);
            return response()->json(['message' => 'Cotizacion file deleted successfully', 'success' => true]);
        } catch (Exception $e) {
            Log::error('Error en deleteCotizacionFile: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * @OA\Get(
     *     path="/carga-consolidada/cotizaciones/{idContenedor}/exportar",
     *     tags={"Cotización"},
     *     summary="Exportar cotizaciones a Excel",
     *     description="Exporta las cotizaciones de un contenedor a archivo Excel",
     *     operationId="exportarCotizacion",
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(name="idContenedor", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Archivo Excel generado exitosamente"),
     *     @OA\Response(response=500, description="Error al exportar cotizaciones")
     * )
     */
    public function exportarCotizacion(Request $request, $idContenedor)
    {
        try {
            return $this->cotizacionExportService->exportarCotizacion($request, $idContenedor);
        } catch (\Exception $e) {
            Log::error('Error en exportarCotizacion: ' . $e->getMessage());
            return response()->json(['message' => $e->getMessage()], 500);
        }
    }

    /**
     * @OA\Get(
     *     path="/public/carga-consolidada/contenedor/cotizaciones/{idContenedor}/exportar",
     *     tags={"Cotización"},
     *     summary="Obtener cotizaciones en JSON (integración externa)",
     *     description="Devuelve los datos de cotizaciones de un contenedor en JSON. Requiere token estático de solo lectura (Bearer).",
     *     operationId="exportarCotizacionJson",
     *     security={{"thirdPartyReadOnlyToken":{}}},
     *     @OA\Parameter(name="idContenedor", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="estado_coordinacion", in="query", required=false, @OA\Schema(type="string")),
     *     @OA\Parameter(name="estado_china", in="query", required=false, @OA\Schema(type="string")),
     *     @OA\Parameter(name="tipo_cliente", in="query", required=false, @OA\Schema(type="string")),
     *     @OA\Parameter(name="sort_by", in="query", required=false, @OA\Schema(type="string")),
     *     @OA\Parameter(name="sort_order", in="query", required=false, @OA\Schema(type="string", enum={"asc", "desc"})),
     *     @OA\Response(response=200, description="Datos de cotizaciones"),
     *     @OA\Response(response=401, description="No autorizado"),
     *     @OA\Response(response=503, description="Token no configurado")
     * )
     */
    public function exportarCotizacionJson(Request $request, $idContenedor)
    {
        try {
            $payload = $this->thirdPartyCotizacionExportCacheService->rememberResponse(
                (int) $idContenedor,
                $request,
                fn () => [
                    'data' => $this->cotizacionExportService->obtenerDatosCotizacionJson($request, $idContenedor),
                ]
            );

            return response()->json($payload);
        } catch (\Exception $e) {
            Log::error('Error en exportarCotizacionJson: ' . $e->getMessage());
            return response()->json(['message' => $e->getMessage()], 500);
        }
    }

    /**
     * Crea una notificación para el perfil de Coordinación cuando se crea una nueva cotización
     */
    private function crearNotificacionCoordinacion($cotizacion, $contenedor)
    {
        try {
            // Obtener el usuario que creó la cotización
            $usuarioCreador = Usuario::find($cotizacion->id_usuario);

            if (!$usuarioCreador) {
                Log::warning('Usuario creador no encontrado para la cotización: ' . $cotizacion->id);
                return;
            }


            // Crear la notificación para Jefe de Ventas
            $notificacionJefeVentas = Notificacion::create([
                'titulo' => 'Nueva Cotización Creada',
                'mensaje' => "El usuario {$usuarioCreador->No_Nombres_Apellidos} ha creado una nueva cotización para {$cotizacion->nombre}",
                'descripcion' => "Cliente: {$cotizacion->nombre} | Documento: {$cotizacion->documento} | Volumen: {$cotizacion->volumen} CBM | Contenedor: {$contenedor->carga}",
                'modulo' => Notificacion::MODULO_CARGA_CONSOLIDADA,
                'usuario_destinatario' => Usuario::ID_JEFE_VENTAS,
                'tipo' => Notificacion::TIPO_INFO,
                'icono' => 'mdi:file-document-plus',
                'prioridad' => Notificacion::PRIORIDAD_MEDIA,
                'referencia_tipo' => 'cotizacion',
                'referencia_id' => $cotizacion->id,
                'activa' => true,
                'creado_por' => $usuarioCreador->ID_Usuario,
                'configuracion_roles' => json_encode([
                    Usuario::ROL_COTIZADOR => [
                        'titulo' => 'Nueva Cotización - Supervisión',
                        'mensaje' => "Nueva cotización de {$cotizacion->nombre} creada por {$usuarioCreador->No_Nombres_Apellidos}",
                        'descripcion' => "Cotización #{$cotizacion->id} para contenedor {$contenedor->carga} - Supervisión requerida"
                    ]
                ])
            ]);

            // Crear la notificación para RRHH (mismos accesos que Jefe de Ventas)
            $notificacionRRHH = Notificacion::create([
                'titulo' => 'Nueva Cotización Creada',
                'mensaje' => "El usuario {$usuarioCreador->No_Nombres_Apellidos} ha creado una nueva cotización para {$cotizacion->nombre}",
                'descripcion' => "Cliente: {$cotizacion->nombre} | Documento: {$cotizacion->documento} | Volumen: {$cotizacion->volumen} CBM | Contenedor: {$contenedor->carga}",
                'modulo' => Notificacion::MODULO_CARGA_CONSOLIDADA,
                'rol_destinatario' => Usuario::ROL_RRHH,
                'tipo' => Notificacion::TIPO_INFO,
                'icono' => 'mdi:file-document-plus',
                'prioridad' => Notificacion::PRIORIDAD_MEDIA,
                'referencia_tipo' => 'cotizacion',
                'referencia_id' => $cotizacion->id,
                'activa' => true,
                'creado_por' => $usuarioCreador->ID_Usuario,
                'configuracion_roles' => json_encode([
                    Usuario::ROL_RRHH => [
                        'titulo' => 'Nueva Cotización - Supervisión',
                        'mensaje' => "Nueva cotización de {$cotizacion->nombre} creada por {$usuarioCreador->No_Nombres_Apellidos}",
                        'descripcion' => "Cotización #{$cotizacion->id} para contenedor {$contenedor->carga} - Supervisión requerida"
                    ]
                ])
            ]);

            return [$notificacionJefeVentas, $notificacionRRHH];
        } catch (\Exception $e) {
            Log::error('Error al crear notificaciones para Coordinación y Jefe de Ventas: ' . $e->getMessage());
            // No lanzar excepción para no afectar el flujo principal de creación de cotización
            return null;
        }
    }

    /**
     * Crea una notificación para Coordinación cuando una cotización se confirma
     */
    private function crearNotificacionCotizacionConfirmada($cotizacion)
    {
        try {
            // Obtener el contenedor
            $contenedor = $cotizacion->contenedor;
            if (!$contenedor) {
                Log::warning('Contenedor no encontrado para la cotización: ' . $cotizacion->id);
                return;
            }

            // Obtener el usuario que confirmó la cotización
            $usuarioActual = Auth::user();
            if (!$usuarioActual) {
                Log::warning('Usuario actual no encontrado al confirmar cotización: ' . $cotizacion->id);
                return;
            }

            // Crear la notificación para Coordinación
            $notificacion = Notificacion::create([
                'titulo' => 'Cotización Confirmada',
                'mensaje' => "El usuario {$usuarioActual->No_Nombres_Apellidos} confirmó la cotización del cliente {$cotizacion->nombre}",
                'descripcion' => "Cotización #{$cotizacion->id} confirmada | Cliente: {$cotizacion->nombre} | Documento: {$cotizacion->documento} | Volumen: {$cotizacion->volumen} CBM | Contenedor: {$contenedor->carga}",
                'modulo' => Notificacion::MODULO_CARGA_CONSOLIDADA,
                'rol_destinatario' => Usuario::ROL_COORDINACION,
                'navigate_to' => 'cargaconsolidada/abiertos/cotizaciones',
                'navigate_params' => json_encode([
                    'idContenedor' => $contenedor->id,
                    'tab' => 'prospectos',
                    'idCotizacion' => $cotizacion->id
                ]),
                'tipo' => Notificacion::TIPO_SUCCESS,
                'icono' => 'mdi:check-circle',
                'prioridad' => Notificacion::PRIORIDAD_ALTA,
                'referencia_tipo' => 'cotizacion',
                'referencia_id' => $cotizacion->id,
                'activa' => true,
                'creado_por' => $usuarioActual->ID_Usuario,
                'configuracion_roles' => json_encode([
                    Usuario::ROL_COORDINACION => [
                        'titulo' => 'Cotización Confirmada - Acción Requerida',
                        'mensaje' => "El usuario {$usuarioActual->No_Nombres_Apellidos} confirmó la cotización de {$cotizacion->nombre} - Requiere seguimiento",
                        'descripcion' => "Cotización #{$cotizacion->id} para contenedor {$contenedor->carga} confirmada por el usuario {$usuarioActual->No_Nombres_Apellidos}"
                    ]
                ])
            ]);

            // Crear la notificación para Jefe de Ventas
            $notificacionJefeVentas = Notificacion::create([
                'titulo' => 'Cotización Confirmada',
                'mensaje' => "El usuario {$usuarioActual->No_Nombres_Apellidos} confirmó la cotización del cliente {$cotizacion->nombre}",
                'descripcion' => "Cotización #{$cotizacion->id} confirmada | Cliente: {$cotizacion->nombre} | Documento: {$cotizacion->documento} | Volumen: {$cotizacion->volumen} CBM | Contenedor: {$contenedor->carga}",
                'modulo' => Notificacion::MODULO_CARGA_CONSOLIDADA,
                'usuario_destinatario' => Usuario::ID_JEFE_VENTAS,
                'rol_destinatario' => Usuario::ROL_COTIZADOR,
                'navigate_to' => 'cargaconsolidada/abiertos/cotizaciones',
                'navigate_params' => json_encode([
                    'idContenedor' => $contenedor->id,
                    'tab' => 'prospectos',
                    'idCotizacion' => $cotizacion->id
                ]),
                'tipo' => Notificacion::TIPO_SUCCESS,
                'icono' => 'mdi:check-circle',
                'prioridad' => Notificacion::PRIORIDAD_ALTA,
                'referencia_tipo' => 'cotizacion',
                'referencia_id' => $cotizacion->id,
                'activa' => true,
                'creado_por' => $usuarioActual->ID_Usuario,
                'configuracion_roles' => json_encode([
                    Usuario::ROL_COTIZADOR => [
                        'titulo' => 'Cotización Confirmada - Supervisión',
                        'mensaje' => "El usuario {$usuarioActual->No_Nombres_Apellidos} confirmó la cotización de {$cotizacion->nombre} - Seguimiento requerido",
                        'descripcion' => "Cotización #{$cotizacion->id} para contenedor {$contenedor->carga} confirmada por {$usuarioActual->No_Nombres_Apellidos}"
                    ]
                ])
            ]);

            // Crear la notificación para RRHH (mismos accesos que Jefe de Ventas)
            $notificacionRRHH = Notificacion::create([
                'titulo' => 'Cotización Confirmada',
                'mensaje' => "El usuario {$usuarioActual->No_Nombres_Apellidos} confirmó la cotización del cliente {$cotizacion->nombre}",
                'descripcion' => "Cotización #{$cotizacion->id} confirmada | Cliente: {$cotizacion->nombre} | Documento: {$cotizacion->documento} | Volumen: {$cotizacion->volumen} CBM | Contenedor: {$contenedor->carga}",
                'modulo' => Notificacion::MODULO_CARGA_CONSOLIDADA,
                'rol_destinatario' => Usuario::ROL_RRHH,
                'navigate_to' => 'cargaconsolidada/abiertos/cotizaciones',
                'navigate_params' => json_encode([
                    'idContenedor' => $contenedor->id,
                    'tab' => 'prospectos',
                    'idCotizacion' => $cotizacion->id
                ]),
                'tipo' => Notificacion::TIPO_SUCCESS,
                'icono' => 'mdi:check-circle',
                'prioridad' => Notificacion::PRIORIDAD_ALTA,
                'referencia_tipo' => 'cotizacion',
                'referencia_id' => $cotizacion->id,
                'activa' => true,
                'creado_por' => $usuarioActual->ID_Usuario,
                'configuracion_roles' => json_encode([
                    Usuario::ROL_RRHH => [
                        'titulo' => 'Cotización Confirmada - Supervisión',
                        'mensaje' => "El usuario {$usuarioActual->No_Nombres_Apellidos} confirmó la cotización de {$cotizacion->nombre} - Seguimiento requerido",
                        'descripcion' => "Cotización #{$cotizacion->id} para contenedor {$contenedor->carga} confirmada por {$usuarioActual->No_Nombres_Apellidos}"
                    ]
                ])
            ]);

            Log::info('Notificaciones de cotización confirmada creadas para Coordinación y Jefe de Ventas:', [
                'notificacion_coordinacion_id' => $notificacion->id,
                'notificacion_jefe_ventas_id' => $notificacionJefeVentas->id,
                'notificacion_rrhh_id' => $notificacionRRHH->id,
                'cotizacion_id' => $cotizacion->id,
                'contenedor_id' => $contenedor->id,
                'usuario_actual' => $usuarioActual->No_Nombres_Apellidos
            ]);

            return [$notificacion, $notificacionJefeVentas, $notificacionRRHH];
        } catch (\Exception $e) {
            Log::error('Error al crear notificaciones de cotización confirmada para Coordinación y Jefe de Ventas: ' . $e->getMessage());
            // No lanzar excepción para no afectar el flujo principal de actualización de estado
            return null;
        }
    }

    /**
     * @OA\Post(
     *     path="/carga-consolidada/cotizaciones/{id}/recordatorio-firma",
     *     tags={"Cotización"},
     *     summary="Enviar recordatorio de firma de contrato",
     *     description="Envía un recordatorio de firma de contrato al cliente por WhatsApp",
     *     operationId="sendRecordatorioFirmaContrato",
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Recordatorio enviado exitosamente"),
     *     @OA\Response(response=404, description="Cotización o contenedor no encontrado"),
     *     @OA\Response(response=500, description="Error al enviar recordatorio")
     * )
     *
     * Envía un recordatorio de firma de contrato por WhatsApp
     * @param int $id ID de la cotización
     * @return \Illuminate\Http\JsonResponse
     */
    public function sendRecordatorioFirmaContrato($id)
    {
        try {
            $cotizacion = Cotizacion::find($id);
            
            if (!$cotizacion) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cotización no encontrada'
                ], 404);
            }

            // Obtener el contenedor
            $contenedor = $cotizacion->contenedor;
            if (!$contenedor) {
                return response()->json([
                    'success' => false,
                    'message' => 'Contenedor no encontrado'
                ], 404);
            }

            // Construir el mensaje
            $nombreCliente = $cotizacion->nombre;
            $carga = $contenedor->carga;
            $signUrl = OrganizacionPortalUrls::firmaAcuerdoServicio(
                OrganizacionPortalUrls::orgIdFromParent($cotizacion),
                $cotizacion->uuid ?? ''
            );
            
            $message = "Hola {$nombreCliente} porfavor firmar su contrato del consolidado #{$carga} {$signUrl}";

            // Preparar el teléfono del cliente
            $telefono = preg_replace('/\s+/', '', $cotizacion->telefono);
            $telefono = $telefono ? $telefono . '@c.us' : '';

            // TEMPORALMENTE DESHABILITADO: Número de ventas bloqueado
            // Enviar mensaje usando sendMessageVentas (desde el número de ventas)
            // $wspMessageData = $this->sendMessageVentas($message, $telefono);
            $wspMessageData = null;
            
            if (!(is_array($wspMessageData) && isset($wspMessageData['status']) && $wspMessageData['status'] === true)) {
                Log::warning('Respuesta inesperada al enviar recordatorio de firma por WhatsApp: ' . json_encode($wspMessageData));
                return response()->json([
                    'success' => false,
                    'message' => 'Error al enviar el mensaje de WhatsApp'
                ], 500);
            }

            Log::info('Recordatorio de firma enviado exitosamente:', [
                'cotizacion_id' => $cotizacion->id,
                'cliente' => $nombreCliente,
                'telefono' => $telefono,
                'carga' => $carga
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Recordatorio de firma enviado correctamente'
            ]);

        } catch (\Exception $e) {
            Log::error('Error al enviar recordatorio de firma: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al enviar el recordatorio: ' . $e->getMessage()
            ], 500);
        }
    }
}
