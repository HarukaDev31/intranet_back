<?php

namespace App\Services\BaseDatos\Clientes;

use App\Models\BaseDatos\Clientes\Cliente;
use App\Models\Usuario;
use App\Models\User;
use App\Models\Provincia;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Carbon\Carbon;
use App\Support\CargaConsolidada\ClientesVisibility;
use App\Support\Organizacion\OrganizacionPortalUrls;

class ClienteService
{
    /**
     * IDs de organizacion del usuario autenticado. Eloquent en `clientes`
     * ya filtra por OrganizacionScope. Las queries de Carga Consolidada
     * hechas con DB::table() no heredan ese scope: filtrar a mano.
     *
     * @return array<int, int>
     */
    private function organizacionIdsUsuarioActual(): array
    {
        $usuario = Auth::guard('api')->user();

        return $usuario instanceof Usuario ? $usuario->organizacionesPermitidas() : [];
    }

    /**
     * Obtener clientes con paginación y filtros
     */
    public function obtenerClientes(Request $request, $page = 1, $perPage = 100)
    {
        $query = Cliente::query();

        // Aplicar filtros
        $this->aplicarFiltros($query, $request);

    // Ordenar de manera ascendente por fecha (sobrescribe cualquier orden previo)
    $query->reorder()->orderBy('fecha', 'desc');

        // Verificar si hay filtro de categoría
        $filtroCategoria = $request->has('categoria') && !empty($request->categoria) && $request->categoria != 'todos'
            ? $request->categoria : null;

        // Obtener datos paginados
        if ($filtroCategoria) {
            [$clientesData, $paginationData] = $this->obtenerClientesConFiltroCategoria($query, $filtroCategoria, $page, $perPage);
        } else {
            [$clientesData, $paginationData] = $this->obtenerClientesSinFiltroCategoria($query, $page, $perPage);
        }

        // Obtener estadísticas para el header
        $headerStats = $this->obtenerEstadisticasHeader($request);

        return [
            'data' => $clientesData,
            'pagination' => $paginationData,
            'headers' => $headerStats
        ];
    }

    /**
     * Obtener estadísticas de clientes
     */
    public function obtenerEstadisticas()
    {
        try {
            $totalClientes = Cliente::count();
            $categorias = [
                'Cliente' => 0,
                'Recurrente' => 0,
                'Premium' => 0
            ];
            $servicios = [
                'Curso' => 0,
                'Consolidado' => 0
            ];

            Cliente::query()->select('id')->orderBy('id')->chunkById(500, function ($chunk) use (&$categorias, &$servicios) {
                $serviciosPorCliente = $this->obtenerServiciosEnLote($chunk->pluck('id')->all());
                foreach ($chunk as $cliente) {
                    $lista = $serviciosPorCliente[$cliente->id] ?? [];
                    if ($lista === []) {
                        continue;
                    }
                    $categoria = $this->determinarCategoriaCliente($lista);
                    if (isset($categorias[$categoria])) {
                        $categorias[$categoria]++;
                    }
                    $tipo = $lista[0]['servicio'] ?? null;
                    if ($tipo && isset($servicios[$tipo])) {
                        $servicios[$tipo]++;
                    }
                }
            });

            return [
                'data' => [
                    'total_clientes' => $totalClientes,
                    'por_categoria' => $categorias,
                    'por_servicio' => $servicios
                ]
            ];
        } catch (\Exception $e) {
            return [
                'data' => [
                    'total_clientes' => 0,
                    'por_categoria' => ['Cliente' => 0, 'Recurrente' => 0, 'Premium' => 0],
                    'por_servicio' => ['Curso' => 0, 'Consolidado' => 0]
                ]
            ];
        }
    }

