<?php

namespace App\Http\Controllers\CargaConsolidada;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tymon\JWTAuth\Facades\JWTAuth;
use Exception;
use App\Exceptions\ChinaBillingException;
use App\Services\CargaConsolidada\CustomersHeadersService;
use App\Models\Usuario;
use App\Services\ChinaReception\ChinaCargoService;
use App\Services\ChinaReception\ChinaReceptionService;
use App\Support\CargaConsolidada\ClientesVisibility;

/**
 * Vista global Customers (Almacén China): embarcados de todos los consolidados.
 */
class CustomersController extends Controller
{
    private $tableCotizacion = 'contenedor_consolidado_cotizacion';
    private $tableProveedor = 'contenedor_consolidado_cotizacion_proveedores';
    private $tableContenedor = 'carga_consolidada_contenedor';
    private $tablePais = 'pais';

    public function __construct(private readonly ChinaReceptionService $reception, private readonly ChinaCargoService $cargo)
    {
    }

    /**
     * GET /carga-consolidada/customers
     */
    public function index(Request $request)
    {
        try {
            $user = JWTAuth::parseToken()->authenticate();
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Usuario no autenticado',
                ], 401);
            }

            $orgIds = $user->organizacionesPermitidas();
            if (empty($orgIds)) {
                return response()->json([
                    'success' => true,
                    'data' => [],
                    'pagination' => $this->emptyPagination(),
                    'headers' => $this->emptyHeaders(),
                    'paises' => [],
                    'cargas' => [],
                    'tabs' => ['pending' => 0, 'completed' => 0],
                ]);
            }

            $page = max(1, (int) $request->input('currentPage', $request->input('page', 1)));
            $perPage = (int) $request->input('itemsPerPage', $request->input('limit', 20));
            if (!in_array($perPage, [5, 10, 20, 50, 100], true)) {
                $perPage = 20;
            }
            $search = trim((string) $request->input('search', ''));
            $idPais = $request->input('id_pais', $request->input('pais'));
            $estadoChina = $request->input('estado_china', 'todos');
            $fechaInicio = $request->input('fecha_inicio', $request->input('start_date'));
            $fechaFin = $request->input('fecha_fin', $request->input('end_date'));

            // Dentro de un consolidado (abierto o embarcado) se listan solo sus clientes.
            $idContenedor = (int) $request->input('id_contenedor', 0);
            $idCarga = $idContenedor > 0 ? 0 : (int) $request->input('id_carga', 0);
            $medido = $request->input('medido');
            $container = $idContenedor > 0 ? $this->cargo->detail($idContenedor, $orgIds) : null;

            $baseQuery = $this->baseCustomersQuery($orgIds, $idContenedor);
            $this->applyCustomersFilters($baseQuery, $search, $idPais, $estadoChina, null, $fechaInicio, $fechaFin);
            if ($idCarga > 0) {
                $baseQuery->where('CC.id_contenedor', $idCarga);
            }
            if (in_array($medido, ['si', 'no'], true)) {
                $baseQuery->whereExists(function ($sub) use ($medido) {
                    $sub->select(DB::raw(1))->from($this->tableProveedor . ' as PRM')->whereColumn('PRM.id_cotizacion', 'CC.id');
                    $this->applyMeasured($sub, $medido, 'PRM.');
                });
            }

            // Pending / Completed se calcula (no es un estado guardado): por eso se pagina sobre los ids ya clasificados.
            $allIds = $baseQuery->orderBy('CC.id', 'desc')->pluck('CC.id')->map(function ($id) {
                return (int) $id;
            });
            $missing = $this->reception->missingByQuote($allIds->all());
            [$completed, $pending] = $allIds->partition(function ($id) use ($missing) {
                return ChinaReceptionService::customerComplete($missing[$id] ?? []);
            });
            $tabs = ['pending' => $pending->count(), 'completed' => $completed->count()];
            $tab = $request->input('tab');
            $visibleIds = $tab === 'completed' ? $completed : ($tab === 'pending' ? $pending : $allIds);
            $cotizacionesPage = new LengthAwarePaginator($visibleIds->forPage($page, $perPage)->values(), $visibleIds->count(), $perPage, $page);
            $ids = $cotizacionesPage->items();

            // Los totales no dependen de la pestaña ni de los filtros.
            $headers = $container ? (new CustomersHeadersService())->buildForContenedor($idContenedor) : $this->buildHeaders($orgIds);
            $paises = $this->buildPaises($orgIds);
            $cargas = $container ? [] : $this->buildCargas($orgIds);

            if (empty($ids)) {
                return response()->json([
                    'success' => true,
                    'data' => [],
                    'pagination' => [
                        'current_page' => $cotizacionesPage->currentPage(),
                        'last_page' => $cotizacionesPage->lastPage(),
                        'per_page' => $cotizacionesPage->perPage(),
                        'total' => $cotizacionesPage->total(),
                        'from' => $cotizacionesPage->firstItem(),
                        'to' => $cotizacionesPage->lastItem(),
                    ],
                    'headers' => $headers,
                    'paises' => $paises,
                    'cargas' => $cargas,
                    'tabs' => $tabs,
                    'container' => $container,
                ]);
            }

            $rows = DB::table($this->tableCotizacion . ' as CC')
                ->leftJoin($this->tableContenedor . ' as CONT', 'CONT.id', '=', 'CC.id_contenedor')
                ->leftJoin($this->tablePais . ' as P', 'P.ID_Pais', '=', 'CONT.id_pais')
                ->select([
                    'CC.id',
                    'CC.uuid',
                    'CC.nombre',
                    'CC.telefono',
                    'CC.id_contenedor',
                    'CC.estado_cotizador',
                    'CONT.carga',
                    'CONT.f_inicio',
                    'CONT.estado_china as contenedor_estado_china',
                    'CONT.id_pais',
                    'P.No_Pais as pais',
                ])
                ->whereIn('CC.id', $ids)
                ->get()
                ->keyBy('id');

            // Orden fijo: sin él, al guardar un proveedor MySQL lo puede devolver en otra posición.
            $proveedoresQuery = DB::table($this->tableProveedor)
                ->whereIn('id_cotizacion', $ids)
                ->orderBy('id')
                ->select([
                    'id',
                    'id_cotizacion',
                    'qty_box',
                    'qty_pallet_china',
                    'peso',
                    'peso_china',
                    'cbm_total',
                    'cbm_imo',
                    'cbm_total_china',
                    'supplier',
                    'code_supplier',
                    'estados_proveedor',
                    'estados',
                    'supplier_phone',
                    'qty_box_china',
                    'products',
                    'arrive_date_china',
                    'arrive_date',
                ]);

            $estadosProveedor = \App\Support\CargaConsolidada\FiltroEstadoProveedor::valores($estadoChina);
            if ($estadosProveedor !== []) {
                $proveedoresQuery->whereIn('estados_proveedor', $estadosProveedor);
            }

            if (in_array($medido, ['si', 'no'], true)) {
                $this->applyMeasured($proveedoresQuery, $medido);
            }

            $proveedores = $proveedoresQuery->get()->groupBy('id_cotizacion');

            $data = collect($ids)->map(function ($id) use ($rows, $proveedores, $missing, $search) {
                $item = $rows->get($id);
                if (!$item) {
                    return null;
                }

                $anio = $item->f_inicio ? date('Y', strtotime($item->f_inicio)) : '';
                $cerrado = strtoupper((string) $item->contenedor_estado_china) === 'COMPLETADO';
                $provList = [];
                if (isset($proveedores[$item->id])) {
                    $provList = $this->matchingSuppliers($item, $proveedores[$item->id], $search)->map(function ($p) use ($missing) {
                        return [
                            'id' => $p->id,
                            'id_proveedor' => $p->id,
                            'products' => $p->products,
                            'supplier' => $p->supplier,
                            'code_supplier' => $p->code_supplier,
                            'supplier_phone' => $p->supplier_phone,
                            'qty_box' => $p->qty_box,
                            'qty_box_china' => $p->qty_box_china,
                            'qty_pallet_china' => $p->qty_pallet_china,
                            'cbm_total' => $p->cbm_total,
                            'cbm_imo' => $p->cbm_imo,
                            'cbm_total_china' => $p->cbm_total_china,
                            'peso' => $p->peso,
                            'peso_china' => $p->peso_china,
                            'estados_proveedor' => $p->estados_proveedor,
                            'estados' => $p->estados,
                            'arrive_date_china' => $p->arrive_date_china,
                            'arrive_date' => $p->arrive_date,
                            'missing' => $missing[$p->id_cotizacion][$p->id] ?? [],
                        ];
                    })->values()->all();
                }

                return [
                    'id' => $item->id,
                    'uuid' => $item->uuid,
                    'nombre' => $item->nombre,
                    'telefono' => $item->telefono,
                    'id_contenedor' => $item->id_contenedor,
                    'estado_cotizador' => $item->estado_cotizador,
                    'carga' => $item->carga,
                    'anio' => $anio,
                    'carga_label' => $item->carga !== null && $item->carga !== ''
                        ? '#' . $item->carga . ($anio !== '' ? '-' . $anio : '')
                        : '',
                    'pais' => $item->pais,
                    'id_pais' => $item->id_pais,
                    'contenedor_estado_china' => $item->contenedor_estado_china,
                    'contenedor_cerrado' => $cerrado,
                    'proveedores' => $provList,
                    'total_proveedores' => count($missing[$item->id] ?? []),
                ];
            })->filter()->values();

            return response()->json([
                'success' => true,
                'data' => $data,
                'pagination' => [
                    'current_page' => $cotizacionesPage->currentPage(),
                    'last_page' => $cotizacionesPage->lastPage(),
                    'per_page' => $cotizacionesPage->perPage(),
                    'total' => $cotizacionesPage->total(),
                    'from' => $cotizacionesPage->firstItem(),
                    'to' => $cotizacionesPage->lastItem(),
                ],
                'headers' => $headers,
                'paises' => $paises,
                'cargas' => $cargas,
                'tabs' => $tabs,
                'container' => $container,
            ]);
        } catch (ChinaBillingException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->status);
        } catch (Exception $e) {
            Log::error('Error al obtener customers: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al obtener customers.',
            ], 500);
        }
    }

    /**
     * GET /carga-consolidada/customers/{idCotizacion}/recepcion: panel lateral con todos los proveedores del cliente.
     */
    public function recepcion($idCotizacion)
    {
        try {
            $user = JWTAuth::parseToken()->authenticate();

            return response()->json(['success' => true, 'data' => $this->reception->panel((int) $idCotizacion, $user->organizacionesPermitidas())]);
        } catch (ChinaBillingException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->status);
        } catch (Exception $e) {
            Log::error('Error al obtener la recepción de China: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'No se pudo cargar la recepción.'], 500);
        }
    }

    /**
     * Si la búsqueda coincide con el proveedor y no con el cliente, solo se muestran esos proveedores.
     *
     * @param  \stdClass  $customer
     * @param  \Illuminate\Support\Collection<int, \stdClass>  $suppliers
     * @return \Illuminate\Support\Collection<int, \stdClass>
     */
    private function matchingSuppliers($customer, $suppliers, string $search)
    {
        $contains = function ($values) use ($search) {
            return mb_stripos(implode(' ', $values), $search) !== false;
        };
        if ($search === '' || $contains([$customer->nombre, $customer->telefono, $customer->carga, $customer->pais])) {
            return $suppliers;
        }
        $matches = $suppliers->filter(function ($supplier) use ($contains) {
            return $contains([$supplier->supplier, $supplier->code_supplier, $supplier->products, $supplier->supplier_phone]);
        });

        // MySQL ignora tildes y PHP no: si aquí no coincide ninguno, se muestran todos.
        return $matches->isEmpty() ? $suppliers : $matches->values();
    }

    /** Proveedores con algún dato medido en China (`si`) o sin ninguno (`no`). */
    private function applyMeasured($query, string $medido, string $prefix = ''): void
    {
        $sum = implode(' + ', array_map(function ($column) use ($prefix) {
            return 'COALESCE(' . $prefix . $column . ', 0)';
        }, ['qty_box_china', 'qty_pallet_china', 'cbm_total_china', 'peso_china']));
        $query->whereRaw('(' . $sum . ') ' . ($medido === 'si' ? '> 0' : '= 0'));
    }

    /** GET /carga-consolidada/customers/consolidados/{idContenedor}: datos, BL y documentos del consolidado. */
    public function consolidado($idContenedor)
    {
        return $this->cargoResponse(function (Usuario $user) use ($idContenedor) {
            return $this->cargo->detail((int) $idContenedor, $user->organizacionesPermitidas());
        });
    }

    /** POST /carga-consolidada/customers/consolidados/{idContenedor}/documentos: «Otro documento». */
    public function agregarDocumento(Request $request, $idContenedor)
    {
        $data = $request->validate([
            'label' => ['required', 'string', 'max:60'],
            'file' => ['required', 'file', 'extensions:xls,xlsx,xlsm,csv,pdf,doc,docx,jpg,jpeg,png,zip', 'max:51200'],
        ]);

        return $this->cargoResponse(function (Usuario $user) use ($request, $idContenedor, $data) {
            $this->soloChina($user);

            return $this->cargo->addDocument((int) $idContenedor, trim($data['label']), $request->file('file'), $user->getIdUsuario(), $user->organizacionesPermitidas());
        });
    }

    /** DELETE /carga-consolidada/customers/consolidados/{idContenedor}/documentos/{idDocumento} */
    public function eliminarDocumento($idContenedor, $idDocumento)
    {
        return $this->cargoResponse(function (Usuario $user) use ($idContenedor, $idDocumento) {
            $this->soloChina($user);
            $this->cargo->removeDocument((int) $idContenedor, (int) $idDocumento, $user->organizacionesPermitidas());

            return $this->cargo->detail((int) $idContenedor, $user->organizacionesPermitidas());
        });
    }

    private function soloChina(Usuario $user): void
    {
        if (!Usuario::esRolAlmacenChina($user->getNombreGrupo())) {
            throw new ChinaBillingException('No tienes permiso para los documentos de China.', 403);
        }
    }

    /** GET /carga-consolidada/customers/proveedores/{idProveedor}/shipping-mark: rotulado del proveedor en PDF. */
    public function shippingMark($idProveedor)
    {
        try {
            $user = JWTAuth::parseToken()->authenticate();
            $this->soloChina($user);
            $file = $this->reception->shippingMark((int) $idProveedor, $user->organizacionesPermitidas());

            return response($file['content'], 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="' . $file['name'] . '"',
            ]);
        } catch (ChinaBillingException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->status);
        } catch (\Throwable $e) {
            Log::error('Error al generar el Shipping mark: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'No se pudo generar el Shipping mark.'], 500);
        }
    }

    private function cargoResponse(callable $action)
    {
        try {
            return response()->json(['success' => true, 'data' => $action(JWTAuth::parseToken()->authenticate())]);
        } catch (ChinaBillingException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->status);
        } catch (Exception $e) {
            Log::error('Error en el consolidado de China: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'No se pudo completar la operación.'], 500);
        }
    }

    private function baseCustomersQuery($orgIds, int $idContenedor = 0)
    {
        $query = DB::table($this->tableCotizacion . ' as CC')
            ->join($this->tableContenedor . ' as CONT', 'CONT.id', '=', 'CC.id_contenedor')
            ->leftJoin($this->tablePais . ' as P', 'P.ID_Pais', '=', 'CONT.id_pais')
            ->select(['CC.id'])
            ->whereIn('CONT.organizacion_id', $orgIds)
            ->whereNull('CC.deleted_at')
            ->whereNull('CONT.deleted_at')
            ->whereNull('CC.id_cliente_importacion')
            ->where('CONT.empresa', '!=', 1)
            ->whereExists(function ($sub) {
                $sub->select(DB::raw(1))
                    ->from($this->tableProveedor)
                    ->whereColumn($this->tableProveedor . '.id_cotizacion', 'CC.id');
            });

        ClientesVisibility::applyConfirmadoParaBd($query, 'CC');
        if ($idContenedor > 0) {
            return $query->where('CC.id_contenedor', $idContenedor);
        }
        ClientesVisibility::excludeGraduadosDeCustomers(
            $query,
            'CC',
            'CONT',
            $this->tableProveedor
        );

        return $query;
    }

    /**
     * Mismos filtros de listado y de KPI (país, estado, búsqueda).
     *
     * @param \Illuminate\Database\Query\Builder $query
     * @param string $search
     * @param mixed $idPais
     * @param mixed $estadoChina
     * @param string|null $proveedorEstadoAlias
     * @param mixed $fechaInicio
     * @param mixed $fechaFin
     * @return void
     */
    private function applyCustomersFilters($query, $search, $idPais, $estadoChina, $proveedorEstadoAlias = null, $fechaInicio = null, $fechaFin = null)
    {
        (new CustomersHeadersService())->applyFilters($query, $search, $idPais, $estadoChina, $proveedorEstadoAlias, $fechaInicio, $fechaFin);
    }

    private function buildHeaders($orgIds, $search = '', $idPais = null, $estadoChina = 'todos', $fechaInicio = null, $fechaFin = null)
    {
        return (new CustomersHeadersService())->build($orgIds, $search, $idPais, $estadoChina, $fechaInicio, $fechaFin);
    }

    private function buildPaises($orgIds)
    {
        return DB::table($this->tableContenedor . ' as CONT')
            ->join($this->tablePais . ' as P', 'P.ID_Pais', '=', 'CONT.id_pais')
            ->whereIn('CONT.organizacion_id', $orgIds)
            ->whereNull('CONT.deleted_at')
            ->where('CONT.empresa', '!=', 1)
            ->select(['P.ID_Pais as id', 'P.No_Pais as nombre'])
            ->distinct()
            ->orderBy('P.No_Pais')
            ->get()
            ->values();
    }

    /** Consolidados con clientes en Seguimiento, para el filtro por carga. */
    private function buildCargas($orgIds)
    {
        return $this->baseCustomersQuery($orgIds)
            ->select(['CONT.id', 'CONT.carga', 'CONT.f_inicio', 'CONT.id_pais', 'P.No_Pais as pais'])
            ->distinct()
            ->orderBy('CONT.f_inicio', 'desc')
            ->orderBy('CONT.id', 'desc')
            ->get()
            ->map(function ($carga) {
                $anio = $carga->f_inicio ? date('Y', strtotime($carga->f_inicio)) : '';

                return [
                    'id' => (int) $carga->id,
                    'label' => '#' . $carga->carga . ($anio !== '' ? '-' . $anio : ''),
                    'id_pais' => (int) $carga->id_pais,
                    'pais' => $carga->pais,
                ];
            })
            ->values();
    }

    private function emptyPagination()
    {
        return [
            'current_page' => 1,
            'last_page' => 1,
            'per_page' => 20,
            'total' => 0,
            'from' => 0,
            'to' => 0,
        ];
    }

    private function emptyHeaders()
    {
        return (new CustomersHeadersService())->empty(true);
    }
}
