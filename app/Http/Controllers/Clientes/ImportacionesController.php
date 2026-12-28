<?php

namespace App\Http\Controllers\Clientes;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\CargaConsolidada\Cotizacion;
use Tymon\JWTAuth\Facades\JWTAuth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use App\Traits\FileTrait;
use App\Models\CargaConsolidada\Contenedor;
use App\Models\CargaConsolidada\CotizacionProveedor;
use App\Models\CargaConsolidada\AlmacenInspection;
use App\Models\CargaConsolidada\Pago;
use App\Services\Clientes\SeguimientoImportacionService;

class ImportacionesController extends Controller
{
    use FileTrait;

    /**
     * @OA\Get(
     *     path="/clientes/importaciones/trayecto",
     *     tags={"Importaciones Externo"},
     *     summary="Obtener trayectos de importación",
     *     description="Obtiene la lista de trayectos de importación activos del cliente autenticado",
     *     operationId="getTrayectosExternal",
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(name="per_page", in="query", @OA\Schema(type="integer", default=10)),
     *     @OA\Parameter(name="page", in="query", @OA\Schema(type="integer", default=1)),
     *     @OA\Response(response=200, description="Trayectos obtenidos exitosamente"),
     *     @OA\Response(response=401, description="Usuario no autenticado")
     * )
     */
    public function getTrayectos(Request $request)
    {
        try {
            //get current user whatsapp number from jwt
            $user = JWTAuth::user();
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Usuario no encontrado'
                ], 401);
            }
            $whatsapp = $user->whatsapp;
            $documento = $user->dni;
            $correo = $user->email;
            
            // Limpiar whatsapp para búsqueda (remover espacios, guiones, etc)
            $cleanWhatsapp = preg_replace('/[\s\-\(\)\.\+]/', '', trim($whatsapp));
            //if lenght is 9 remove 51 to cleanWhatsapp
            if (strlen($cleanWhatsapp) == 9) {
                $cleanWhatsapp = preg_replace('/^51/', '', $cleanWhatsapp);
            }
           
            $perPage = $request->input('per_page', 10);
            $page = $request->input('page', 1);

            $trayectos = Cotizacion::with(['contenedor' => function ($query) {
                $query->select('id', 'carga', 'f_puerto', 'f_entrega', 'f_cierre');
            }])
                ->with(['proveedores' => function ($query) {
                    $query->select('id_cotizacion', 'cbm_total', 'qty_box', 'qty_box_china', 'cbm_total_china', 'estados_proveedor');
                }])
                ->where('estado_cotizador', 'CONFIRMADO')
                ->whereNotNull('estado_cliente')
                ->whereNull('id_cliente_importacion')
                ->whereHas('contenedor', function ($query) {
                    $query->whereRaw('CAST(carga AS UNSIGNED) >= 13');
                })
                ->whereHas('proveedores', function ($query) {
                    $query->where(DB::raw('(SELECT COUNT(*) FROM contenedor_consolidado_cotizacion_proveedores WHERE id_cotizacion = id)'), '>', 0);
                })
                ->where(function ($query) use ($cleanWhatsapp, $documento, $correo) {
                    // Usar la misma validación del modelo Cliente (getServiciosAttribute)
                    Log::info('CleanWhatsapp: ' . $cleanWhatsapp);
                    Log::info('Documento: ' . $documento);
                    Log::info('Correo: ' . $correo);
                    // Validar que el teléfono no sea nulo o vacío antes de procesar
                    if (!empty($cleanWhatsapp) && $cleanWhatsapp !== null) {
                        $query->where(DB::raw('REPLACE(TRIM(telefono), " ", "")'), 'LIKE', "%{$cleanWhatsapp}%");
                    }

                  
                    if (!empty($documento) && $documento !== null) {
                        $query->orWhere(function ($q) use ($documento) {
                            $q->whereNotNull('documento')
                                ->where('documento', '!=', '')
                                ->where('documento', $documento);
                        });
                    }

                    // Validar que el correo no sea nulo o vacío antes de procesar
                    if (!empty($correo) && $correo !== null) {
                        $query->orWhere(function ($q) use ($correo) {
                            $q->whereNotNull('correo')
                                ->where('correo', '!=', '')
                                ->where('correo', $correo);
                        });
                    }
                })
                //a where carga >11
                //where not has any row in consolidado_delivery_form_lima_conformidad or consolidado_delivery_form_provincia_conformidad with id_cotizacion
                ->where(DB::raw('(SELECT COUNT(*) FROM consolidado_delivery_form_lima_conformidad WHERE id_cotizacion = id)'), 0)
                ->where(DB::raw('(SELECT COUNT(*) FROM consolidado_delivery_form_province_conformidad WHERE id_cotizacion = id)'), 0)
                ->select('id', 'id_contenedor', 'qty_item', 'volumen_final', 'volumen', 'fob_final', 'logistica_final', 'fob', 'monto', 'estado_cliente', 'uuid', 'impuestos_final', 'impuestos')
                ->orderBy('id', 'desc')
                ->paginate($perPage);

            // Transformar los datos para incluir la información del contenedor
            $trayectosData = $trayectos->getCollection()->map(function ($cotizacion) {

                return [
                    'id' => $cotizacion->uuid,
                    'id_contenedor' => $cotizacion->id_contenedor,
                    'carga' => $cotizacion->contenedor ? $cotizacion->contenedor->carga : null,
                    'fecha_cierre' => $cotizacion->contenedor ? $cotizacion->contenedor->f_cierre : null,
                    'fecha_arribo' => $cotizacion->contenedor ? $cotizacion->contenedor->f_puerto : null,
                    'fecha_entrega' => $cotizacion->contenedor ? $cotizacion->contenedor->f_entrega : null,
                    'qty_box' => $cotizacion->getSumQtyBoxChinaAttribute(),
                    'cbm' => $cotizacion->getSumVolumeFinalAttribute(),
                    'fob' => $cotizacion->fob_final==0||$cotizacion->fob_final==null ? $cotizacion->fob : $cotizacion->fob_final,
                    'logistica' => $cotizacion->logistica_final==0||$cotizacion->logistica_final==null ? $cotizacion->monto : $cotizacion->logistica_final,
                    'impuestos' => $cotizacion->impuestos_final==0||$cotizacion->impuestos_final==null ? $cotizacion->impuestos : $cotizacion->impuestos_final,
                    'estado_cliente' => $cotizacion->estado_cliente,
                    'seguimiento' => null, // Agregar lógica según tu modelo
                    'inspecciones' => null // Agregar lógica según tu modelo
                ];
            });

            return response()->json([
                'success' => true,
                'data' => $trayectosData,
                'pagination' => [
                    'total' => $trayectos->total(),
                    'per_page' => $trayectos->perPage(),
                    'current_page' => $trayectos->currentPage(),
                    'last_page' => $trayectos->lastPage(),
                    'from' => $trayectos->firstItem(),
                    'to' => $trayectos->lastItem()
                ]
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al obtener trayectos: ' . $e->getMessage(),
                'data' => []
            ], 500);
        }
    }

    /**
     * @OA\Get(
     *     path="/clientes/importaciones/entregados",
     *     tags={"Importaciones Externo"},
     *     summary="Obtener importaciones entregadas",
     *     description="Obtiene la lista de importaciones ya entregadas del cliente autenticado",
     *     operationId="getEntregadosExternal",
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(name="per_page", in="query", @OA\Schema(type="integer", default=10)),
     *     @OA\Parameter(name="page", in="query", @OA\Schema(type="integer", default=1)),
     *     @OA\Response(response=200, description="Entregados obtenidos exitosamente"),
     *     @OA\Response(response=401, description="Usuario no autenticado")
     * )
     */
    public function getEntregados(Request $request)
    {
        try {
            //get current user whatsapp number from jwt
            $user = JWTAuth::user();
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Usuario no encontrado'
                ], 401);
            }
            $whatsapp = $user->whatsapp;
            $documento = $user->dni;
            $correo = $user->email;
            
            // Limpiar whatsapp para búsqueda (remover espacios, guiones, etc)
            $cleanWhatsapp = preg_replace('/[\s\-\(\)\.\+]/', '', trim($whatsapp));
            //if lenght is 9 remove 51 to cleanWhatsapp
            if (strlen($cleanWhatsapp) == 9) {
                $cleanWhatsapp = preg_replace('/^51/', '', $cleanWhatsapp);
            }
            Log::info('Whatsapp original: ' . $whatsapp);
            Log::info('Whatsapp limpio: ' . $cleanWhatsapp);
            
            $perPage = $request->input('per_page', 10);
            $page = $request->input('page', 1);

            $trayectos = Cotizacion::with(['contenedor' => function ($query) {
                $query->select('id', 'carga', 'fecha_arribo', 'f_entrega', 'f_cierre', 'f_puerto');
            }])
                ->with(['proveedores' => function ($query) {
                    $query->select('id_cotizacion', 'cbm_total', 'qty_box', 'qty_box_china', 'cbm_total_china', 'estados_proveedor');
                }])
                ->where('estado_cotizador', 'CONFIRMADO')
                ->whereNotNull('estado_cliente')
                ->whereNull('id_cliente_importacion')
                ->where(function ($query) use ($cleanWhatsapp, $documento, $correo) {
                    if (!empty($cleanWhatsapp) && $cleanWhatsapp !== null) {
                        $query->where(DB::raw('REPLACE(TRIM(telefono), " ", "")'), 'LIKE', "%{$cleanWhatsapp}%");
                    }
                    if (!empty($documento) && $documento !== null) {
                        $query->orWhere(function ($q) use ($documento) {
                            $q->whereNotNull('documento')
                                ->where('documento', '!=', '')
                                ->where('documento', $documento);
                        });
                    }
                    if (!empty($correo) && $correo !== null) {
                        $query->orWhere(function ($q) use ($correo) {
                            $q->whereNotNull('correo')
                                ->where('correo', '!=', '')
                                ->where('correo', $correo);
                        });
                    }
                })
                ->where(function ($query) {
                    $query->where(function ($q) {
                        // Condición 1: Tiene conformidades de Lima y Provincia
                        $q->where(DB::raw('(SELECT COUNT(*) FROM consolidado_delivery_form_lima_conformidad WHERE id_cotizacion = id)'), '>', 0)
                          ->where(DB::raw('(SELECT COUNT(*) FROM consolidado_delivery_form_province_conformidad WHERE id_cotizacion = id)'), '>', 0);
                    })
                    ->orWhereHas('contenedor', function ($q) {
                        // Condición 2: La carga es menor a 13
                        $q->whereRaw('CAST(carga AS UNSIGNED) < 13');
                    });
                })
                ->select('id', 'id_contenedor', 'qty_item', 'volumen_final', 'fob_final', 'logistica_final', 'fob', 'monto', 'estado_cliente', 'uuid', 'impuestos_final', 'impuestos')
                ->orderBy('id', 'desc')
                ->paginate($perPage);
            $trayectosData = $trayectos->getCollection()->map(function ($cotizacion) {
                return [
                    'id' => $cotizacion->uuid,
                    'id_contenedor' => $cotizacion->id_contenedor,
                    'carga' => $cotizacion->contenedor ? $cotizacion->contenedor->carga : null,
                    'fecha_cierre' => $cotizacion->contenedor ? $cotizacion->contenedor->f_cierre : null,
                    'fecha_arribo' => $cotizacion->contenedor ? $cotizacion->contenedor->f_puerto : null,
                    'fecha_entrega' => $cotizacion->contenedor ? $cotizacion->contenedor->f_entrega : null,
                    'qty_box' => $cotizacion->getSumQtyBoxChinaAttribute(),
                    'cbm' => $cotizacion->getSumVolumeFinalAttribute(),
                    'fob' => $cotizacion->fob_final ?? $cotizacion->fob,
                    'logistica' => $cotizacion->logistica_final ?? $cotizacion->monto,
                    'impuestos' => $cotizacion->impuestos_final ?? $cotizacion->impuestos,
                    'estado_cliente' => $cotizacion->estado_cliente,
                    'seguimiento' => null, // Agregar lógica según tu modelo
                    'inspecciones' => null // Agregar lógica según tu modelo
                ];
            });

            return response()->json([
                'success' => true,
                'data' => $trayectosData,
                'pagination' => [
                    'total' => $trayectos->total(),
                    'per_page' => $trayectos->perPage(),
                    'current_page' => $trayectos->currentPage(),
                    'last_page' => $trayectos->lastPage(),
                    'from' => $trayectos->firstItem(),
                    'to' => $trayectos->lastItem()
                ]
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al obtener trayectos: ' . $e->getMessage(),
                'data' => []
            ], 500);
        }
    }

    /**
     * @OA\Get(
     *     path="/clientes/importaciones/trayecto/inspeccion/{uuid}",
     *     tags={"Importaciones Externo"},
     *     summary="Obtener inspecciones de una cotización",
     *     description="Obtiene las fotos de inspección de una cotización específica",
     *     operationId="getInspeccionesExternal",
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(name="uuid", in="path", required=true, @OA\Schema(type="string")),
     *     @OA\Response(response=200, description="Inspecciones obtenidas exitosamente"),
     *     @OA\Response(response=401, description="Usuario no autenticado"),
     *     @OA\Response(response=403, description="Sin acceso a esta cotización"),
     *     @OA\Response(response=404, description="Cotización no encontrada")
     * )
     */
    public function getInspecciones(Request $request, $uuid)
    {
        try {
            $user = JWTAuth::user();
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Usuario no encontrado'
                ], 401);
            }

            $whatsapp = $user->whatsapp;
            
            // Limpiar whatsapp para búsqueda (remover espacios, guiones, etc)
            $cleanWhatsapp = preg_replace('/[\s\-\(\)\.\+]/', '', trim($whatsapp));

            // Validar que la cotización pertenece al cliente actual
            $cotizacion = DB::table('contenedor_consolidado_cotizacion as main')
                ->select([
                    'main.*',
                    DB::raw("(
                        SELECT JSON_ARRAYAGG(
                            JSON_OBJECT(
                                'id', docs.id,
                                'file_url', docs.file_url,
                                'folder_name', docs.name,
                                'id_proveedor', docs.id_proveedor
                            )
                        )
                        FROM contenedor_consolidado_cotizacion_documentacion docs
                        WHERE docs.id_cotizacion = main.id
                    ) as files"),
                    DB::raw("(
                        SELECT JSON_ARRAYAGG(
                            JSON_OBJECT(
                                'id', almacen_docs.id,
                                'file_url', almacen_docs.file_path,
                                'folder_name', almacen_docs.file_name,
                                'file_name', almacen_docs.file_name,
                                'id_proveedor', almacen_docs.id_proveedor,
                                'file_ext', almacen_docs.file_ext
                            )
                        )
                        FROM contenedor_consolidado_almacen_documentacion almacen_docs
                        WHERE almacen_docs.id_cotizacion = main.id
                    ) as files_almacen_documentacion"),
                    DB::raw("(
                        SELECT JSON_ARRAYAGG(
                            JSON_OBJECT(
                                'code_supplier', prov.code_supplier,
                                'id', prov.id,
                                'volumen_doc', prov.volumen_doc,
                                'valor_doc', prov.valor_doc,
                                'factura_comercial', prov.factura_comercial,
                                'excel_confirmacion', prov.excel_confirmacion,
                                'packing_list', prov.packing_list
                            )
                        )
                        FROM contenedor_consolidado_cotizacion_proveedores prov
                        WHERE prov.id_cotizacion = main.id
                    ) as providers"),
                    DB::raw("(
                        SELECT JSON_ARRAYAGG(
                            JSON_OBJECT(
                                'id', inspection_docs.id,
                                'file_url', inspection_docs.file_path,
                                'file_name', inspection_docs.file_name,
                                'id_proveedor', inspection_docs.id_proveedor,
                                'file_ext', inspection_docs.file_type
                            )
                        )
                        FROM contenedor_consolidado_almacen_inspection inspection_docs
                        WHERE inspection_docs.id_cotizacion = main.id
                    ) as files_almacen_inspection")
                ])
                ->where('main.uuid', $uuid) // Validar ID específico
                ->whereNull('main.deleted_at')
                ->where(DB::raw('REPLACE(TRIM(main.telefono), " ", "")'), 'like', '%' . $cleanWhatsapp . '%') // Validar que pertenece al cliente
                ->where('main.estado_cotizador', 'CONFIRMADO')
                ->whereNull('main.id_cliente_importacion')
                ->whereNotNull('main.estado_cliente')
                ->first();

            // Si no encuentra la cotización, significa que no pertenece al cliente o no existe
            if (!$cotizacion) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cotización no encontrada o no autorizada',
                    'data' => null
                ], 404);
            }

            // Decodificar los JSON arrays
            $cotizacion->files = json_decode($cotizacion->files, true) ?? [];
            $cotizacion->files_almacen_documentacion = json_decode($cotizacion->files_almacen_documentacion, true) ?? [];
            $cotizacion->providers = json_decode($cotizacion->providers, true) ?? [];
            $cotizacion->files_almacen_inspection = json_decode($cotizacion->files_almacen_inspection, true) ?? [];
            foreach ($cotizacion->files_almacen_inspection as &$fileInspection) {
                $rawUrl = $this->generateImageUrl($fileInspection['file_url'] ?? null);
                if (!empty($rawUrl) && !filter_var($rawUrl, FILTER_VALIDATE_URL)) {
                    $rawUrl = url($rawUrl);
                }
                $fileInspection['file_url'] = $rawUrl;
            }
            unset($fileInspection);

            return response()->json([
                'success' => true,
                'data' => $cotizacion
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al obtener inspecciones: ' . $e->getMessage(),
                'data' => null
            ], 500);
        }
    }

    /**
     * Inspección por UUID sin autenticación (acceso por enlace público).
     * GET /api/contenedor/external/inspeccion/{uuid}
     */
    public function getInspeccionByUuidPublic(Request $request, $uuid)
    {
        try {
            $cotizacion = DB::table('contenedor_consolidado_cotizacion as main')
                ->select([
                    'main.id',
                    'main.uuid',
                    'main.nombre',
                    'main.estado_cotizador',
                    DB::raw("(
                        SELECT JSON_ARRAYAGG(
                            JSON_OBJECT(
                                'code_supplier', prov.code_supplier,
                                'id', prov.id,
                                'volumen_doc', prov.volumen_doc,
                                'valor_doc', prov.valor_doc,
                                'factura_comercial', prov.factura_comercial,
                                'excel_confirmacion', prov.excel_confirmacion,
                                'packing_list', prov.packing_list
                            )
                        )
                        FROM contenedor_consolidado_cotizacion_proveedores prov
                        WHERE prov.id_cotizacion = main.id
                    ) as providers"),
                    DB::raw("(
                        SELECT JSON_ARRAYAGG(
                            JSON_OBJECT(
                                'id', inspection_docs.id,
                                'file_url', inspection_docs.file_path,
                                'file_name', inspection_docs.file_name,
                                'id_proveedor', inspection_docs.id_proveedor,
                                'file_ext', inspection_docs.file_type
                            )
                        )
                        FROM contenedor_consolidado_almacen_inspection inspection_docs
                        WHERE inspection_docs.id_cotizacion = main.id
                    ) as files_almacen_inspection")
                ])
                ->where('main.uuid', $uuid)
                ->whereNull('main.deleted_at')
                ->where('main.estado_cotizador', 'CONFIRMADO')
                ->first();

            if (!$cotizacion) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cotización no encontrada',
                    'data' => null
                ], 404);
            }

            $cotizacion->providers = json_decode($cotizacion->providers, true) ?? [];
            $cotizacion->files_almacen_inspection = json_decode($cotizacion->files_almacen_inspection, true) ?? [];
            foreach ($cotizacion->files_almacen_inspection as &$fileInspection) {
                $rawUrl = $this->generateImageUrl($fileInspection['file_url'] ?? null);
                if (!empty($rawUrl) && !filter_var($rawUrl, FILTER_VALIDATE_URL)) {
                    $rawUrl = url($rawUrl);
                }
                $fileInspection['file_url'] = $rawUrl;
            }
            unset($fileInspection);

            return response()->json([
                'success' => true,
                'data' => $cotizacion
            ]);
        } catch (\Exception $e) {
            Log::error('getInspeccionByUuidPublic: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al obtener inspecciones: ' . $e->getMessage(),
                'data' => null
            ], 500);
        }
    }

    /**
     * @OA\Get(
     *     path="/clientes/importaciones/trayecto/seguimiento/{uuid}",
     *     tags={"Importaciones Externo"},
     *     summary="Obtener seguimiento de una cotización",
     *     description="Obtiene el estado de seguimiento de una importación específica",
     *     operationId="getSeguimientoExternal",
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(name="uuid", in="path", required=true, @OA\Schema(type="string")),
     *     @OA\Response(response=200, description="Seguimiento obtenido exitosamente"),
     *     @OA\Response(response=401, description="Usuario no autenticado"),
     *     @OA\Response(response=404, description="Cotización no encontrada")
     * )
     */
    public function getSeguimiento(Request $request, $uuid)
    {
        try {
            $user = JWTAuth::user();
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'No se pudo obtener el usuario'
                ], 401);
            }
            //get contenedor from id_cotizacion with uuid
            $cotizacion = Cotizacion::where('uuid', $uuid)->first();
            $contenedor = Contenedor::where('id', $cotizacion->id_contenedor)->first();
            $idCotizacion = $cotizacion->id;

            $recepcion = null;
            $hasInspection = CotizacionProveedor::where('id_cotizacion', $idCotizacion)->whereHas('inspectionAlmacen')->exists();
            if ($hasInspection) {
                //get gile with min last_modified_at
                $file = AlmacenInspection::where('id_cotizacion', $idCotizacion)->orderBy('last_modified', 'asc')->first();
                //description is Inspeccion en Yiwu \n Cajas is qty_box_china and volumen_doc from provideer
                // sum of qty_box_china and cbm_total_china and valor_doc from provideer
                $maxVol = max($cotizacion->getSumCbmTotalChinaAttribute(), $cotizacion->getSumVolumeDocAttribute());
                $recepcion = [
                    'date' => $file->last_modified,
                    'description' => "Inspeccion en Yiwu \n Cajas: " . $cotizacion->getSumQtyBoxChinaAttribute()
                        . " \n Volumen: " . $maxVol . " m3",
                ];
            }

            $pagos = Pago::where('id_cotizacion', $idCotizacion)->orderBy('id')->get();

            //documentos que sube Documentacion (se excluye el campo de impuestos pagados)
            $tieneDocumentosAduana = DB::table('carga_consolidada_aduana_files')
                ->where('id_contenedor', $contenedor->id)
                ->where(function ($query) {
                    $query->whereNull('tipo')->orWhere('tipo', '!=', 'impuestos');
                })
                ->exists();

            $pasos = (new SeguimientoImportacionService())->armar(
                $cotizacion,
                $contenedor,
                $pagos,
                $recepcion,
                $tieneDocumentosAduana,
                DB::table('consolidado_delivery_form_lima_conformidad')->where('id_cotizacion', $idCotizacion)->first(),
                DB::table('consolidado_delivery_form_province_conformidad')->where('id_cotizacion', $idCotizacion)->first(),
                date('Y-m-d')
            );

            return response()->json([
                'success' => true,
                'data' => $pasos,
                'carga' => $contenedor->carga
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al obtener seguimiento: ' . $e->getMessage(),
                'data' => null
            ], 500);
        }
    }
}