    /**
     * Obtener cliente por ID
     */
    public function obtenerClientePorId($id)
    {
        try {
            $cliente = Cliente::find($id);

            if (!$cliente) {
                return [
                    'success' => false,
                    'message' => 'Cliente no encontrado',
                    'status' => 404
                ];
            }

            $primerServicio = $cliente->primer_servicio;
            $servicios = $cliente->servicios;

            // Resolver entidad/provincia/comocomo_entero_empresa asociada (si existe)
            $provinciaName = null;
            $provinciaId = null;
            $nuComoEnteroEmpresa = null;
            $nuOtrosComoEnteroEmpresa = null;
            $userRecord = null;
            try {
                $servicioNombre = $primerServicio['servicio'] ?? null;

                // Si es Curso: preferir entidad, luego pedido_curso
                if ($servicioNombre && strtolower($servicioNombre) === 'curso') {
                    // 1) entidad heurística
                    if (method_exists($cliente, 'resolveEntidad')) {
                        $ent = $cliente->resolveEntidad();
                        if ($ent) {
                            $provinciaId = $ent->ID_Provincia ?? null;
                            if ($provinciaId && isset($ent->provincia) && isset($ent->provincia->No_Provincia)) {
                                $provinciaName = $ent->provincia->No_Provincia;
                            }
                            if (isset($ent->Nu_Como_Entero_Empresa)) {
                                $nuComoEnteroEmpresa = $ent->Nu_Como_Entero_Empresa;
                            }
                        }
                    }

                    // 2) fallback: buscar en pedido_curso -> entidad
                    if (!$provinciaName) {
                        try {
                            $pedido = DB::table('pedido_curso as pc')
                                ->join('entidad as e', 'pc.ID_Entidad', '=', 'e.ID_Entidad')
                                ->where('pc.Nu_Estado', 2)
                                ->where('pc.id_cliente', $cliente->id)
                                ->select('e.ID_Provincia', 'e.Nu_Como_Entero_Empresa')
                                ->orderBy('e.Fe_Registro', 'asc')
                                ->first();

                            if ($pedido) {
                                $provinciaId = $pedido->ID_Provincia ?? $provinciaId;
                                if ($provinciaId) {
                                    $prov = Provincia::find($provinciaId);
                                    $provinciaName = $prov ? $prov->No_Provincia : null;
                                }
                                if (isset($pedido->Nu_Como_Entero_Empresa) && !$nuComoEnteroEmpresa) {
                                    $nuComoEnteroEmpresa = $pedido->Nu_Como_Entero_Empresa;
                                }
                            }
                        } catch (\Exception $e) {
                            Log::warning('obtenerClientePorId: error consultando pedido_curso - ' . $e->getMessage());
                        }
                    }

                } elseif ($servicioNombre && strtolower($servicioNombre) === 'consolidado') {
                    // Consolidado: prioridad entidad -> cotizaciones -> usuario
                    // 1) entidad heurística
                    if (method_exists($cliente, 'resolveEntidad')) {
                        $ent = $cliente->resolveEntidad();
                        if ($ent) {
                            $provinciaId = $ent->ID_Provincia ?? null;
                            if ($provinciaId && isset($ent->provincia) && isset($ent->provincia->No_Provincia)) {
                                $provinciaName = $ent->provincia->No_Provincia;
                            }
                            if (isset($ent->Nu_Como_Entero_Empresa)) {
                                $nuComoEnteroEmpresa = $ent->Nu_Como_Entero_Empresa;
                            }
                        }
                    }

                    // 2) cotizaciones -> usuario (si no hay provincia todavía)
                    if (!$provinciaName) {
                        try {
                            $cotizacionQuery = DB::table('contenedor_consolidado_cotizacion as CC')
                                ->join('carga_consolidada_contenedor as C', 'C.id', '=', 'CC.id_contenedor')
                                ->whereIn('CC.organizacion_id', $this->organizacionIdsUsuarioActual())
                                ->whereNull('CC.deleted_at')
                                ->whereNotNull('CC.estado_cliente');
                            ClientesVisibility::applyConfirmadoParaBd($cotizacionQuery, 'CC');
                            ClientesVisibility::applyMatchCliente($cotizacionQuery, $cliente, 'CC');

                            $cotizacion = $cotizacionQuery->select('CC.*')
                                ->orderBy('CC.fecha', 'asc')
                                ->orderByRaw('CAST(C.carga AS UNSIGNED)')
                                ->first();

                            if ($cotizacion && isset($cotizacion->id_usuario)) {
                                $usuario = Usuario::find($cotizacion->id_usuario);
                                if ($usuario) {
                                    // Usuario puede tener ID_Provincia o provincia relation
                                    $usuarioProvinciaId = $usuario->ID_Provincia ?? ($usuario->provincia_id ?? null);
                                    if ($usuarioProvinciaId) {
                                        $provinciaId = $usuarioProvinciaId;
                                        $prov = Provincia::find($provinciaId);
                                        $provinciaName = $prov ? $prov->No_Provincia : null;
                                    }
                                }
                            }
                        } catch (\Exception $e) {
                            Log::warning('obtenerClientePorId: error resolviendo provincia desde cotizacion/usuario - ' . $e->getMessage());
                        }
                    }

                    // 3) users table (último fallback para consolidado si aún no hay provincia o campos empresa)
                    if (!$provinciaName || empty($nuComoEnteroEmpresa)) {
                        try {
                            $user = \App\Helpers\UserLookupHelper::findUserByContact(
                                $cliente->correo ?? null,
                                $cliente->telefono ?? null,
                                $cliente->documento ?? null,
                                (int) $cliente->getAttribute('organizacion_id') ?: null
                            );
                            if ($user) {
                                $userRecord = $user;
                                if (!$provinciaName) {
                                    $userProvinciaId = $user->provincia_id ?? ($user->idcity ?? null);
                                    if ($userProvinciaId) {
                                        $provinciaId = $userProvinciaId;
                                        $prov = Provincia::find($provinciaId);
                                        $provinciaName = $prov ? $prov->No_Provincia : null;
                                    }
                                }
                                if (empty($nuComoEnteroEmpresa) && isset($user->no_como_entero)) {
                                    $nuComoEnteroEmpresa = $user->no_como_entero;
                                }
                                if (empty($nuOtrosComoEnteroEmpresa) && isset($user->no_otros_como_entero_empresa)) {
                                    $nuOtrosComoEnteroEmpresa = $user->no_otros_como_entero_empresa;
                                }
                                Log::info('obtenerClientePorId: nuComoEnteroEmpresa: ' . $nuComoEnteroEmpresa);
                                Log::info('obtenerClientePorId: nuOtrosComoEnteroEmpresa: ' . $nuOtrosComoEnteroEmpresa);
                            }
                        } catch (\Exception $e) {
                            Log::warning('obtenerClientePorId: error resolviendo provincia/campos empresa desde users - ' . $e->getMessage());
                        }
                    }
                } else {
                    // Sin primer servicio definido: intentar entidad como fallback
                    if (method_exists($cliente, 'resolveEntidad')) {
                        $ent = $cliente->resolveEntidad();
                        if ($ent) {
                            $provinciaId = $ent->ID_Provincia ?? null;
                            if ($provinciaId && isset($ent->provincia) && isset($ent->provincia->No_Provincia)) {
                                $provinciaName = $ent->provincia->No_Provincia;
                            }
                            if (isset($ent->Nu_Como_Entero_Empresa)) {
                                $nuComoEnteroEmpresa = $ent->Nu_Como_Entero_Empresa;
                            }
                        }
                    }
                }
            } catch (\Exception $e) {
                Log::warning('obtenerClientePorId: error resolviendo entidad/provincia - ' . $e->getMessage());
            }

            // preparar campos de empresa según prioridad
            $primaryCode = $cliente->No_Como_Entero_Empresa ?? ($nuComoEnteroEmpresa ?? null);
            $no_otros_como_entero = $cliente->No_Otros_Como_Entero_Empresa ?? null;
            // intentar tomar desde entidad si aún no está definido
            try {
                if (empty($primaryCode) && isset($ent) && isset($ent->Nu_Como_Entero_Empresa)) {
                    $primaryCode = $ent->Nu_Como_Entero_Empresa;
                }
                if (empty($no_otros_como_entero) && isset($ent) && isset($ent->No_Otros_Como_Entero_Empresa)) {
                    $no_otros_como_entero = $ent->No_Otros_Como_Entero_Empresa;
                }
                // fallback a users para consolidado si aún no hay valores
                if (empty($no_otros_como_entero) && !empty($nuOtrosComoEnteroEmpresa)) {
                    $no_otros_como_entero = $nuOtrosComoEnteroEmpresa;
                }
            } catch (\Exception $e) {
                // ignore
            }

            // Map numeric codes to labels. If code is 6 or 8, prefer the 'otros' free-text field.
            $sourceMap = \App\Support\Register\ComoEnteroCatalog::labels();

            $no_como_entero_final = null;
            if (!is_null($primaryCode) && $primaryCode !== '') {
                $codeInt = (int) $primaryCode;
                // If code indicates 'Otros' (6 or 8) and we don't yet have the free-text, try to resolve entidad now
                if (\App\Support\Register\ComoEnteroCatalog::requiresOtrosText($codeInt) && empty($no_otros_como_entero)) {
                    try {
                        if (!isset($ent) && method_exists($cliente, 'resolveEntidad')) {
                            $ent = $cliente->resolveEntidad();
                        }
                        if (isset($ent) && !empty($ent->No_Otros_Como_Entero_Empresa)) {
                            $no_otros_como_entero = $ent->No_Otros_Como_Entero_Empresa;
                        }
                    } catch (\Exception $e) {
                        // ignore
                    }
                }

                if (\App\Support\Register\ComoEnteroCatalog::requiresOtrosText($codeInt) && !empty($no_otros_como_entero)) {
                    $no_como_entero_final = $no_otros_como_entero;
                } elseif (isset($sourceMap[$codeInt])) {
                    $no_como_entero_final = $sourceMap[$codeInt];
                } else {
                    $no_como_entero_final = $primaryCode;
                }
            }

            // Buscar usuario en tabla users por whatsapp, email o dni
            $idUser = null;
            $correoPlataforma = null;
            $businessRuc = null;
            $businessEmpresa = null;
            $businessRubro = null;
            $businessRedSocial = null;
            try {
                $user = \App\Helpers\UserLookupHelper::findUserByContact(
                    $cliente->correo ?? null,
                    $cliente->telefono ?? null,
                    $cliente->documento ?? null,
                    OrganizacionPortalUrls::orgIdFromParent($cliente)
                );
                if ($user) {
                    $idUser = $user->id;
                    $correoPlataforma = !empty($user->email) ? $user->email : null;
                    // Obtener datos de user_business por user_id, fallback a legacy id_user_business
                    $userBusiness = \App\Models\UserBusiness::where('user_id', $user->id)->first()
                        ?? ($user->id_user_business ? \App\Models\UserBusiness::find($user->id_user_business) : null);
                    if ($userBusiness) {
                        $businessRuc = $userBusiness->ruc;
                        $businessEmpresa = $userBusiness->name;
                        $businessRubro = $userBusiness->rubric;
                        $businessRedSocial = $userBusiness->social_address;
                    }
                }
            } catch (\Exception $e) {
                Log::warning('obtenerClientePorId: error buscando usuario en tabla users - ' . $e->getMessage());
            }

            $data = [
                'id' => $cliente->id,
                'nombre' => $cliente->nombre,
                'documento' => $cliente->documento,
                'correo' => $cliente->correo,
                'correo_plataforma' => $correoPlataforma,
                'telefono' => $cliente->telefono,
                'provincia' => $provinciaName ?? ($cliente->provincia ?? null),
                'id_provincia' => $provinciaId,
                'origen' => $no_como_entero_final,
                'ruc' => $businessRuc ?? $cliente->ruc,
                'empresa' => $businessEmpresa ?? $cliente->empresa,
                'rubro' => $businessRubro,
                'red_social' => $businessRedSocial,
                'fecha' => $cliente->fecha ? $cliente->fecha->format('d/m/Y') : null,
                'id_user' => $idUser,
                'organizacion_id' => OrganizacionPortalUrls::orgIdFromParent($cliente),
                'primer_servicio' => $primerServicio ? [
                    'servicio' => $primerServicio['servicio'],
                    'detalle' => $primerServicio['detalle'] ?? null,
                    'carga' => $primerServicio['carga'] ?? null,
                    'fecha' => Carbon::parse($primerServicio['fecha'])->format('d/m/Y'),
                    'categoria' => $primerServicio['categoria']
                ] : null,
                'total_servicios' => count($servicios),
                'servicios' => collect($servicios)->map(function ($servicio) {
                    return [
                        'is_imported' => $servicio['is_imported'],
                        'id' => $servicio['id'],
                        'detalle' => $servicio['detalle'],
                        'servicio' => $servicio['servicio'],
                        'fecha' => Carbon::parse($servicio['fecha'])->format('d/m/Y'),
                        'categoria' => $servicio['categoria'],
                        'monto' => $servicio['monto'],
                        'carga' => $servicio['carga'] ?? null,
                        'empresa' => $servicio['empresa'] ?? null
                    ];
                })->values()->all(),
            ];

            return [
                'success' => true,
                'data' => $data
            ];
        } catch (\Exception $e) {
            return [
                'success' => false,
                'message' => 'Error al obtener cliente: ' . $e->getMessage(),
                'status' => 500
            ];
        }
    }

