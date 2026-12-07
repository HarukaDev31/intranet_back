<?php

namespace App\Http\Controllers\BaseDatos;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

use App\Models\BaseDatos\ProductoImportadoExcel;
use App\Exports\ProductosExport;
use Maatwebsite\Excel\Facades\Excel;
use Illuminate\Support\Facades\Log;
use App\Models\CargaConsolidada\Contenedor;
use App\Models\ImportProducto;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Jobs\ImportProductosExcelJob;
use App\Traits\FileTrait;
use App\Traits\UsesObjectStorage;

class ProductosController extends Controller
{
    use FileTrait;
    use UsesObjectStorage;
    /**
     * @OA\Get(
     *     path="/productos",
     *     tags={"Productos"},
     *     summary="Listar productos",
     *     description="Obtiene una lista paginada de productos importados con filtros opcionales",
     *     operationId="getProductos",
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(
     *         name="limit",
     *         in="query",
     *         description="Cantidad de items por página",
     *         required=false,
     *         @OA\Schema(type="integer", default=10)
     *     ),
     *     @OA\Parameter(
     *         name="page",
     *         in="query",
     *         description="Número de página",
     *         required=false,
     *         @OA\Schema(type="integer", default=1)
     *     ),
     *     @OA\Parameter(
     *         name="search",
     *         in="query",
     *         description="Búsqueda por nombre comercial o subpartida",
     *         required=false,
     *         @OA\Schema(type="string")
     *     ),
     *     @OA\Parameter(
     *         name="rubro",
     *         in="query",
     *         description="Filtrar por rubro",
     *         required=false,
     *         @OA\Schema(type="string")
     *     ),
     *     @OA\Parameter(
     *         name="tipoProducto",
     *         in="query",
     *         description="Filtrar por tipo de producto",
     *         required=false,
     *         @OA\Schema(type="string")
     *     ),
     *     @OA\Parameter(
     *         name="campana",
     *         in="query",
     *         description="Filtrar por campaña/carga",
     *         required=false,
     *         @OA\Schema(type="string")
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Lista de productos obtenida exitosamente",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=true),
     *             @OA\Property(property="data", type="array", @OA\Items(type="object")),
     *             @OA\Property(property="pagination", type="object"),
     *             @OA\Property(property="headers", type="object")
     *         )
     *     ),
     *     @OA\Response(response=500, description="Error del servidor")
     * )
     *
     * Obtener lista de productos
     */
    public function index(Request $request)
    {
        try {
            $perPage = $request->get('limit', 10);
            $page = $request->get('page', 1);

            // Usar query builder con join explícito a contenedor según idContenedor
            $query = ProductoImportadoExcel::leftJoin('carga_consolidada_contenedor', 'productos_importados_excel.idContenedor', '=', 'carga_consolidada_contenedor.id')
                ->select('productos_importados_excel.id',
                    'productos_importados_excel.nombre_comercial',
                    'productos_importados_excel.subpartida',
                    'productos_importados_excel.rubro',
                    'productos_importados_excel.tipo_producto',
                    'productos_importados_excel.foto',
                    'productos_importados_excel.unidad_comercial',
                    DB::raw("CONCAT(TRIM(carga_consolidada_contenedor.carga), IF(carga_consolidada_contenedor.f_cierre IS NOT NULL, CONCAT('-', YEAR(carga_consolidada_contenedor.f_cierre)), '')) as carga_contenedor"),
                    DB::raw('YEAR(carga_consolidada_contenedor.f_cierre) as anio')
                );

            // Aplicar filtros si están presentes (reemplaza el bloque actual)
            if ($request->has('search') && $request->search) {
                $query->where(function ($q) use ($request) {
                    $q->where('productos_importados_excel.nombre_comercial', 'like', '%' . $request->search . '%')
                        ->orWhere('productos_importados_excel.subpartida', 'like', '%' . $request->search . '%');
                });
            }

            // Filtrar por rubro si viene y no es 'todos'
            if ($request->has('rubro') && $request->rubro && $request->rubro !== 'todos') {
                $query->where('productos_importados_excel.rubro', $request->rubro);
            }

            // Filtrar por tipo de producto (frontend envía tipoProducto) -> columna tipo_producto
            if ($request->has('tipoProducto') && $request->tipoProducto && $request->tipoProducto !== 'todos') {
                $query->where('productos_importados_excel.tipo_producto', $request->tipoProducto);
            }

            // Filtrar por campaña (consolidado)
            if ($request->has('campana') && $request->campana && $request->campana !== 'todos') {
                $query->where('carga_consolidada_contenedor.id', $request->campana);
            }

            // Último consolidado primero; dentro de cada uno, lo más reciente primero
            $query->orderByRaw('YEAR(carga_consolidada_contenedor.f_cierre) DESC')
                ->orderByRaw('CAST(carga_consolidada_contenedor.carga AS UNSIGNED) DESC')
                ->orderByDesc('productos_importados_excel.created_at')
                ->orderByDesc('productos_importados_excel.id');

            $data = $query->paginate($perPage, ['*'], 'page', $page);
            //for each foto add the url if url cannot contains http or https    
            foreach ($data->items() as $item) {
                if (!strpos($item->foto, 'http') && !strpos($item->foto, 'https')) {
                    $item->foto = $this->generateImageUrl($item->foto);
                }
            }
            return response()->json([
                'success' => true,
                'data' => $data->items(),
                'pagination' => [
                    'current_page' => $data->currentPage(),
                    'last_page' => $data->lastPage(),
                    'per_page' => $data->perPage(),
                    'total' => $data->total(),
                    'from' => $data->firstItem(),
                    'to' => $data->lastItem(),
                ],
                'headers' => [
                    'total_productos' => [
                        'value' => $data->total(),
                        'label' => 'Total Productos'
                    ],

                ]
            ]);
        } catch (\Exception $e) {
            Log::error('Error al obtener productos: ' . $e->getMessage());
            return response()->json([
                'status' => 'error',
                'message' => 'Error al obtener productos: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * @OA\Get(
     *     path="/productos/filter-options",
     *     tags={"Productos"},
     *     summary="Obtener opciones de filtro",
     *     description="Obtiene las opciones disponibles para filtrar productos (rubros, tipos, campañas)",
     *     operationId="getProductosFilterOptions",
     *     security={{"bearerAuth":{}}},
     *     @OA\Response(
     *         response=200,
     *         description="Opciones de filtro obtenidas exitosamente",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=true),
     *             @OA\Property(property="rubros", type="array", @OA\Items(type="string")),
     *             @OA\Property(property="tiposProducto", type="array", @OA\Items(type="string")),
     *             @OA\Property(property="campanas", type="array", @OA\Items(type="string"))
     *         )
     *     ),
     *     @OA\Response(response=500, description="Error del servidor")
     * )
     *
     * Obtener opciones de filtro para productos
     */
    public function filterOptions()
    {
        try {
            // Consolidados que tienen productos cargados (aunque la documentación siga abierta)
            $cargas = DB::table('productos_importados_excel')
                ->join('carga_consolidada_contenedor as c', 'productos_importados_excel.idContenedor', '=', 'c.id')
                ->whereNotNull('productos_importados_excel.idContenedor')
                ->whereNotNull('c.carga')
                ->where('c.carga', '!=', '')
                ->select(
                    'c.id',
                    'c.carga',
                    DB::raw('YEAR(c.f_cierre) as anio')
                )
                ->distinct()
                ->orderByRaw('YEAR(c.f_cierre) DESC, CAST(c.carga AS UNSIGNED) DESC')
                ->get()
                ->map(function ($c) {
                    $fila = (array) $c;
                    $carga = trim((string) ($fila['carga'] ?? ''));
                    $anio = !empty($fila['anio']) ? (string) $fila['anio'] : '';
                    return array(
                        'value' => (string) ($fila['id'] ?? ''),
                        'label' => '#' . $carga . ($anio ? '-' . $anio : '')
                    );
                })
                ->filter(function ($c) { return !empty($c['value']); })
                ->values()
                ->toArray();

            // Obtener otras opciones de filtro de productos
            $rubros = ProductoImportadoExcel::select('rubro')
                ->whereNotNull('rubro')
                ->where('rubro', '!=', '')
                ->distinct()
                ->orderBy('rubro')
                ->pluck('rubro')
                ->toArray();

            $tiposProducto = ProductoImportadoExcel::select('tipo_producto')
                ->whereNotNull('tipo_producto')
                ->where('tipo_producto', '!=', '')
                ->distinct()
                ->orderBy('tipo_producto')
                ->pluck('tipo_producto')
                ->toArray();

            $campanas = Contenedor::cerradoPorDocumentacion()
                ->select('carga')
                ->whereNotNull('carga')
                ->where('carga', '!=', '')
                ->distinct()
                ->orderByRaw('CAST(carga AS UNSIGNED)')
                ->pluck('carga')
                ->toArray();


            return response()->json([
                'status' => 'success',
                'data' => [
                    'cargas' => $cargas,
                    'rubros' => $rubros,
                    'tipos_producto' => $tiposProducto,
                    'campanas' => $campanas,
                ]
            ]);
        } catch (\Exception $e) {
            Log::error('Error al obtener opciones de filtro: ' . $e->getMessage());
            return response()->json([
                'status' => 'error',
                'message' => 'Error al obtener opciones de filtro: ' . $e->getMessage()
            ], 500);
        }
    }
    public function importExcel(Request $request)
    {
        DB::beginTransaction();
        try {
            Log::info('Iniciando importación de productos');

            $file = $request->file('excel_file');
            $idContenedor = $request->idContenedor;
            Log::info('prepared Request idContenedor: ' . $idContenedor);
            try {
                Log::info('Request dump (keys): ' . json_encode(array_keys($request->all())));
                Log::info('Request files keys: ' . json_encode(array_keys($request->files->all())));
            } catch (\Exception $e) {
                Log::warning('No se pudo volcar request para debug: ' . $e->getMessage());
            }
            if (!$file) {
                Log::error('No se proporcionó archivo');
                return response()->json([
                    'success' => false,
                    'message' => 'No se proporcionó archivo Excel'
                ], 400);
            }

            // Validar el archivo con Laravel
            $request->validate([
                'excel_file' => 'required|file|mimes:xlsx,xls,xlsm'
            ]);
            Log::info('Validation passed for excel_file: ' . $file->getClientOriginalName());

            // Validar tipo de archivo
            $extension = strtolower($file->getClientOriginalExtension());
            $allowedExtensions = ['xlsx', 'xls', 'xlsm'];

            if (!in_array($extension, $allowedExtensions)) {
                Log::error('Tipo de archivo no permitido: ' . $extension);
                return response()->json([
                    'success' => false,
                    'message' => 'Tipo de archivo no permitido. Formatos válidos: ' . implode(', ', $allowedExtensions)
                ], 400);
            }

            //s
            $tempPath = $file->store('temp');
            $fullTempPath = storage_path('app/' . $tempPath);
            // Sanitizar nombre: reemplazar # y otros caracteres que rompen URLs
            $safeFilename = preg_replace('/[#?&=]/', '_', $file->getClientOriginalName());
            $filePath = $this->storageStoreUpload(
                $file,
                'imports/productos',
                time() . '_' . uniqid() . '_' . $safeFilename
            );

            // Crear registro de importación
            $importProducto = ImportProducto::create([
                'nombre_archivo' => $file->getClientOriginalName(),
                'cantidad_rows' => 0,
                'ruta_archivo' => $filePath,
                'estadisticas' => [
                    'status' => 'processing',
                    'message' => 'Importación iniciada'
                ],
                'id_contenedor_consolidado_documentacion_files' => $idContenedor
            ]);

            // Log para verificar qué se guardó exactamente en el registro de importación
            try {
                Log::info('ImportProducto creado - id: ' . $importProducto->id . ', id_contenedor_consolidado_documentacion_files: ' . ($importProducto->id_contenedor_consolidado_documentacion_files ?? 'NULL') . ', id_contenedor (fallback): ' . ($importProducto->id_contenedor ?? 'NULL'));
            } catch (\Exception $e) {
                Log::warning('No se pudo loguear ImportProducto creado: ' . $e->getMessage());
            }
            DB::commit();

            ImportProductosExcelJob::dispatch($fullTempPath, $importProducto->id)->onQueue('importaciones');
            return response()->json([
                'success' => true,
                'message' => 'Importación iniciada correctamente. El procesamiento se realizará en segundo plano.',
                'data' => [
                    'import_id' => $importProducto->id,
                    'import_info' => $importProducto,
                    'status' => 'processing',
                    'polling_url' => url("/api/productos/import/status/{$importProducto->id}")
                ]
            ]);
        } catch (\Exception $e) {
            Log::error('Error en importExcel: ' . $e->getMessage());
            Log::error('Stack trace: ' . $e->getTraceAsString());

            return response()->json([
                'success' => false,
                'message' => 'Error al procesar archivo: ' . $e->getMessage()
            ], 500);
        }
    }




    /**
     * Exportar productos a Excel
     */
    public function export(Request $request)
    {
        try {
            $filters = [
                'search' => $request->get('search'),
                'tipoProducto' => $request->get('tipoProducto'),
                'campana' => $request->get('campana'),
                'rubro' => $request->get('rubro'),
            ];

            $format = strtolower((string) $request->get('format', 'xlsx'));
            if ($format === 'excel') {
                $format = 'xlsx';
            }

            $supportedFormats = ['xlsx', 'xls', 'csv'];
            if (!in_array($format, $supportedFormats, true)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Formato no soportado. Formatos válidos: ' . implode(', ', $supportedFormats)
                ], 400);
            }

            $filename = 'productos_' . date('Y-m-d_H-i-s') . '.' . $format;
            $writerType = $format === 'csv'
                ? \Maatwebsite\Excel\Excel::CSV
                : ($format === 'xls' ? \Maatwebsite\Excel\Excel::XLS : \Maatwebsite\Excel\Excel::XLSX);

            return Excel::download(new ProductosExport($filters), $filename, $writerType);
        } catch (\Exception $e) {
            Log::error('Error al exportar productos: ' . $e->getMessage());
            return response()->json([
                'status' => 'error',
                'message' => 'Error al exportar productos: ' . $e->getMessage()
            ], 500);
        }
    }
    public function show($id)
    {
        try {
            $producto = ProductoImportadoExcel::find($id);
            if (!$producto) {
                return response()->json([
                    'success' => false,
                    'message' => 'Producto no encontrado'
                ], 404);
            }
            return response()->json([
                'success' => true,
                'data' => $producto
            ]);
        } catch (\Exception $e) {
            Log::error('Error al obtener el producto: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al obtener el producto: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Actualizar producto
     */
    public function update(Request $request, $id)
    {
        try {
            $producto = ProductoImportadoExcel::find($id);
            if (!$producto) {
                return response()->json([
                    'success' => false,
                    'message' => 'Producto no encontrado'
                ], 404);
            }

            // Validar campos condicionales
            $errors = $this->validateConditionalFields($request);
            if (!empty($errors)) {
                return response()->json([
                    'success' => false,
                    'error' => 'Errores de validación',
                    'data' => $errors
                ], 422);
            }

            // Preparar datos para actualización
            $updateData = $this->prepareUpdateData($request);

            // Actualizar producto
            $producto->update($updateData);

            // Cargar relaciones para la respuesta
            $producto->load(['entidad', 'tipoEtiquetado']);

            return response()->json([
                'success' => true,
                'data' => $producto,
                'message' => 'Producto actualizado exitosamente'
            ]);
        } catch (\Exception $e) {
            Log::error('Error al actualizar producto: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'error' => 'Error al actualizar producto: ' . $e->getMessage(),
                'data' => null
            ], 500);
        }
    }

    /**
     * Validar campos condicionales
     */
    private function validateConditionalFields(Request $request): array
    {
        $errors = [];

        // Validar antidumping_value solo si antidumping = "SI"
        if ($request->has('antidumping') && $request->antidumping === 'SI') {
            if (!$request->has('antidumping_value') || empty($request->antidumping_value)) {
                $errors['antidumping_value'] = 'El valor de antidumping es requerido cuando antidumping es "SI"';
            }
        }

        // Validar entidad_id solo si tipo_producto = "RESTRINGIDO"
        if ($request->has('tipo_producto') && $request->tipo_producto === 'RESTRINGIDO') {
            if (!$request->has('entidad_id') || empty($request->entidad_id)) {
                $errors['entidad_id'] = 'La entidad es requerida cuando el tipo de producto es "RESTRINGIDO"';
            }
        }

        // Validar tipo_etiquetado_id solo si etiquetado = "ESPECIAL"
        if ($request->has('etiquetado') && $request->etiquetado === 'ESPECIAL') {
            if (!$request->has('tipo_etiquetado_id') || empty($request->tipo_etiquetado_id)) {
                $errors['tipo_etiquetado_id'] = 'El tipo de etiquetado es requerido cuando etiquetado es "ESPECIAL"';
            }
        }

        // Validar observaciones solo si tiene_observaciones = true
        if ($request->has('tiene_observaciones') && $request->tiene_observaciones === true) {
            if (!$request->has('observaciones') || empty($request->observaciones)) {
                $errors['observaciones'] = 'Las observaciones son requeridas cuando tiene_observaciones es true';
            }
        }

        return $errors;
    }

    /**
     * Preparar datos para actualización
     */
    private function prepareUpdateData(Request $request): array
    {
        $data = [];

        // Campos básicos
        $basicFields = [
            'link',
            'arancel_sunat',
            'arancel_tlc',
            'correlativo',
            'antidumping',
            'tipo_producto',
            'etiquetado',
            'doc_especial'
        ];

        foreach ($basicFields as $field) {
            if ($request->has($field)) {
                $data[$field] = $request->input($field);
            }
        }

        // Campos condicionales
        if ($request->has('antidumping') && $request->antidumping === 'SI' && $request->has('antidumping_value')) {
            $data['antidumping_value'] = $request->antidumping_value;
        } elseif ($request->has('antidumping') && $request->antidumping === 'NO') {
            $data['antidumping_value'] = null;
        }

        if ($request->has('tipo_producto') && $request->tipo_producto === 'RESTRINGIDO' && $request->has('entidad_id')) {
            $data['entidad_id'] = $request->entidad_id;
        } elseif ($request->has('tipo_producto') && $request->tipo_producto === 'LIBRE') {
            $data['entidad_id'] = null;
        }

        if ($request->has('etiquetado') && $request->etiquetado === 'ESPECIAL' && $request->has('tipo_etiquetado_id')) {
            $data['tipo_etiquetado_id'] = $request->tipo_etiquetado_id;
        } elseif ($request->has('etiquetado') && $request->etiquetado === 'NORMAL') {
            $data['tipo_etiquetado_id'] = null;
        }

        if ($request->has('tiene_observaciones')) {
            $data['tiene_observaciones'] = $request->tiene_observaciones;

            if ($request->tiene_observaciones === true && $request->has('observaciones')) {
                $data['observaciones'] = $request->observaciones;
            }
            // Si el switch está en false, NO borres el campo observaciones
        }

        return $data;
    }
    public function deleteExcel($id)
    {
        try {
            Log::info('ProductosController::deleteExcel called with id=' . $id);
            $importProducto = ImportProducto::find($id);

            if (!$importProducto) {
                Log::warning('ProductosController::deleteExcel - import not found id=' . $id);
                return response()->json([
                    'success' => false,
                    'message' => 'Importación no encontrada'
                ], 404);
            }

            Log::info('ProductosController::deleteExcel - import found id=' . $importProducto->id . ', id_contenedor_consolidado_documentacion_files=' . ($importProducto->id_contenedor_consolidado_documentacion_files ?? 'NULL') . ', ruta_archivo=' . ($importProducto->ruta_archivo ?? 'NULL'));

            // Eliminar productos importados asociados a esta importación (si los hay)
            try {
                $deletedCount = ProductoImportadoExcel::where('id_import_producto', $importProducto->id)->delete();
                Log::info('Productos importados eliminados para import_id=' . $importProducto->id . ': ' . $deletedCount);
            } catch (\Exception $e) {
                Log::warning('No se pudieron eliminar productos importados para import_id=' . $importProducto->id . ': ' . $e->getMessage());
            }

            // Eliminar el registro de importación
            try {
                $importProducto->delete();
            } catch (\Exception $e) {
                Log::warning('No se pudo eliminar ImportProducto id=' . $importProducto->id . ': ' . $e->getMessage());
            }

            // Eliminar archivo físico asociado a la importación (guardado en disco public: storage/app/public/)
            if (!empty($importProducto->ruta_archivo) && $this->objectStorage()->exists($importProducto->ruta_archivo)) {
                try {
                    $this->objectStorage()->delete($importProducto->ruta_archivo);
                } catch (\Exception $e) {
                    Log::warning('No se pudo eliminar el archivo físico de la importación: ' . $e->getMessage());
                }
            }

            return response()->json([
                'success' => true,
                'message' => 'Importación y productos asociados eliminados correctamente'
            ]);
        } catch (\Exception $e) {
            Log::error('Error al eliminar importación: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al eliminar importación: ' . $e->getMessage()
            ], 500);
        }
    }
    public function obtenerListExcel()
    {
        $importProductos = ImportProducto::all();
        //foreach ruta_archivo 
        foreach ($importProductos as $importProducto) {
            $importProducto->ruta_archivo = $this->generateImageUrl($importProducto->ruta_archivo);
        }
        return response()->json([
            'success' => true,
            'data' => $importProductos
        ]);
    }

    /**
     * Verificar estado de importación
     */
    public function checkImportStatus($id)
    {
        try {
            $importProducto = ImportProducto::find($id);

            if (!$importProducto) {
                return response()->json([
                    'success' => false,
                    'message' => 'Importación no encontrada'
                ], 404);
            }

            return response()->json([
                'success' => true,
                'data' => [
                    'id' => $importProducto->id,
                    'nombre_archivo' => $importProducto->nombre_archivo,
                    'cantidad_rows' => $importProducto->cantidad_rows,
                    'estadisticas' => $importProducto->estadisticas,
                    'created_at' => $importProducto->created_at,
                    'updated_at' => $importProducto->updated_at
                ]
            ]);
        } catch (\Exception $e) {
            Log::error('Error al verificar estado de importación: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al verificar estado de importación: ' . $e->getMessage()
            ], 500);
        }
    }
    public function updateImage(Request $request, $id)
    {
        try {
            $producto = ProductoImportadoExcel::find($id);
            if (!$producto) {
                return response()->json([
                    'success' => false,
                    'message' => 'Producto no encontrado'
                ], 404);
            }

            if (!$request->hasFile('imagen')) {
                return response()->json([
                    'success' => false,
                    'message' => 'No se proporcionó una imagen'
                ], 400);
            }

            $request->validate([
                'imagen' => 'required|image|mimes:jpeg,jpg,png,webp|max:5120'
            ]);

            $file = $request->file('imagen');
            $safeFilename = preg_replace('/[#?&=\s]/', '_', pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME));
            $extension = $file->getClientOriginalExtension();
            $filename = time() . '_' . $id . '_' . $safeFilename . '.' . $extension;

            $filePath = $this->storageStoreUpload($file, 'productos/fotos', $filename);

            $producto->foto = $filePath;
            $producto->save();

            return response()->json([
                'success' => true,
                'message' => 'Imagen actualizada correctamente',
                'data' => [
                    'foto' => $this->generateImageUrl($filePath)
                ]
            ]);
        } catch (\Exception $e) {
            Log::error('Error al actualizar imagen del producto: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al actualizar la imagen: ' . $e->getMessage()
            ], 500);
        }
    }

    private function generateImageUrl($ruta)
    {
        if (empty($ruta)) {
            return null;
        }

        // Si ya es una URL completa, devolverla tal como está
        if (filter_var($ruta, FILTER_VALIDATE_URL)) {
            return $ruta;
        }

        // Limpiar la ruta de barras iniciales para evitar doble slash
        $ruta = trim($ruta, '/');

        // Usar ruta /files/ con path codificado: evita que # y otros caracteres rompan la URL
        // El FileController decodifica el path antes de buscar el archivo
        $baseUrl = rtrim(config('app.url'), '/');
        return $baseUrl . '/files/' . rawurlencode($ruta);
    }
}