    /**
     * Actualiza la contraseña del usuario del portal de clientes vinculado al cliente.
     */
    public function actualizarContrasenaUsuario($clienteId, $password)
    {
        $cliente = Cliente::find($clienteId);

        if (!$cliente) {
            return [
                'success' => false,
                'message' => 'Cliente no encontrado',
                'status' => 404,
            ];
        }

        $userId = null;

        try {
            $user = \App\Helpers\UserLookupHelper::findUserByContact(
                $cliente->correo ?? null,
                $cliente->telefono ?? null,
                $cliente->documento ?? null,
                OrganizacionPortalUrls::orgIdFromParent($cliente)
            );
            if ($user) {
                $userId = $user->id;
            }
        } catch (\Exception $e) {
            Log::warning('actualizarContrasenaUsuario: error buscando usuario - ' . $e->getMessage());
        }

        if (!$userId) {
            return [
                'success' => false,
                'message' => 'Este cliente no tiene una cuenta en el portal de clientes',
                'status' => 422,
            ];
        }

        $usuario = User::find($userId);
        if (!$usuario) {
            return [
                'success' => false,
                'message' => 'Usuario del portal no encontrado',
                'status' => 404,
            ];
        }

        $usuario->password = Hash::make($password);
        $usuario->save();

        return [
            'success' => true,
            'message' => 'Contraseña actualizada correctamente',
        ];
    }

    /**
     * Buscar clientes por término
     */
    public function buscarClientes($termino)
    {
        try {
            if (empty($termino)) {
                return ['data' => collect()];
            }

            $clientes = Cliente::buscar($termino)
                ->orderBy('created_at', 'desc')
                ->limit(10)
                ->get();

            $serviciosPorCliente = $this->obtenerServiciosEnLote($clientes->pluck('id')->all());
            $clientes->transform(function ($cliente) use ($serviciosPorCliente) {
                $primerServicio = $this->primerServicioDesdeLote($serviciosPorCliente[$cliente->id] ?? []);

                return [
                    'id' => $cliente->id,
                    'nombre' => $cliente->nombre,
                    'documento' => $cliente->documento,
                    'correo' => $cliente->correo,
                    'telefono' => $cliente->telefono,
                    'fecha' => $cliente->fecha ? $cliente->fecha->format('d/m/Y') : null,
                    'primer_servicio' => $primerServicio ? [
                        'servicio' => $primerServicio['servicio'],
                        'fecha' => Carbon::parse($primerServicio['fecha'])->format('d/m/Y'),
                        'categoria' => $primerServicio['categoria']
                    ] : null
                ];
            });

            return ['data' => $clientes];
        } catch (\Exception $e) {
            return ['data' => collect()];
        }
    }

    /**
     * Obtener clientes por servicio
     */
    public function obtenerClientesPorServicio($servicio)
    {
        try {
            $clientes = Cliente::porServicio($servicio)
                ->orderBy('created_at', 'desc')
                ->paginate(15);

            // Transformar los datos de clientes
            $items = $clientes->items();
            $serviciosPorCliente = $this->obtenerServiciosEnLote(collect($items)->pluck('id')->all());
            $clientesData = [];
            foreach ($items as $cliente) {
                $primerServicio = $this->primerServicioDesdeLote($serviciosPorCliente[$cliente->id] ?? []);

                $clientesData[] = [
                    'id' => $cliente->id,
                    'nombre' => $cliente->nombre,
                    'documento' => $cliente->documento,
                    'correo' => $cliente->correo,
                    'telefono' => $cliente->telefono,
                    'fecha' => $cliente->fecha ? $cliente->fecha->format('d/m/Y') : null,
                    'primer_servicio' => $primerServicio ? [
                        'servicio' => $primerServicio['servicio'],
                        'fecha' => Carbon::parse($primerServicio['fecha'])->format('d/m/Y'),
                        'categoria' => $primerServicio['categoria']
                    ] : null
                ];
            }

            return [
                'data' => [
                    'current_page' => $clientes->currentPage(),
                    'data' => $clientesData,
                    'first_page_url' => $clientes->url(1),
                    'from' => $clientes->firstItem(),
                    'last_page' => $clientes->lastPage(),
                    'last_page_url' => $clientes->url($clientes->lastPage()),
                    'next_page_url' => $clientes->nextPageUrl(),
                    'path' => $clientes->path(),
                    'per_page' => $clientes->perPage(),
                    'prev_page_url' => $clientes->previousPageUrl(),
                    'to' => $clientes->lastItem(),
                    'total' => $clientes->total(),
                ]
            ];
        } catch (\Exception $e) {
            return [
                'data' => [
                    'current_page' => 1,
                    'data' => [],
                    'first_page_url' => null,
                    'from' => null,
                    'last_page' => 1,
                    'last_page_url' => null,
                    'next_page_url' => null,
                    'path' => null,
                    'per_page' => 15,
                    'prev_page_url' => null,
                    'to' => null,
                    'total' => 0,
                ]
            ];
        }
    }

    /**
     * Aplicar filtros a la query base
     */
    private function aplicarFiltros($query, Request $request)
    {
        // Aplicar búsqueda si se proporciona
        if ($request->has('search') && !empty($request->search)) {
            $query->buscar($request->search);
        }

        // Aplicar filtros de servicio
        if ($request->has('servicio') && !empty($request->servicio) && $request->servicio != 'todos') {
            $query->porServicio($request->servicio);
        }

        // Filtro por rango de fechas
        if ($request->has('fecha_inicio') && !empty($request->fecha_inicio)) {
            $fechaInicio = Carbon::createFromFormat('d/m/Y', $request->fecha_inicio)->startOfDay();
            $query->where('fecha', '>=', $fechaInicio);
        }

        if ($request->has('fecha_fin') && !empty($request->fecha_fin)) {
            $fechaFin = Carbon::createFromFormat('d/m/Y', $request->fecha_fin)->endOfDay();
            $query->where('fecha', '<=', $fechaFin);
        }

        // Ordenar por fecha de creación
        $query->orderBy('created_at', 'desc');
    }

    /**
     * Obtener clientes con filtro de categoría
     */
    private function obtenerClientesConFiltroCategoria($query, $filtroCategoria, $page, $perPage)
    {
        // Aplicar filtro de categoría en BD (evita cargar todos los clientes en memoria)
        $clientes = $query->porCategoria($filtroCategoria)->paginate($perPage, ['*'], 'page', $page);

        $clienteIds = $clientes->pluck('id')->toArray();
        $serviciosPorCliente = $this->obtenerServiciosEnLote($clienteIds);
        $datosTransformados = $this->transformarDatosClientes($clientes->items(), $serviciosPorCliente);

        return [$datosTransformados, [
            'total' => $clientes->total(),
            'per_page' => $clientes->perPage(),
            'current_page' => $clientes->currentPage(),
            'last_page' => $clientes->lastPage(),
        ]];
    }

    /**
     * Obtener clientes sin filtro de categoría
     */
    private function obtenerClientesSinFiltroCategoria($query, $page, $perPage)
    {
        $clientes = $query->paginate($perPage, ['*'], 'page', $page);
        $clienteIds = $clientes->pluck('id')->toArray();
        $serviciosPorCliente = $this->obtenerServiciosEnLote($clienteIds);

        $datosTransformados = $this->transformarDatosClientes($clientes->items(), $serviciosPorCliente);

        return [$datosTransformados, [
            'total' => $clientes->total(),
            'per_page' => $clientes->perPage(),
            'current_page' => $clientes->currentPage(),
            'last_page' => $clientes->lastPage()
        ]];
    }

    /**
     * Obtener servicios en lote para múltiples clientes
     */
    private function obtenerServiciosEnLote($clienteIds)
    {
        if (empty($clienteIds)) {
            return [];
        }

        $serviciosPorCliente = [];

        // Obtener servicios de pedido_curso
        $pedidosCurso = DB::table('pedido_curso as pc')
            ->join('entidad as e', 'pc.ID_Entidad', '=', 'e.ID_Entidad')
            ->where('pc.Nu_Estado', 2)
            ->whereIn('pc.id_cliente', $clienteIds)
            ->select(
                'pc.id_cliente',
                'pc.Fe_Registro as fecha',
                DB::raw("'Curso' as servicio"),
                DB::raw('NULL as monto')
            )
            ->get();

        // Obtener servicios de contenedor_consolidado_cotizacion
        $cotizaciones = DB::table('contenedor_consolidado_cotizacion as ccc')
            ->leftJoin('carga_consolidada_contenedor as cont', 'cont.id', '=', 'ccc.id_contenedor')
            ->whereNotNull('ccc.estado_cliente')
            ->whereNull('ccc.deleted_at')
            ->whereIn('ccc.organizacion_id', $this->organizacionIdsUsuarioActual())
            ->whereIn('ccc.id_cliente', $clienteIds);
        ClientesVisibility::applyConfirmadoParaBd($cotizaciones, 'ccc');
        $cotizaciones = $cotizaciones
            ->select(
                'ccc.id_cliente',
                'ccc.fecha',
                DB::raw("'Consolidado' as servicio"),
                'ccc.monto',
                'cont.carga'
            )
            ->get();

        // Combinar y organizar por cliente
        foreach ($pedidosCurso as $pedido) {
            $serviciosPorCliente[$pedido->id_cliente][] = [
                'servicio' => $pedido->servicio,
                'fecha' => $pedido->fecha,
                'monto' => $pedido->monto
            ];
        }

        foreach ($cotizaciones as $cotizacion) {
            $serviciosPorCliente[$cotizacion->id_cliente][] = [
                'servicio' => $cotizacion->servicio,
                'fecha' => $cotizacion->fecha,
                'monto' => $cotizacion->monto,
                'carga' => $cotizacion->carga,
                'detalle' => Cliente::detalleCarga($cotizacion->carga, $cotizacion->fecha),
            ];
        }

        // Ordenar servicios por fecha para cada cliente
        foreach ($serviciosPorCliente as $clienteId => &$servicios) {
            usort($servicios, function ($a, $b) {
                return strtotime($a['fecha']) - strtotime($b['fecha']);
            });
        }
        
        return $serviciosPorCliente;
    }

    /**
     * Determinar categoría del cliente basada en sus servicios
     */
    private function determinarCategoriaCliente($servicios)
    {
        $totalServicios = count($servicios);
        
        if ($totalServicios === 0) {
            return 'Inactivo';
        }
        
        if ($totalServicios === 1) {
            return 'Cliente';
        }
        
        // Obtener la fecha del último servicio
        $ultimoServicio = end($servicios);
        $fechaUltimoServicio = Carbon::parse($ultimoServicio['fecha']);
        $hoy = Carbon::now();
        $mesesDesdeUltimaCompra = $fechaUltimoServicio->diffInMonths($hoy);
        
        // Si la última compra fue hace más de 6 meses, es Inactivo
        if ($mesesDesdeUltimaCompra > 6) {
            return 'Inactivo';
        }
        
        // Para clientes con múltiples servicios
        if ($totalServicios >= 2) {
            // Calcular frecuencia promedio de compras
            $primerServicio = $servicios[0];
            $fechaPrimerServicio = Carbon::parse($primerServicio['fecha']);
            $mesesEntrePrimeraYUltima = $fechaPrimerServicio->diffInMonths($fechaUltimoServicio);
            $frecuenciaPromedio = $mesesEntrePrimeraYUltima / ($totalServicios - 1);
            
            // Si compra cada 2 meses o menos Y la última compra fue hace ≤ 2 meses
            if ($frecuenciaPromedio <= 2 && $mesesDesdeUltimaCompra <= 2) {
                return 'Premium';
            }
            // Si tiene múltiples compras Y la última fue hace ≤ 6 meses
            else if ($mesesDesdeUltimaCompra <= 6) {
                return 'Recurrente';
            }
        }
        
        return 'Inactivo';
    }

    /**
     * Obtener provincia y origen para un cliente (para export Excel u otros usos).
     * Reutiliza la misma lógica que transformarDatosClientes.
     *
     * @return array{provincia: string|null, origen: string|null}
     */
    public function getProvinciaYOrigenParaCliente(Cliente $cliente, array $servicios)
    {
        $provinciaName = null;
        $nuComoEnteroEmpresa = null;
        $nuOtrosComoEnteroEmpresa = null;
        $ent = null;
        $primerServicio = !empty($servicios) ? $servicios[0] : null;
        $servicioNombre = $primerServicio['servicio'] ?? null;

        try {
            if ($servicioNombre && strtolower($servicioNombre) === 'curso') {
                if (method_exists($cliente, 'resolveEntidad')) {
                    $ent = $cliente->resolveEntidad();
                    if ($ent) {
                        $provinciaName = $ent->provincia->No_Provincia ?? null;
                        if (isset($ent->Nu_Como_Entero_Empresa)) {
                            $nuComoEnteroEmpresa = $ent->Nu_Como_Entero_Empresa;
                        }
                    }
                }
                if (!$provinciaName) {
                    $pedido = DB::table('pedido_curso as pc')
                        ->join('entidad as e', 'pc.ID_Entidad', '=', 'e.ID_Entidad')
                        ->where('pc.Nu_Estado', 2)
                        ->where('pc.id_cliente', $cliente->id)
                        ->select('e.ID_Provincia', 'e.Nu_Como_Entero_Empresa')
                        ->orderBy('e.Fe_Registro', 'asc')
                        ->first();
                    if ($pedido) {
                        if (isset($pedido->ID_Provincia)) {
                            $prov = Provincia::find($pedido->ID_Provincia);
                            $provinciaName = $prov ? $prov->No_Provincia : null;
                        }
                        if (isset($pedido->Nu_Como_Entero_Empresa)) {
                            $nuComoEnteroEmpresa = $pedido->Nu_Como_Entero_Empresa;
                        }
                    }
                }
            } elseif ($servicioNombre && strtolower($servicioNombre) === 'consolidado') {
                if (method_exists($cliente, 'resolveEntidad')) {
                    $ent = $cliente->resolveEntidad();
                    if ($ent) {
                        $provinciaName = $ent->provincia->No_Provincia ?? null;
                        if (isset($ent->Nu_Como_Entero_Empresa)) {
                            $nuComoEnteroEmpresa = $ent->Nu_Como_Entero_Empresa;
                        }
                    }
                }
                if (!$provinciaName) {
                    $cotizacionQuery = DB::table('contenedor_consolidado_cotizacion as CC')
                        ->join('carga_consolidada_contenedor as C', 'C.id', '=', 'CC.id_contenedor')
                        ->whereIn('CC.organizacion_id', $this->organizacionIdsUsuarioActual())
                        ->whereNull('CC.deleted_at')
                        ->whereNotNull('CC.estado_cliente');
                    ClientesVisibility::applyConfirmadoParaBd($cotizacionQuery, 'CC');
                    ClientesVisibility::applyMatchCliente($cotizacionQuery, $cliente, 'CC');
                    $cotizacion = $cotizacionQuery
                        ->select('CC.*')
                        ->orderBy('CC.fecha', 'asc')
                        ->orderByRaw('CAST(C.carga AS UNSIGNED)')
                        ->first();
                    if ($cotizacion && isset($cotizacion->id_usuario)) {
                        $usuario = Usuario::find($cotizacion->id_usuario);
                        if ($usuario) {
                            $usuarioProvinciaId = $usuario->ID_Provincia ?? ($usuario->provincia_id ?? null);
                            if ($usuarioProvinciaId) {
                                $prov = Provincia::find($usuarioProvinciaId);
                                $provinciaName = $prov ? $prov->No_Provincia : null;
                            }
                        }
                    }
                }
                if (!$provinciaName || empty($nuComoEnteroEmpresa)) {
                    $user = \App\Helpers\UserLookupHelper::findUserByContact(
                        $cliente->correo ?? null,
                        $cliente->telefono ?? null,
                        $cliente->documento ?? null,
                        (int) $cliente->getAttribute('organizacion_id') ?: null
                    );
                    if ($user) {
                        if (!$provinciaName) {
                            $userProvinciaId = $user->provincia_id ?? ($user->idcity ?? null);
                            if ($userProvinciaId) {
                                $prov = Provincia::find($userProvinciaId);
                                $provinciaName = $prov ? $prov->No_Provincia : null;
                            }
                        }
                        if (empty($nuComoEnteroEmpresa) && isset($user->no_como_entero)) {
                            $nuComoEnteroEmpresa = $user->no_como_entero;
                        }
                        if (isset($user->no_otros_como_entero_empresa)) {
                            $nuOtrosComoEnteroEmpresa = $user->no_otros_como_entero_empresa;
                        }
                    }
                }
            } else {
                if (method_exists($cliente, 'resolveEntidad')) {
                    $ent = $cliente->resolveEntidad();
                    if ($ent) {
                        $provinciaName = $ent->provincia->No_Provincia ?? null;
                        if (isset($ent->Nu_Como_Entero_Empresa)) {
                            $nuComoEnteroEmpresa = $ent->Nu_Como_Entero_Empresa;
                        }
                    }
                }
            }
        } catch (\Exception $e) {
            Log::warning('getProvinciaYOrigenParaCliente: ' . $e->getMessage());
        }

        $primaryCode = $cliente->No_Como_Entero_Empresa ?? ($nuComoEnteroEmpresa ?? null);
        $no_otros_val = $cliente->No_Otros_Como_Entero_Empresa ?? null;
        if (isset($ent) && isset($ent->No_Otros_Como_Entero_Empresa)) {
            $no_otros_val = $no_otros_val ?? $ent->No_Otros_Como_Entero_Empresa;
        }
        $no_otros_val = $no_otros_val ?? $nuOtrosComoEnteroEmpresa ?? null;

        $sourceMap = \App\Support\Register\ComoEnteroCatalog::labels();
        $origen = null;
        if ($primaryCode !== null && $primaryCode !== '') {
            $codeInt = (int) $primaryCode;
            if (\App\Support\Register\ComoEnteroCatalog::requiresOtrosText($codeInt) && !empty($no_otros_val)) {
                $origen = $no_otros_val;
            } elseif (isset($sourceMap[$codeInt])) {
                $origen = $sourceMap[$codeInt];
            } else {
                $origen = $primaryCode;
            }
        }

        return [
            'provincia' => $provinciaName ?? ($cliente->provincia ?? null),
            'origen' => $origen
        ];
    }

    /**
     * Primer servicio + categoría a partir de servicios ya cargados en lote.
     */
    private function primerServicioDesdeLote(array $servicios): ?array
    {
        if ($servicios === []) {
            return null;
        }

        $first = $servicios[0];
        return [
            'servicio' => $first['servicio'] ?? null,
            'fecha' => $first['fecha'] ?? null,
            'categoria' => $this->determinarCategoriaCliente($servicios),
            'detalle' => $first['detalle'] ?? null,
            'carga' => $first['carga'] ?? null,
        ];
    }

    /**
     * @param  iterable  $clientes
     * @return array<int, object>
     */
    private function resolverEntidadesPorClientes($clientes): array
    {
        // Las entidades de cursos son solo de la org 1: no cruzarlas con clientes de otras organizaciones.
        $clientes = collect($clientes)
            ->filter(function ($cliente) {
                return $cliente->perteneceOrgCursos();
            })
            ->values()
            ->all();

        $telefonos = [];
        $telefonosClean = [];
        $documentos = [];
        $correos = [];
        foreach ($clientes as $cliente) {
            if (!empty($cliente->telefono)) {
                $telefonos[] = $cliente->telefono;
                $clean = preg_replace('/[^0-9]/', '', $cliente->telefono);
                if ($clean !== '') {
                    $telefonosClean[] = $clean;
                }
            }
            if (!empty($cliente->documento)) {
                $documentos[] = $cliente->documento;
            }
            if (!empty($cliente->correo)) {
                $correos[] = $cliente->correo;
            }
        }

        $telefonos = array_values(array_unique($telefonos));
        $telefonosClean = array_values(array_unique($telefonosClean));
        $documentos = array_values(array_unique($documentos));
        $correos = array_values(array_unique($correos));

        if ($telefonos === [] && $documentos === [] && $correos === []) {
            return [];
        }

        $rows = DB::table('entidad as e')
            ->leftJoin('provincia as p', 'p.ID_Provincia', '=', 'e.ID_Provincia')
            ->where(function ($q) use ($telefonos, $telefonosClean, $documentos, $correos) {
                if ($telefonos !== []) {
                    $q->orWhereIn('e.Nu_Celular_Entidad', $telefonos);
                }
                foreach ($telefonosClean as $clean) {
                    $q->orWhereRaw('REPLACE(REPLACE(TRIM(e.Nu_Celular_Entidad), " ", ""), "-", "") LIKE ?', ['%' . $clean . '%']);
                }
                if ($documentos !== []) {
                    $q->orWhereIn('e.Nu_Documento_Identidad', $documentos);
                }
                if ($correos !== []) {
                    $q->orWhere(function ($q2) use ($correos) {
                        $q2->whereNotNull('e.Txt_Email_Entidad')
                            ->where('e.Txt_Email_Entidad', '!=', '')
                            ->whereIn('e.Txt_Email_Entidad', $correos);
                    });
                }
            })
            ->select('e.*', 'p.No_Provincia')
            ->get();

        $map = [];
        foreach ($clientes as $cliente) {
            $telClean = !empty($cliente->telefono) ? preg_replace('/[^0-9]/', '', $cliente->telefono) : '';
            foreach ($rows as $ent) {
                $match = false;
                if (!empty($cliente->telefono) && (string) $ent->Nu_Celular_Entidad === (string) $cliente->telefono) {
                    $match = true;
                }
                if (!$match && $telClean !== '') {
                    $entClean = preg_replace('/[^0-9]/', '', (string) ($ent->Nu_Celular_Entidad ?? ''));
                    if ($entClean !== '' && str_contains($entClean, $telClean)) {
                        $match = true;
                    }
                }
                if (!$match && !empty($cliente->documento) && (string) $ent->Nu_Documento_Identidad === (string) $cliente->documento) {
                    $match = true;
                }
                if (!$match && !empty($cliente->correo) && (string) $ent->Txt_Email_Entidad === (string) $cliente->correo) {
                    $match = true;
                }
                if ($match) {
                    $map[$cliente->id] = $ent;
                    break;
                }
            }
        }

        return $map;
    }

    /**
     * @param  array<int, int>  $clienteIds
     * @return array<int, object>
     */
    private function primerPedidoCursoPorClienteIds(array $clienteIds): array
    {
        if ($clienteIds === []) {
            return [];
        }

        $rows = DB::table('pedido_curso as pc')
            ->join('entidad as e', 'pc.ID_Entidad', '=', 'e.ID_Entidad')
            ->where('pc.Nu_Estado', 2)
            ->whereIn('pc.id_cliente', $clienteIds)
            ->select('pc.id_cliente', 'e.ID_Provincia', 'e.Nu_Como_Entero_Empresa', 'e.Fe_Registro')
            ->orderBy('e.Fe_Registro', 'asc')
            ->get();

        $map = [];
        foreach ($rows as $row) {
            if (!isset($map[$row->id_cliente])) {
                $map[$row->id_cliente] = $row;
            }
        }

        return $map;
    }

    /**
     * @param  array<int, int>  $clienteIds
     * @return array<int, \App\Models\Usuario|null>
     */
    private function usuariosPrimeraCotizacionPorClienteIds(array $clienteIds): array
    {
        if ($clienteIds === []) {
            return [];
        }

        $query = DB::table('contenedor_consolidado_cotizacion as ccc')
            ->whereIn('ccc.id_cliente', $clienteIds)
            ->whereNotNull('ccc.estado_cliente')
            ->whereNull('ccc.deleted_at')
            ->where('ccc.estado_cotizador', 'CONFIRMADO')
            ->orderBy('ccc.fecha', 'asc')
            ->select('ccc.id_cliente', 'ccc.id_usuario');

        $firstUserId = [];
        foreach ($query->get() as $row) {
            if (!isset($firstUserId[$row->id_cliente])) {
                $firstUserId[$row->id_cliente] = $row->id_usuario;
            }
        }

        $userIds = array_values(array_filter($firstUserId));
        $usuarios = $userIds === []
            ? collect()
            : Usuario::whereIn('ID_Usuario', $userIds)->get()->keyBy('ID_Usuario');

        $map = [];
        foreach ($firstUserId as $clienteId => $userId) {
            $map[$clienteId] = $usuarios->get($userId);
        }

        return $map;
    }

    /**
     * Transformar datos de clientes para la respuesta
     */
    private function transformarDatosClientes($clientes, $serviciosPorCliente)
    {
        $datosTransformados = [];
        $clientesList = collect($clientes)->values();
        $entidadesPorCliente = $this->resolverEntidadesPorClientes($clientesList);

        $cursoIds = [];
        $consolidadoIds = [];
        $contacts = [];
        foreach ($clientesList as $cliente) {
            $tipo = strtolower((string) (($serviciosPorCliente[$cliente->id][0]['servicio'] ?? '')));
            if ($tipo === 'curso') {
                $cursoIds[] = $cliente->id;
            } elseif ($tipo === 'consolidado') {
                $consolidadoIds[] = $cliente->id;
            }
            $contacts[$cliente->id] = [
                'correo' => $cliente->correo ?? null,
                'telefono' => $cliente->telefono ?? null,
                'documento' => $cliente->documento ?? null,
                'organizacion_id' => (int) $cliente->getAttribute('organizacion_id') ?: null,
            ];
        }

        $pedidosPorCliente = $this->primerPedidoCursoPorClienteIds($cursoIds);
        $usuariosCotizacion = $this->usuariosPrimeraCotizacionPorClienteIds($consolidadoIds);
        $usersPorCliente = \App\Helpers\UserLookupHelper::findUsersIndexedByContact($contacts);

        $provinciaIds = [];
        foreach ($entidadesPorCliente as $ent) {
            if (!empty($ent->ID_Provincia)) {
                $provinciaIds[] = $ent->ID_Provincia;
            }
        }
        foreach ($pedidosPorCliente as $pedido) {
            if (!empty($pedido->ID_Provincia)) {
                $provinciaIds[] = $pedido->ID_Provincia;
            }
        }
        foreach ($usuariosCotizacion as $usuario) {
            if (!$usuario) {
                continue;
            }
            $pid = $usuario->ID_Provincia ?? ($usuario->provincia_id ?? null);
            if ($pid) {
                $provinciaIds[] = $pid;
            }
        }
        foreach ($usersPorCliente as $user) {
            if (!$user) {
                continue;
            }
            $pid = $user->provincia_id ?? ($user->idcity ?? null);
            if ($pid) {
                $provinciaIds[] = $pid;
            }
        }
        $provincias = $provinciaIds === []
            ? collect()
            : Provincia::whereIn('ID_Provincia', array_values(array_unique($provinciaIds)))->get()->keyBy('ID_Provincia');

        foreach ($clientesList as $cliente) {
            $servicios = $serviciosPorCliente[$cliente->id] ?? [];
            $categoria = $this->determinarCategoriaCliente($servicios);
            $primerServicio = !empty($servicios) ? $servicios[0] : null;
            //if $primerServicio is null, then continue
            if ($primerServicio === null) {
                continue;
            }
            $provinciaName = null;
            $nuComoEnteroEmpresa = null;
            $nuOtrosComoEnteroEmpresa = null;
            $ent = $entidadesPorCliente[$cliente->id] ?? null;
            $servicioNombre = $primerServicio['servicio'] ?? null;

            try {
                if ($ent) {
                    $provinciaName = $ent->No_Provincia ?? null;
                    if (isset($ent->Nu_Como_Entero_Empresa)) {
                        $nuComoEnteroEmpresa = $ent->Nu_Como_Entero_Empresa;
                    }
                }

                if ($servicioNombre && strtolower($servicioNombre) === 'curso') {
                    if (!$provinciaName) {
                        $pedido = $pedidosPorCliente[$cliente->id] ?? null;
                        if ($pedido) {
                            if (!empty($pedido->ID_Provincia)) {
                                $prov = $provincias->get($pedido->ID_Provincia);
                                $provinciaName = $prov ? $prov->No_Provincia : null;
                            }
                            if (isset($pedido->Nu_Como_Entero_Empresa)) {
                                $nuComoEnteroEmpresa = $pedido->Nu_Como_Entero_Empresa;
                            }
                        }
                    }
                } elseif ($servicioNombre && strtolower($servicioNombre) === 'consolidado') {
                    if (!$provinciaName) {
                        $usuario = $usuariosCotizacion[$cliente->id] ?? null;
                        if ($usuario) {
                            $usuarioProvinciaId = $usuario->ID_Provincia ?? ($usuario->provincia_id ?? null);
                            if ($usuarioProvinciaId) {
                                $prov = $provincias->get($usuarioProvinciaId);
                                $provinciaName = $prov ? $prov->No_Provincia : null;
                            }
                        }
                    }

                    if (!$provinciaName || empty($nuComoEnteroEmpresa)) {
                        $user = $usersPorCliente[$cliente->id] ?? null;
                        if ($user) {
                            if (!$provinciaName) {
                                $userProvinciaId = $user->provincia_id ?? ($user->idcity ?? null);
                                if ($userProvinciaId) {
                                    $prov = $provincias->get($userProvinciaId);
                                    $provinciaName = $prov ? $prov->No_Provincia : null;
                                }
                            }
                            if (empty($nuComoEnteroEmpresa) && isset($user->no_como_entero)) {
                                $nuComoEnteroEmpresa = $user->no_como_entero;
                            }
                            if (empty($nuOtrosComoEnteroEmpresa) && isset($user->no_otros_como_entero_empresa)) {
                                $nuOtrosComoEnteroEmpresa = $user->no_otros_como_entero_empresa;
                            }
                        }
                    }
                }
            } catch (\Exception $e) {
                Log::warning('transformarDatosClientes: error resolviendo entidad para cliente ' . $cliente->id . ' - ' . $e->getMessage());
            }

            // preparar y mapear campos de empresa para el listado
            $primaryCode = $cliente->No_Como_Entero_Empresa ?? ($nuComoEnteroEmpresa ?? null);
            $no_otros_val = $cliente->No_Otros_Como_Entero_Empresa ?? null;
            try {
                if (empty($no_otros_val) && isset($ent) && isset($ent->No_Otros_Como_Entero_Empresa)) {
                    $no_otros_val = $ent->No_Otros_Como_Entero_Empresa;
                }
                // fallback a users para consolidado si aún no hay valores
                if (empty($no_otros_val) && !empty($nuOtrosComoEnteroEmpresa)) {
                    $no_otros_val = $nuOtrosComoEnteroEmpresa;
                }
            } catch (\Exception $e) {
                // ignore
            }

            $sourceMap = \App\Support\Register\ComoEnteroCatalog::labels();

            $no_como_entero_final = null;
            if (!is_null($primaryCode) && $primaryCode !== '') {
                $codeInt = (int) $primaryCode;
                if (\App\Support\Register\ComoEnteroCatalog::requiresOtrosText($codeInt) && empty($no_otros_val) && $ent && !empty($ent->No_Otros_Como_Entero_Empresa)) {
                    $no_otros_val = $ent->No_Otros_Como_Entero_Empresa;
                }

                if (\App\Support\Register\ComoEnteroCatalog::requiresOtrosText($codeInt) && !empty($no_otros_val)) {
                    $no_como_entero_final = $no_otros_val;
                } elseif (isset($sourceMap[$codeInt])) {
                    $no_como_entero_final = $sourceMap[$codeInt];
                } else {
                    $no_como_entero_final = $primaryCode;
                }
            }

            $datosTransformados[] = [
                    'id' => $cliente->id,
                    'nombre' => $cliente->nombre,
                    'documento' => $cliente->documento,
                    'correo' => $cliente->correo,
                    'telefono' => $cliente->telefono,
                    'provincia' => $provinciaName ?? ($cliente->provincia ?? null),
                    'origen' => $no_como_entero_final,
                    'fecha' => $cliente->fecha ? $cliente->fecha->format('d/m/Y') : null,
                'tiene_cuenta_portal' => ($usersPorCliente[$cliente->id] ?? null) !== null,
                'categoria' => $categoria,
                'primer_servicio' => $primerServicio ? [
                    'servicio' => $primerServicio['servicio'],
                    'detalle' => $primerServicio['detalle'] ?? null,
                    'carga' => $primerServicio['carga'] ?? null,
                    'fecha' => Carbon::parse($primerServicio['fecha'])->format('d/m/Y'),
                    'categoria' => $categoria
                ] : null,
                'total_servicios' => count($servicios),
                'servicios' => collect($servicios)->map(function ($servicio) use ($categoria) {
                    return [
                        'servicio' => $servicio['servicio'],
                        'detalle' => $servicio['detalle'] ?? null,
                        'carga' => $servicio['carga'] ?? null,
                        'fecha' => Carbon::parse($servicio['fecha'])->format('d/m/Y'),
                        'categoria' => $categoria
                    ];
                })->values()->all(),
            ];
        }
        
        return $datosTransformados;
    }

    /**
     * Obtener estadísticas para el header de la tabla
     */
    private function obtenerEstadisticasHeader(Request $request)
    {
        $queryBase = Cliente::query();
        $this->aplicarFiltros($queryBase, $request);

        $filtroCategoria = $request->has('categoria') && !empty($request->categoria) && $request->categoria != 'todos'
            ? $request->categoria : null;

        if ($filtroCategoria) {
            $queryBase->porCategoria($filtroCategoria);
        }

        // Quitar ORDER BY para conteos/subconsultas
        $queryIds = (clone $queryBase)->reorder()->select('clientes.id');

        $totalClientes = (clone $queryBase)->reorder()->count('clientes.id');

        if ($totalClientes === 0) {
            return [
                'total_clientes' => ['value' => 0, 'label' => 'Clientes'],
                'total_clientes_curso' => ['value' => 0, 'label' => 'Curso'],
                'total_clientes_consolidado' => ['value' => 0, 'label' => 'Consolidado'],
            ];
        }

        // Fecha mínima de CURSO por cliente
        $minCurso = DB::table('pedido_curso as pc')
            ->join('entidad as e', 'pc.ID_Entidad', '=', 'e.ID_Entidad')
            ->where('pc.Nu_Estado', 2)
            ->whereNotNull('pc.id_cliente')
            ->groupBy('pc.id_cliente')
            ->select('pc.id_cliente', DB::raw('MIN(pc.Fe_Registro) as min_curso'));

        // Fecha mínima de CONSOLIDADO por cliente (solo confirmados)
        $minConsolidado = DB::table('contenedor_consolidado_cotizacion as ccc')
            ->whereIn('ccc.organizacion_id', $this->organizacionIdsUsuarioActual())
            ->whereNull('ccc.deleted_at')
            ->whereNotNull('ccc.id_cliente');
        ClientesVisibility::applyConfirmadoParaBd($minConsolidado, 'ccc');
        $minConsolidado
            ->groupBy('ccc.id_cliente')
            ->select('ccc.id_cliente', DB::raw('MIN(ccc.fecha) as min_consolidado'));

        // Contar primer servicio por tipo comparando fechas mínimas
        $stats = DB::query()
            ->fromSub($queryIds, 'fc')
            ->leftJoinSub($minCurso, 'mc', function ($join) {
                $join->on('mc.id_cliente', '=', 'fc.id');
            })
            ->leftJoinSub($minConsolidado, 'mco', function ($join) {
                $join->on('mco.id_cliente', '=', 'fc.id');
            })
            ->selectRaw('SUM(CASE WHEN mc.min_curso IS NOT NULL AND (mco.min_consolidado IS NULL OR mc.min_curso <= mco.min_consolidado) THEN 1 ELSE 0 END) as curso_first')
            ->selectRaw('SUM(CASE WHEN mco.min_consolidado IS NOT NULL AND (mc.min_curso IS NULL OR mco.min_consolidado < mc.min_curso) THEN 1 ELSE 0 END) as consolidado_first')
            ->first();

        return [
            'total_clientes' => ['value' => (int) $totalClientes, 'label' => 'Clientes'],
            'total_clientes_curso' => ['value' => (int) ($stats->curso_first ?? 0), 'label' => 'Curso'],
            'total_clientes_consolidado' => ['value' => (int) ($stats->consolidado_first ?? 0), 'label' => 'Consolidado'],
        ];
    }

    /**
     * Obtener estadísticas del header para un contenedor específico
     */
    public function getClientesHeader($idContenedor)
    {
        try {
            // Consulta para cbm_total_china usando DISTINCT para evitar duplicación
            $cbmTotalChina = DB::table('contenedor_consolidado_cotizacion_proveedores as cccp')
                ->join('contenedor_consolidado_cotizacion as cc', 'cccp.id_cotizacion', '=', 'cc.id')
                ->where('cccp.id_contenedor', $idContenedor)
                ->where('cccp.estados_proveedor', 'LOADED')
                ->where('cc.estado_cotizador', 'CONFIRMADO')
                ->whereNull('cc.deleted_at')
                ->sum('cccp.cbm_total_china');

            // Subconsulta para cbm_total
            $cbmTotal = DB::table('contenedor_consolidado_cotizacion_proveedores')
                ->where('id_contenedor', $idContenedor)
                ->whereIn('id_cotizacion', function ($query) {
                    $query->select('id')
                        ->from('contenedor_consolidado_cotizacion')
                        ->where('estado_cotizador', 'CONFIRMADO')
                        ->whereNull('deleted_at');
                })
                ->sum('cbm_total');

            // Subconsulta para total_logistica
            $totalLogistica = DB::table('contenedor_consolidado_cotizacion')
                ->whereIn('id', function ($query) use ($idContenedor) {
                    $query->select(DB::raw('DISTINCT id_cotizacion'))
                        ->from('contenedor_consolidado_cotizacion_proveedores')
                        ->where('id_contenedor', $idContenedor);
                })
                ->where('estado_cotizador', 'CONFIRMADO')
                ->whereNull('deleted_at')
                ->whereIn('id', function ($query) use ($idContenedor) {
                    $query->select('id_cotizacion')
                        ->from('contenedor_consolidado_cotizacion_proveedores')
                        ->where('id_contenedor', $idContenedor)
                        ->where('estados_proveedor', 'LOADED');
                })
                ->sum('monto');

            // Subconsulta para total_fob
            $totalFob = DB::table('contenedor_consolidado_cotizacion')
                ->whereIn('id', function ($query) use ($idContenedor) {
                    $query->select(DB::raw('DISTINCT id_cotizacion'))
                        ->from('contenedor_consolidado_cotizacion_proveedores')
                        ->where('id_contenedor', $idContenedor);
                })
                ->where('estado_cotizador', 'CONFIRMADO')
                ->whereNull('deleted_at')
                ->whereIn('id', function ($query) use ($idContenedor) {
                    $query->select('id_cotizacion')
                        ->from('contenedor_consolidado_cotizacion_proveedores')
                        ->where('id_contenedor', $idContenedor)
                        ->where('estados_proveedor', 'LOADED');
                })
                ->sum('valor_doc');

            // Subconsulta para total_qty_items
            $totalQtyItems = DB::table('contenedor_consolidado_cotizacion')
                ->whereIn('id', function ($query) use ($idContenedor) {
                    $query->select(DB::raw('DISTINCT id_cotizacion'))
                        ->from('contenedor_consolidado_cotizacion_proveedores')
                        ->where('id_contenedor', $idContenedor);
                })
                ->where('estado_cotizador', 'CONFIRMADO')
                ->whereNull('deleted_at')
                ->sum('qty_item');

            // Subconsulta para total_logistica_pagado
            $totalLogisticaPagado = DB::table('contenedor_consolidado_cotizacion_coordinacion_pagos')
                ->join('pagos_concept', 'contenedor_consolidado_cotizacion_coordinacion_pagos.id_concept', '=', 'pagos_concept.id')
                ->where('contenedor_consolidado_cotizacion_coordinacion_pagos.id_contenedor', $idContenedor)
                ->where('pagos_concept.name', 'LOGISTICA')
                ->sum('contenedor_consolidado_cotizacion_coordinacion_pagos.monto');

            // Obtener carga del contenedor
            $carga = DB::table('contenedor_consolidado')
                ->where('id', $idContenedor)
                ->value('carga');

            // Obtener bl_file_url y lista_empaque_file_url del contenedor
            $contenedorInfo = DB::table('contenedor_consolidado')
                ->where('id', $idContenedor)
                ->select('bl_file_url', 'lista_embarque_url')
                ->first();

            // Obtener total de impuestos
            $totalImpuestos = DB::table('contenedor_consolidado_cotizacion')
                ->where('estado_cotizador', 'CONFIRMADO')
                ->where('id_contenedor', $idContenedor)
                ->whereNull('deleted_at')
                ->sum('impuestos');

            return [
                'cbm_total_china' => $cbmTotalChina,
                'cbm_total' => $cbmTotal,
                'cbm_total_pendiente' => 0, // No se calcula en el original
                'total_logistica' => $totalLogistica,
                'total_logistica_pagado' => round($totalLogisticaPagado, 2),
                'qty_items' => $totalQtyItems,
                'bl_file_url' => $contenedorInfo ? $contenedorInfo->bl_file_url : '',
                'carga' => $carga ?: '',
                'lista_embarque_url' => $contenedorInfo ? $contenedorInfo->lista_embarque_url : '',
                'total_fob' => $totalFob,
                'total_impuestos' => $totalImpuestos
            ];

        } catch (\Exception $e) {
            Log::error('Error en getClientesHeader: ' . $e->getMessage());
            return [
                'status' => "error",
                'error' => true,
                "data" => [
                    'cbm_total_china' => 0,
                    'cbm_total_pendiente' => 0,
                    'total_logistica' => 0,
                    'total_logistica_pagado' => 0,
                    'qty_items' => 0,
                    'cbm_total' => 0,
                    'total_fob' => 0,
                    'total_impuestos' => 0,
                    'bl_file_url' => '',
                    'carga' => '',
                    'lista_embarque_url' => '',
                    'total_fob' => 0,
                    'total_impuestos' => 0
                ]
            ];
        }
    }
} 