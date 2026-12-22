<?php

namespace App\Http\Controllers\CargaConsolidada\Documentacion;

use App\Http\Controllers\Controller;
use App\Traits\UsesObjectStorage;
use App\Traits\FileTrait;
use Illuminate\Http\Request;
use App\Models\CargaConsolidada\DocumentacionFolder;
use App\Models\CargaConsolidada\Contenedor;
use App\Models\CargaConsolidada\CotizacionProveedor;
use App\Models\CargaConsolidada\Cotizacion;
use App\Models\CargaConsolidada\DocumentacionFile;
use App\Models\ChinaCaja\ChinaContainerStage;
use App\Models\Usuario;
use App\Models\Notificacion;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use App\Models\BaseDatos\ProductoImportadoExcel;
use App\Support\CargaConsolidada\DocumentStatusSync;
use App\Support\PhpSpreadsheet\PhpSpreadsheetRuntime;
use App\Models\Distrito;
use Carbon\Carbon;
use Tymon\JWTAuth\Facades\JWTAuth;
use Maatwebsite\Excel\Facades\Excel;
use App\Http\Controllers\BaseDatos\ProductosController;
use App\Models\ImportProducto;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReader;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;

class DocumentacionController extends Controller
{
    use UsesObjectStorage;
    use FileTrait;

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
     * Normaliza rutas de BD (p. ej. doble slash) y devuelve URL CDN pública.
     *
     * @param string|null $path
     * @return string|null
     */
    protected function resolveDocumentationPublicUrl($path)
    {
        if ($path === null || trim((string) $path) === '') {
            return null;
        }

        return $this->generateImageUrl($path);
    }

    /**
     * @param array<int, array<string, mixed>> $files
     * @return array<int, array<string, mixed>>
     */
    protected function mapDocumentationFilesPublicUrls(array $files)
    {
        foreach ($files as $index => $fileRow) {
            if (!empty($fileRow['file_url'])) {
                $files[$index]['file_url'] = $this->resolveDocumentationPublicUrl($fileRow['file_url']);
            }
        }

        return $files;
    }

    /**
     * @OA\Get(
     *     path="/carga-consolidada/contenedores/{id}/documentacion/folders",
     *     tags={"Documentación"},
     *     summary="Obtener carpetas de documentación",
     *     description="Obtiene las carpetas de documentación y sus archivos para un contenedor específico",
     *     operationId="getDocumentationFolderFiles",
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Carpetas obtenidas exitosamente"),
     *     @OA\Response(response=401, description="No autenticado"),
     *     @OA\Response(response=500, description="Error al obtener carpetas")
     * )
     *
     * Obtiene las carpetas de documentación y sus archivos para un contenedor específico
     */
    public function getDocumentationFolderFiles($id)
    {
        try {
            $user = JWTAuth::user();
            $userGrupo = $user ? $user->getNombreGrupo() : null;
            $roleDocumentacion = 'Documentacion';

            $contenedor = Contenedor::find($id);
            $listaEmbarqueUrl = $contenedor ? $contenedor->lista_embarque_url : null;
            $listaEmbarquePublicUrl = $this->resolveDocumentationPublicUrl($listaEmbarqueUrl);
            $listaEmbarqueRealUrl = $contenedor ? ($contenedor->lista_embarque_real_url ?? null) : null;
            $listaEmbarqueRealPublicUrl = $this->resolveDocumentationPublicUrl($listaEmbarqueRealUrl);
            $esContenedorSocio = $this->esContenedorSocio($contenedor);
            $puedeEditar = $this->puedeEditarDocumentacionContenedor($user, $contenedor);

            if ($esContenedorSocio && $contenedor) {
                $this->ensureSocioDocumentacionFolders($contenedor);
                $folders = DocumentacionFolder::with(['files' => function ($query) use ($id) {
                    $query->where('id_contenedor', $id);
                }])
                    ->where('id_contenedor', $id)
                    ->forUserGroup($userGrupo, $roleDocumentacion)
                    ->get();
                $folders = $this->sortSocioDocumentacionFolders($folders);
            } else {
                $this->ensureGlobalPackingRealFolder();
                $folders = DocumentacionFolder::with(['files' => function ($query) use ($id) {
                    $query->where('id_contenedor', $id);
                }])
                    ->forContenedor($id)
                    ->forUserGroup($userGrupo, $roleDocumentacion)
                    ->get();
                $folders = $this->sortAdminDocumentacionFolders($folders);
            }

            // El BL que China sube en las etapas del contenedor se muestra en la carpeta si esta no tiene uno propio.
            $etapaChina = $esContenedorSocio ? ChinaContainerStage::query()->where('container_id', $id)->first() : null;

            $result = [];
            foreach ($folders as $folder) {
                $esPackingChina = $this->esFolderPackingListChina($folder, $esContenedorSocio);
                $esPackingReal = $this->esFolderPackingReal($folder, $esContenedorSocio);
                $folderData = $folder->toArray();

                if ($esPackingChina) {
                    $folderData['folder_name'] = 'Packing China';
                } elseif ($esPackingReal) {
                    $folderData['folder_name'] = 'Packing Real';
                }

                $folderData['lista_embarque_url'] = $listaEmbarquePublicUrl;
                $folderData['lista_embarque_real_url'] = $listaEmbarqueRealPublicUrl;
                $folderData['es_packing_list_china'] = $esPackingChina;
                $folderData['es_packing_china'] = $esPackingChina;
                $folderData['es_packing_real'] = $esPackingReal;
                $folderData['required'] = $esPackingChina ? true : ($esPackingReal ? false : null);
                if (!empty($folderData['files']) && is_array($folderData['files'])) {
                    $folderData['files'] = $this->mapDocumentationFilesPublicUrls($folderData['files']);
                }

                if ($esPackingChina) {
                    $folderData['file_url'] = $listaEmbarquePublicUrl;
                } elseif ($esPackingReal) {
                    $folderData['file_url'] = $listaEmbarqueRealPublicUrl;
                }

                $esVirtualPacking = $esPackingChina || $esPackingReal;
                if ($folder->files->count() > 0 && !$esVirtualPacking) {
                    foreach ($folder->files as $file) {
                        $fileData = [
                            'id' => $folder->id,
                            'id_file' => $file->id,
                            'type' => $file->file_type,
                            'lista_embarque_url' => $listaEmbarquePublicUrl,
                            'lista_embarque_real_url' => $listaEmbarqueRealPublicUrl,
                            'es_packing_list_china' => $esPackingChina,
                            'es_packing_china' => $esPackingChina,
                            'es_packing_real' => $esPackingReal,
                        ];
                        $fileData['file_url'] = $this->resolveDocumentationPublicUrl($file->file_url);

                        $result[] = array_merge($folderData, $fileData);
                    }
                } else {
                    $folderData['id_file'] = null;
                    if (!$esVirtualPacking) {
                        $folderData['file_url'] = null;
                    }
                    $folderData['type'] = null;
                    $result[] = array_merge($folderData, $this->blDesdeChina($etapaChina, (string) $folder->folder_name));
                }
            }

            return response()->json(array_merge([
                'success' => true,
                'data' => $result,
                'es_contenedor_socio' => $esContenedorSocio,
                'puede_editar' => $puedeEditar,
                'organizacion_id' => $contenedor ? (int) $contenedor->organizacion_id : null,
                'message' => 'Carpetas de documentación obtenidas exitosamente',
            ], $contenedor
                ? $contenedor->packingEmbarquePayload(fn ($u) => $this->resolveDocumentationPublicUrl($u))
                : []));
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al obtener carpetas de documentación: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Archivo de China para las carpetas «BL draft» y «BL final». Solo se lee: se reemplaza o quita desde China.
     *
     * @return array<string, mixed>
     */
    private function blDesdeChina(?ChinaContainerStage $etapa, string $carpeta): array
    {
        $tipo = ['bl draft' => 'bl_draft', 'bl final' => 'bl_official'][strtolower(trim($carpeta))] ?? null;
        if ($etapa === null || $tipo === null) {
            return [];
        }
        $path = (string) $etapa->getAttribute($tipo . '_path');
        if ($path === '') {
            return [];
        }
        $nombre = (string) $etapa->getAttribute($tipo . '_name');

        return [
            'file_url' => $this->cdnStorageUrl($path),
            'type' => strtolower(pathinfo($nombre !== '' ? $nombre : $path, PATHINFO_EXTENSION)),
            'desde_china' => true,
            'nombre_china' => $nombre !== '' ? $nombre : null,
        ];
    }

    /**
     * @return string[]
     */
    private function socioDocumentacionFolderNames()
    {
        return [
            'Packing China',
            'Packing Real',
            'BL draft',
            'BL final',
        ];
    }

    private function esContenedorSocio($contenedor)
    {
        return $contenedor && (int) $contenedor->organizacion_id !== Usuario::ID_ORGANIZACION_ADMIN;
    }

    private function puedeEditarDocumentacionContenedor($user, $contenedor)
    {
        if (!$user || !$this->esContenedorSocio($contenedor)) {
            return false;
        }

        return Usuario::esRolAlmacenChina(trim((string) $user->getNombreGrupo()));
    }

    private function denySocioDocumentacionMutation($user, $contenedor)
    {
        if (!$this->esContenedorSocio($contenedor)) {
            return null;
        }

        if (!$this->puedeEditarDocumentacionContenedor($user, $contenedor)) {
            return response()->json([
                'success' => false,
                'message' => 'No tienes permiso para modificar la documentación de este contenedor.',
            ], 403);
        }

        return null;
    }

    private function esFolderPackingListChina($folder, $esContenedorSocio)
    {
        if (!$folder) {
            return false;
        }

        if ((int) $folder->id === 1) {
            return true;
        }

        $name = strtolower(trim((string) $folder->folder_name));

        return in_array($name, ['packing china', 'packing list china'], true);
    }

    private function esFolderPackingReal($folder, $esContenedorSocio = false)
    {
        if (!$folder) {
            return false;
        }

        return strtolower(trim((string) $folder->folder_name)) === 'packing real';
    }

    private function ensureGlobalPackingRealFolder()
    {
        $folder = DocumentacionFolder::withoutGlobalScopes()
            ->whereNull('id_contenedor')
            ->whereRaw("LOWER(TRIM(folder_name)) = 'packing real'")
            ->first();

        if ($folder) {
            if ((int) ($folder->organizacion_id ?? 0) !== Usuario::ID_ORGANIZACION_ADMIN) {
                DocumentacionFolder::withoutGlobalScopes()
                    ->where('id', $folder->id)
                    ->update(['organizacion_id' => Usuario::ID_ORGANIZACION_ADMIN]);
            }
            return;
        }

        DocumentacionFolder::withoutGlobalScopes()->create([
            'id_contenedor' => null,
            'folder_name' => 'Packing Real',
            'only_doc_profile' => 0,
            'organizacion_id' => Usuario::ID_ORGANIZACION_ADMIN,
        ]);
    }

    private function ensureSocioDocumentacionFolders($contenedor)
    {
        // Renombrar legado "Packing list china" → "Packing China" y "Resumen de pago" → "BL final".
        DocumentacionFolder::where('id_contenedor', $contenedor->id)
            ->whereRaw("LOWER(TRIM(folder_name)) = 'packing list china'")
            ->update(['folder_name' => 'Packing China']);
        DocumentacionFolder::where('id_contenedor', $contenedor->id)
            ->whereRaw("LOWER(TRIM(folder_name)) = 'resumen de pago'")
            ->update(['folder_name' => 'BL final']);

        foreach ($this->socioDocumentacionFolderNames() as $folderName) {
            $exists = DocumentacionFolder::where('id_contenedor', $contenedor->id)
                ->whereRaw('LOWER(TRIM(folder_name)) = ?', [strtolower($folderName)])
                ->exists();
            if ($exists) {
                continue;
            }

            DocumentacionFolder::create([
                'id_contenedor' => $contenedor->id,
                'folder_name' => $folderName,
                'only_doc_profile' => 0,
            ]);
        }
    }

    private function sortSocioDocumentacionFolders($folders)
    {
        $order = [
            'packing china' => 0,
            'packing list china' => 0,
            'packing real' => 1,
            'bl draft' => 2,
            'bl final' => 3,
        ];

        return $folders->sortBy(function ($folder) use ($order) {
            $key = strtolower(trim((string) $folder->folder_name));
            if (isset($order[$key])) {
                return $order[$key];
            }

            return 100 + (int) $folder->id;
        })->values();
    }

    private function sortAdminDocumentacionFolders($folders)
    {
        return $folders->sortBy(function ($folder) {
            $name = strtolower(trim((string) $folder->folder_name));
            if ((int) $folder->id === 1 || in_array($name, ['packing china', 'packing list china'], true)) {
                return 0;
            }
            if ($name === 'packing real') {
                return 1;
            }

            return 100 + (int) $folder->id;
        })->values();
    }

    /**
     * Actualiza la documentación del cliente
     */
    public function updateClienteDocumentacion(Request $request, $idProveedor)
    {
        try {
            $user = JWTAuth::parseToken()->authenticate();
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Usuario no autenticado'
                ], 401);
            }

            $data = $request->all();
            $files = $request->file();

            // Validar datos requeridos
            $request->validate([
                'id' => 'required|integer',
                'idProveedor' => 'required|integer'
            ]);

            $idCotizacion = $data['id'];
            $idProveedor = $idProveedor;
            $proveedor = CotizacionProveedor::find($idProveedor);
            if (!$proveedor) {
                return response()->json([
                    'success' => false,
                    'message' => 'Proveedor no encontrado'
                ], 404);
            }

            // Procesar archivo comercial
            if ($request->hasFile('file_comercial')) {
                $this->processFileUpload($proveedor, 'factura_comercial', $request->file('file_comercial'), $data);
                $data['invoice_status'] = 'Revisado';
                if (strcasecmp((string) ($proveedor->invoice_status_final ?? ''), 'Revisado') !== 0) {
                    $data['invoice_status_final'] = 'Entregado';
                }
            } else {
                unset($data['file_comercial']);
            }

            // Procesar excel de confirmación
            if ($request->hasFile('excel_confirmacion')) {
                $this->processFileUpload($proveedor, 'excel_confirmacion', $request->file('excel_confirmacion'), $data);
                $data['excel_conf_status'] = 'Revisado';
                $data['excel_conf_form_cerrado'] = true;
                if (strcasecmp((string) ($proveedor->excel_conf_status_final ?? ''), 'Revisado') !== 0) {
                    $data['excel_conf_status_final'] = 'Entregado';
                }
            } else {
                unset($data['excel_confirmacion']);
            }

            // Procesar packing list
            if ($request->hasFile('packing_list')) {
                $this->processFileUpload($proveedor, 'packing_list', $request->file('packing_list'), $data);
                $data['packing_status'] = 'Revisado';
                if (strcasecmp((string) ($proveedor->packing_status_final ?? ''), 'Revisado') !== 0) {
                    $data['packing_status_final'] = 'Entregado';
                }
            } else {
                unset($data['packing_list']);
            }

            // Remover campos que no se deben actualizar
            unset($data['id'], $data['idProveedor']);
            $proveedor->update($data);
            $this->updateCotizacionTotals($idCotizacion);

            return response()->json([
                'success' => true,
                'message' => 'Documentación actualizada correctamente',
                'data' => $proveedor
            ]);
        } catch (\Exception $e) {
            Log::error('Error en updateClienteDocumentacion: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al actualizar documentación: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Procesa la subida de un archivo
     */
    private function processFileUpload($proveedor, $fieldName, $file, &$data)
    {
        try {
            $maxFileSize = 30 * 1024 * 1024; // 30MB
            if ($file->getSize() > $maxFileSize) {
                throw new \Exception('El archivo excede el tamaño máximo permitido (30MB)');
            }

            // Eliminar archivo anterior si existe
            if ($proveedor->$fieldName && $this->objectStorage()->exists($proveedor->$fieldName)) {
                $this->objectStorage()->delete($proveedor->$fieldName);
            }

            // Generar nombre único para el archivo
            $filename = time() . '_' . uniqid() . '.' . $file->getClientOriginalExtension();

            // Ruta de almacenamiento
            $path = 'assets/images/agentecompra/';

            // Guardar archivo
            $filePath = $this->storageStoreUpload($file, $path, $filename);

            // Actualizar campo en los datos
            $data[$fieldName] = $filePath;
        } catch (\Exception $e) {
            Log::error("Error al procesar archivo {$fieldName}: " . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Actualiza los totales de valor y volumen en la cotización
     */
    private function updateCotizacionTotals($idCotizacion)
    {
        try {
            // Calcular totales
            $totales = CotizacionProveedor::where('id_cotizacion', $idCotizacion)
                ->selectRaw('SUM(COALESCE(valor_doc, 0)) as total_valor_doc, SUM(COALESCE(volumen_doc, 0)) as total_volumen_doc')
                ->first();

            // Actualizar cotización
            Cotizacion::where('id', $idCotizacion)->update([
                'valor_doc' => $totales->total_valor_doc ?? 0,
                'volumen_doc' => $totales->total_volumen_doc ?? 0
            ]);
        } catch (\Exception $e) {
            Log::error('Error al actualizar totales de cotización: ' . $e->getMessage());
            throw $e;
        }
    }
    public function deleteProveedorFacturaComercial(Request $request, $idProveedor)
    {
        $proveedor = CotizacionProveedor::find($idProveedor);
        if (!$proveedor) {
            return response()->json([
                'success' => false,
                'message' => 'Proveedor no encontrado'
            ], 404);
        }

        $proveedor->factura_comercial = null;
        DocumentStatusSync::resetCoord2Pendiente($proveedor, 'invoice_status');
        $proveedor->save();
        return response()->json([
            'success' => true,
            'message' => 'Factura comercial eliminada correctamente'
        ]);
    }

    public function deleteProveedorExcelConfirmacion(Request $request, $idProveedor)
    {
        $proveedor = CotizacionProveedor::find($idProveedor);
        if (!$proveedor) {
            return response()->json([
                'success' => false,
                'message' => 'Proveedor no encontrado'
            ], 404);
        }

        $proveedor->excel_confirmacion = null;
        DocumentStatusSync::resetCoord2Pendiente($proveedor, 'excel_conf_status');
        $proveedor->excel_conf_form_cerrado = false;
        $proveedor->save();
        return response()->json([
            'success' => true,
            'message' => 'Excel de confirmación eliminada correctamente'
        ]);
    }


    public function deleteProveedorPackingList(Request $request, $idProveedor)
    {
        $proveedor = CotizacionProveedor::find($idProveedor);
        if (!$proveedor) {
            return response()->json([
                'success' => false,
                'message' => 'Proveedor no encontrado'
            ], 404);
        }

        $proveedor->packing_list = null;
        DocumentStatusSync::resetCoord2Pendiente($proveedor, 'packing_status');
        $proveedor->save();
        return response()->json([
            'success' => true,
            'message' => 'Packing list eliminada correctamente'
        ]);
    }

    /**
     * @OA\Post(
     *     path="/carga-consolidada/contenedor/documentacion/upload-file-documentation",
     *     tags={"Documentación"},
     *     summary="Subir archivo de documentación",
     *     description="Sube un archivo a una carpeta de documentación existente",
     *     operationId="uploadFileDocumentation",
     *     security={{"bearerAuth":{}}},
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\MediaType(
     *             mediaType="multipart/form-data",
     *             @OA\Schema(
     *                 @OA\Property(property="idFolder", type="integer"),
     *                 @OA\Property(property="idContenedor", type="integer"),
     *                 @OA\Property(property="file", type="string", format="binary")
     *             )
     *         )
     *     ),
     *     @OA\Response(response=200, description="Archivo subido exitosamente"),
     *     @OA\Response(response=400, description="Archivo no enviado o muy grande")
     * )
     *
     * Sube un archivo de documentación
     */
    public function uploadFileDocumentation(Request $request)
    {
        try {
            $idFolder = $request->idFolder;
            $idContenedor = $request->idContenedor;
            $user = JWTAuth::parseToken()->authenticate();
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Usuario no autenticado'
                ], 401);
            }

            // Validar que se haya enviado un archivo
            if (!$request->hasFile('file')) {
                return response()->json([
                    'success' => false,
                    'message' => 'No se ha enviado ningún archivo'
                ], 400);
            }

            $contenedor = Contenedor::find($idContenedor);
            $denied = $this->denySocioDocumentacionMutation($user, $contenedor);
            if ($denied) {
                return $denied;
            }

            $folder = DocumentacionFolder::find($idFolder);
            $esSocio = $this->esContenedorSocio($contenedor);
            if ($this->esFolderPackingListChina($folder, $esSocio)) {
                return response()->json([
                    'success' => false,
                    'message' => 'El Packing China se carga desde embarque y no se puede ree    mplazar aquí.',
                ], 403);
            }

            $file = $request->file('file');

            $maxFileSize = 200 * 1024 * 1024;
            if ($file->getSize() > $maxFileSize) {
                return response()->json([
                    'success' => false,
                    'message' => 'El archivo excede el tamaño máximo permitido (100MB)'
                ], 400);
            }

            // Validar extensión del archivo
            $fileExtension = strtolower($file->getClientOriginalExtension());

            // Packing Real (opcional): se guarda en el contenedor, no cierra China
            if ($this->esFolderPackingReal($folder, $esSocio)) {
                if (!$contenedor) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Contenedor no encontrado',
                    ], 404);
                }

                $filename = time() . '_' . uniqid() . '.' . $fileExtension;
                $path = 'agentecompra/documentacion/';
                $fileUrl = $this->storageStoreUpload($file, $path, $filename);
                $contenedor->update(['lista_embarque_real_url' => $fileUrl]);

                return response()->json([
                    'success' => true,
                    'message' => 'Packing Real subido correctamente',
                    'data' => array_merge([
                        'file_url' => $this->resolveDocumentationPublicUrl($fileUrl),
                        'label' => 'Packing Real',
                        'required' => false,
                    ], $contenedor->fresh()->packingEmbarquePayload(
                        fn ($u) => $this->resolveDocumentationPublicUrl($u)
                    )),
                ]);
            }

            // Generar nombre único para el archivo
            $filename = time() . '_' . uniqid() . '.' . $fileExtension;

            // Ruta de almacenamiento
            $path = 'agentecompra/documentacion/';

            // Guardar archivo
            $fileUrl = $this->storageStoreUpload($file, $path, $filename);

            Log::info('Archivo guardado:', [
                'original_name' => $file->getClientOriginalName(),
                'stored_path' => $fileUrl,
                'exists' => $this->objectStorage()->exists($fileUrl),
            ]);

            // Eliminar archivo anterior si existe
            DocumentacionFile::where('id_folder', $idFolder)
                ->where('id_contenedor', $idContenedor)
                ->delete();

            // Crear nuevo registro en la base de datos
            $documentacionFile = new DocumentacionFile();
            $documentacionFile->id_folder = $idFolder;
            $documentacionFile->file_url = $fileUrl;
            $documentacionFile->id_contenedor = $idContenedor;

            $documentacionFile->save();

            $folderName = $folder ? $folder->folder_name : 'Documento';
            $contenedorNombre = $contenedor ? $contenedor->carga : 'Contenedor';

            // Crear notificación para el perfil Coordinación
            if ($folder) {
                Notificacion::create([
                    'titulo' => 'Nuevo Documento Subido',
                    'mensaje' => "Se ha subido un nuevo documento en la carpeta '{$folderName}' para el contenedor {$contenedorNombre}",
                    'descripcion' => "Carpeta: {$folderName} | Contenedor: {$contenedorNombre} | Archivo: {$file->getClientOriginalName()} | Usuario: {$user->No_Nombres_Apellidos}",
                    'modulo' => Notificacion::MODULO_CARGA_CONSOLIDADA,
                    'rol_destinatario' => Usuario::ROL_COORDINACION,
                    'navigate_to' => "cargaconsolidada/completados/documentacion/{$idContenedor}",
                    'navigate_params' => [],
                    'tipo' => Notificacion::TIPO_INFO,
                    'icono' => 'mdi:file-upload',
                    'prioridad' => Notificacion::PRIORIDAD_MEDIA,
                    'referencia_tipo' => 'documentacion_upload',
                    'referencia_id' => $idContenedor,
                    'activa' => true,
                    'creado_por' => $user->ID_Usuario,
                    'configuracion_roles' => [
                        Usuario::ROL_COORDINACION => [
                            'titulo' => 'Documento Subido - Revisar',
                            'mensaje' => "Nuevo documento en '{$folderName}' para revisar",
                            'descripcion' => "Contenedor: {$contenedorNombre} | Archivo: {$file->getClientOriginalName()}"
                        ]
                    ]
                ]);
            }

            // Si es el folder 9 (productos), procesar Excel xlsx o xlsm
            if ($idFolder == 9 && ($fileExtension == 'xlsx' || $fileExtension == 'xlsm')) {
                //instance  ProductosController and call importExcel
                Log::info('Iniciando importación de productos desde Excel para contenedor: ' . $idContenedor);
                $productosController = new ProductosController();
                // Corregido: crear un nuevo Request correctamente y pasar los datos necesarios
                Log::info('Preparando Request para importExcel con archivo: ' . $file->getClientOriginalName());
                // Construir Request correctamente: poner idContenedor en el body (request)
                // y el UploadedFile en la bag de files. Algunos controladores esperan el archivo
                // en $request->files, no en $request->all().
                // Pasar el id del registro DocumentacionFile para que el import quede vinculado
                // y sea posible borrar luego por ese id. Antes se pasaba el id del contenedor,
                // lo que llevaba a inconsistencias si el request entrante no lo incluía.
                $newRequest = new Request([], ['idContenedor' => $documentacionFile->id], [], [], ['excel_file' => $file, 'file' => $file]);
                // Asegurar también explícitamente que los archivos estén en la colección files
                $newRequest->files->set('excel_file', $file);
                $newRequest->files->set('file', $file);
                // Forzar en ambos lugares (request bag y merged data) por si acaso
                $newRequest->request->set('idContenedor', $documentacionFile->id);
                $newRequest->merge(['idContenedor' => $documentacionFile->id]);
                Log::info('Llamando a importExcel con Request: idContenedor(DocumentacionFile id)=' . $newRequest->request->get('idContenedor') . ', original_idContenedor=' . $idContenedor . ', hasFile(excel_file)=' . ($newRequest->files->has('excel_file') ? 'yes' : 'no'));
                $productosController->importExcel($newRequest);
                Log::info('Importación de productos desde Excel completada para contenedor: ' . $idContenedor);
            }

            return response()->json([
                'success' => true,
                'message' => 'Archivo subido correctamente',
                'data' => [
                    'file_url' => $fileUrl,
                    'file_name' => $file->getClientOriginalName(),
                    'file_size' => $file->getSize()
                ]
            ]);
        } catch (\Exception $e) {
            Log::error('Error en uploadFileDocumentation: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al subir archivo: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Importa productos desde Excel (folder 9)
     */
    private function importarProductosDesdeExcel($file, $idContenedor)
    {
        try {
            // Aquí implementarías la lógica de importación de Excel
            // Por ahora solo registramos que se procesó
            Log::info('Procesando Excel de productos para contenedor: ' . $idContenedor);

            // Ejemplo básico de procesamiento con Laravel Excel
            // Excel::import(new ProductosImport($idContenedor), $file);

        } catch (\Exception $e) {
            Log::error('Error al importar productos desde Excel: ' . $e->getMessage());
        }
    }

    /**
     * Descarga síncrona (compatibilidad). El flujo principal es el job en segundo plano.
     */
    public function downloadFacturaComercial($idContenedor)
    {
        try {
            $outputPath = $this->generateFacturaComercialToPath($idContenedor);

            return response()->download($outputPath, 'factura_procesada_' . $idContenedor . '.xlsx')
                ->deleteFileAfterSend();
        } catch (\InvalidArgumentException $e) {
            $status = stripos($e->getMessage(), 'no se encontró') !== false ? 404 : 400;

            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], $status);
        } catch (\Exception $e) {
            Log::error('Error en downloadFacturaComercial: ' . $e->getMessage(), [
                'id_contenedor' => $idContenedor,
                'memory_peak' => memory_get_peak_usage(true),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Error al procesar archivos: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Valida que existan Factura Comercial, Packing List y Lista de Partidas en Excel.
     *
     * @return array{factura: string, packing: string, lista: string}
     */
    public function assertFacturaComercialSources($idContenedor): array
    {
        $facturaComercial = $this->getDocumentacionFile($idContenedor, 'Factura Comercial');
        if (!$facturaComercial) {
            throw new \InvalidArgumentException('No se encontró la factura comercial');
        }

        $packingList = $this->getDocumentacionFile($idContenedor, 'Packing List');
        if (!$packingList) {
            throw new \InvalidArgumentException('No se encontró el packing list');
        }

        $listaPartidas = $this->getDocumentacionFile($idContenedor, 'Lista de Partidas');
        if (!$listaPartidas) {
            throw new \InvalidArgumentException('No se encontró la lista de partidas');
        }

        if (!$this->isExcelFile($facturaComercial->file_url)) {
            throw new \InvalidArgumentException('La Factura Comercial no es un archivo de excel');
        }

        if (!$this->isExcelFile($packingList->file_url)) {
            throw new \InvalidArgumentException('El Packing List no es un archivo de excel');
        }

        if (!$this->isExcelFile($listaPartidas->file_url)) {
            throw new \InvalidArgumentException('La Lista de Partidas no es un archivo de excel');
        }

        return [
            'factura' => $this->getLocalPath($facturaComercial->file_url),
            'packing' => $this->getLocalPath($packingList->file_url),
            'lista' => $this->getLocalPath($listaPartidas->file_url),
        ];
    }

    /**
     * Genera el Excel procesado y devuelve la ruta temporal local.
     */
    public function generateFacturaComercialToPath($idContenedor): string
    {
        $originalMemoryLimit = ini_get('memory_limit');
        $originalMaxExecutionTime = ini_get('max_execution_time');
        $paths = $this->assertFacturaComercialSources($idContenedor);

        try {
            ini_set('memory_limit', (string) env('EXCEL_MEMORY_LIMIT', '2048M'));
            ini_set('max_execution_time', '300');

            return PhpSpreadsheetRuntime::run(function () use ($idContenedor, $paths) {
                $packingExcel = $this->loadSpreadsheet($paths['packing'], true, false);
                $itemToClientMap = $this->createItemToClientMap($packingExcel);
                $packingExcel->disconnectWorksheets();
                unset($packingExcel);

                $listaPartidasExcel = $this->loadSpreadsheet($paths['lista'], false, true);
                $customsIndex = $this->buildCustomsIndex($listaPartidasExcel);
                $listaPartidasExcel->disconnectWorksheets();
                unset($listaPartidasExcel);

                $objPHPExcel = $this->loadSpreadsheet($paths['factura'], false, true);

                $dataSystem = $this->getSystemData($idContenedor);
                Log::info('generateFacturaComercialToPath: datos del sistema', [
                    'id_contenedor' => $idContenedor,
                    'clientes' => is_countable($dataSystem) ? count($dataSystem) : 0,
                ]);

                $processedExcel = $this->processExcelFiles(
                    $objPHPExcel,
                    $itemToClientMap,
                    $customsIndex,
                    $dataSystem
                );

                $writer = new Xlsx($processedExcel);
                $outputPath = storage_path('app/public/temp/factura_procesada_' . $idContenedor . '_' . uniqid('', true) . '.xlsx');

                if (!file_exists(dirname($outputPath))) {
                    mkdir(dirname($outputPath), 0755, true);
                }

                $writer->save($outputPath);

                $processedExcel->disconnectWorksheets();
                unset($processedExcel, $writer);

                return $outputPath;
            });
        } finally {
            if ($originalMemoryLimit !== false && $originalMemoryLimit !== null) {
                ini_set('memory_limit', $originalMemoryLimit);
            }
            if ($originalMaxExecutionTime !== false && $originalMaxExecutionTime !== null) {
                ini_set('max_execution_time', $originalMaxExecutionTime);
            }
        }
    }

    /**
     * Carga un spreadsheet. readEmptyCells=false ahorra memoria pero altera fórmulas,
     * merges y el Excel de salida; solo usarlo en archivos auxiliares de solo datos.
     */
    private function loadSpreadsheet(string $path, bool $readDataOnly = false, bool $readEmptyCells = true): Spreadsheet
    {
        $reader = IOFactory::createReaderForFile($path);
        if ($reader instanceof IReader) {
            $reader->setReadDataOnly($readDataOnly);
            if (method_exists($reader, 'setReadEmptyCells')) {
                $reader->setReadEmptyCells($readEmptyCells);
            }
        }

        return $reader->load($path);
    }

    /**
     * Obtiene archivo de documentación por nombre de carpeta
     */
    private function getDocumentacionFile($idContenedor, $folderName)
    {
        return DB::table('contenedor_consolidado_documentacion_folders as main')
            ->join('contenedor_consolidado_documentacion_files as files', 'files.id_folder', '=', 'main.id')
            ->select('main.*', 'files.id as id_file', 'files.file_url')
            ->where('files.id_contenedor', $idContenedor)
            ->where('main.folder_name', $folderName)
            ->first();
    }

    /**
     * Valida si un archivo es Excel
     */
    private function isExcelFile($fileUrl)
    {
        $extension = strtolower(pathinfo($fileUrl, PATHINFO_EXTENSION));
        return in_array($extension, ['xls', 'xlsx', 'xlsm']);
    }

    /**
     * Obtiene datos del sistema para el contenedor
     */
    private function getSystemData($idContenedor)
    {
        return DB::table('contenedor_consolidado_cotizacion as main')
            ->join('contenedor_consolidado_tipo_cliente', 'main.id_tipo_cliente', '=', 'contenedor_consolidado_tipo_cliente.id')
            ->select('nombre', 'volumen', 'volumen_doc', 'valor_doc', 'valor_cot', 'volumen_china', 'name', 'vol_selected')
            ->where('id_contenedor', $idContenedor)
            ->whereNull('main.deleted_at')
            ->where('estado_cotizador', 'CONFIRMADO')
            ->whereNotNull('estado_cliente')
            ->whereNull('id_cliente_importacion')
            ->get();
    }

    /**
     * Procesa la factura comercial con el mapeo de packing y el índice aduanero ya extraídos.
     */
    private function processExcelFiles($facturaExcel, array $itemToClientMap, array $customsIndex, $dataSystem)
    {
        try {
            $sheet0 = $facturaExcel->getSheet(0);
            $lastClientInfo = $this->processFirstSheet($sheet0, $itemToClientMap, $dataSystem, $customsIndex);
            $this->processAdditionalSheets($facturaExcel, $itemToClientMap, $dataSystem, $customsIndex, $lastClientInfo);
            $this->applyFinalStyles($sheet0);

            return $facturaExcel;
        } catch (\Exception $e) {
            Log::error('Error procesando Excel: ' . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Crea mapeo de items a clientes desde todas las hojas del packing list
     */
    private function createItemToClientMap($packingExcel)
    {
        $itemToClientMap = [];
        $sheetCount = $packingExcel->getSheetCount();

        Log::info('Procesando packing list con ' . $sheetCount . ' hojas');

        // Procesar todas las hojas del packing list
        for ($sheetIndex = 0; $sheetIndex < $sheetCount; $sheetIndex++) {
            $sheet = $packingExcel->getSheet($sheetIndex);
            $highestRow = $sheet->getHighestRow();

            Log::info('Procesando hoja ' . $sheetIndex . ' del packing list, filas: ' . $highestRow);

            for ($row = 26; $row <= $highestRow; $row++) {
                $itemId = $sheet->getCell('B' . $row)->getValue();
                $client = $sheet->getCell('C' . $row)->getValue();

                // Primero agregar datos válidos si existen
                if (!empty($itemId) && !empty($client)) {
                    // Verificar si no contienen "TOTAL" antes de agregar
                    if (stripos(trim($itemId), "TOTAL") === false && stripos(trim($client), "TOTAL") === false) {
                        $cleanItemId = trim($itemId);
                        $cleanClient = trim($client);

                        // Manejar duplicados: crear claves únicas para items duplicados
                        $originalKey = $cleanItemId;
                        $counter = 1;

                        // Si ya existe este itemId, crear una variación única
                        while (isset($itemToClientMap[$cleanItemId])) {
                            $cleanItemId = $originalKey . '_' . $counter;
                            $counter++;
                        }

                        // Agregar múltiples variaciones del itemId para mayor compatibilidad
                        $itemToClientMap[$cleanItemId] = $cleanClient;
                        $itemToClientMap[strtoupper($cleanItemId)] = $cleanClient;
                        $itemToClientMap[strtolower($cleanItemId)] = $cleanClient;

                        // También mantener el original si es diferente
                        if ($cleanItemId !== $originalKey) {
                            // Crear array de clientes para el itemId original si no existe
                            if (!isset($itemToClientMap[$originalKey . '_ALL'])) {
                                $itemToClientMap[$originalKey . '_ALL'] = [];
                            }
                            if (!is_array($itemToClientMap[$originalKey . '_ALL'])) {
                                $itemToClientMap[$originalKey . '_ALL'] = [$itemToClientMap[$originalKey]];
                            }
                            $itemToClientMap[$originalKey . '_ALL'][] = $cleanClient;
                        }
                    }
                }

                // Luego verificar si debemos parar (después de procesar la fila actual)
                if (stripos(trim((string) $itemId), "TOTAL") !== false || stripos(trim((string) $client), "TOTAL") !== false) {
                    break;
                }
            }
        }

        Log::info('Mapeo packing list creado', ['elementos' => count($itemToClientMap)]);
        return $itemToClientMap;
    }

    /**
     * Busca el cliente para un itemId con múltiples estrategias de búsqueda
     */
    private function findClientForItem($itemToClientMap, $itemN)
    {
        if (empty($itemN)) {
            return '';
        }

        $cleanItemN = trim($itemN);

        // Estrategia 1: Búsqueda exacta
        if (isset($itemToClientMap[$cleanItemN])) {
            return $itemToClientMap[$cleanItemN];
        }

        // Estrategia 2: Búsqueda sin considerar mayúsculas/minúsculas
        if (isset($itemToClientMap[strtoupper($cleanItemN)])) {
            return $itemToClientMap[strtoupper($cleanItemN)];
        }

        if (isset($itemToClientMap[strtolower($cleanItemN)])) {
            return $itemToClientMap[strtolower($cleanItemN)];
        }

        // Estrategia 3: Búsqueda parcial (contiene) - SOLO para números
        if (is_numeric($cleanItemN)) {
            foreach ($itemToClientMap as $mappedItemId => $client) {
                // Solo buscar coincidencias parciales si ambos son números y tienen longitud similar
                if (is_numeric($mappedItemId) && abs(strlen($cleanItemN) - strlen($mappedItemId)) <= 1) {
                    if (stripos($mappedItemId, $cleanItemN) !== false || stripos($cleanItemN, $mappedItemId) !== false) {
                        return $client;
                    }
                }
            }
        }

        // Estrategia 4: Búsqueda removiendo espacios y caracteres especiales - SOLO si hay coincidencia exacta
        $normalizedItemN = preg_replace('/[^a-zA-Z0-9]/', '', $cleanItemN);
        foreach ($itemToClientMap as $mappedItemId => $client) {
            $normalizedMapped = preg_replace('/[^a-zA-Z0-9]/', '', $mappedItemId);
            if (strcasecmp($normalizedItemN, $normalizedMapped) === 0 && strlen($normalizedItemN) > 0) {
                return $client;
            }
        }

        return '';
    }

    /**
     * Procesa la primera hoja
     */
    private function processFirstSheet($sheet, $itemToClientMap, $dataSystem, array $customsIndex)
    {
        // Insertar columnas nuevas
        $sheet->insertNewColumnBefore('C', 2);
        $sheet->setCellValue('D25', 'CLIENTE');
        $sheet->setCellValue('C25', 'TIPO DE CLIENTE');

        try {
            $sheet->removeColumn('E');
        } catch (\Exception $e) {
            Log::warning('Error removiendo columna E: ' . $e->getMessage());
        }

        $sheet->setCellValue('R25', 'ADVALOREM');
        $sheet->setCellValue('S25', 'ISC');
        $sheet->setCellValue('T25', 'ANTIDUMPING');
        $sheet->setCellValue('U25', 'VOL. SISTEMA');

        // Aplicar estilos de encabezado
        $this->applyHeaderStyles($sheet);

        // Procesar filas de datos y obtener información del último cliente
        $lastClientInfo = $this->processDataRows($sheet, $itemToClientMap, $dataSystem, $customsIndex, 26);

        return $lastClientInfo;
    }

    /**
     * Aplica estilos de encabezado
     */
    private function applyHeaderStyles($sheet)
    {
        $styleArray = [
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                ]
            ]
        ];

        $sheet->getStyle('A25:Z25')->getFont()->setBold(true);
        $sheet->getStyle('A25:Z25')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle('R25:U25')->applyFromArray($styleArray);
    }

    /**
     * Procesa filas de datos
     */
    private function processDataRows($sheet, $itemToClientMap, $dataSystem, array $customsIndex, $startRow)
    {
        $highestRow = $sheet->getHighestRow();
        $currentClient = "";
        $clientStartRow = 0;
        $clientEndRow = 0;
        $pendingMerge = [];

        for ($row = $startRow; $row <= $highestRow; $row++) {
            $itemN = $sheet->getCell('B' . $row)->getValue();

            // Procesar datos válidos si no contiene TOTAL
            if (stripos(trim((string) $itemN), "TOTAL") === false) {
                // Obtener cliente - búsqueda mejorada
                $client = $this->findClientForItem($itemToClientMap, $itemN);

                // Solo procesar cliente y merge si hay un cliente válido
                if (!empty($client)) {
                    // Procesar cliente y merge
                    $this->processClientMerge($sheet, $row, $client, $currentClient, $clientStartRow, $clientEndRow, $pendingMerge);
                }

                // Buscar información aduanera
                $this->processCustomsInfo($sheet, $row, $itemN, $customsIndex);

                // Buscar datos del sistema
                $this->processSystemData($sheet, $row, $client, $dataSystem);

                // Aplicar estilos
                $this->applyRowStyles($sheet, $row);
            }

            // Verificar si contiene TOTAL después de procesar
            if (stripos(trim((string) $itemN), "TOTAL") !== false) {
                $this->processTotalRow($sheet, $row);
                break;
            }
        }

        // Aplicar merges pendientes (primera hoja, no es adicional)
        $this->applyPendingMerges($sheet, $pendingMerge, $currentClient, $clientStartRow, $clientEndRow, false);

        // Retornar información del último cliente para continuidad entre hojas
        return [
            'lastClient' => $currentClient,
            'lastClientStartRow' => $clientStartRow,
            'lastClientEndRow' => $clientEndRow,
            'lastProcessedRow' => $row - 1 // La última fila procesada antes del TOTAL
        ];
    }

    /**
     * Procesa fila de total
     */
    private function processTotalRow($sheet, $row)
    {
        try {
            $sheet->unmergeCells('B' . $row . ':P' . $row);
            $sheet->mergeCells('E' . $row . ':L' . $row);
        } catch (\Exception $e) {
            Log::warning('Error procesando fila total: ' . $e->getMessage());
        }
    }

    /**
     * Procesa merge de cliente
     */
    private function processClientMerge($sheet, $row, $client, &$currentClient, &$clientStartRow, &$clientEndRow, &$pendingMerge)
    {
        if ($client !== $currentClient) {
            if ($currentClient !== "" && $currentClient !== null && $clientStartRow > 0) {
                $pendingMerge[] = [
                    'client' => $currentClient,
                    'start' => $clientStartRow,
                    'end' => $clientEndRow
                ];
            }

            $currentClient = $client;
            $clientStartRow = $row;
        }

        $clientEndRow = $row;
        $sheet->setCellValue('D' . $row, $client);
    }

    /**
     * Indexa aduanas de Lista de Partidas una sola vez (item -> valores).
     *
     * @return array<string, array{adValorem: mixed, isc: mixed, antiDumping: mixed}>
     */
    private function buildCustomsIndex($listaPartidasExcel): array
    {
        $index = [];
        $sheetListaPartidas = $listaPartidasExcel->getSheet(0);
        $mergedCells = $sheetListaPartidas->getMergeCells();

        foreach ($mergedCells as $range) {
            [$startCell, $endCell] = explode(':', $range);
            if (!preg_match('/^B\d+$/', $startCell)) {
                continue;
            }

            $value = trim((string) $sheetListaPartidas->getCell($startCell)->getValue());
            if ($value === '' || isset($index[$value])) {
                continue;
            }

            preg_match('/\d+/', $startCell, $startMatches);
            preg_match('/\d+/', $endCell, $endMatches);
            $startRow = (int) $startMatches[0];
            $endRow = (int) $endMatches[0];

            for ($r = $startRow; $r <= $endRow; $r++) {
                $adValorem = $sheetListaPartidas->getCell('G' . $r)->getCalculatedValue();
                if (trim((string) $adValorem) === 'FTA') {
                    $adValorem = $sheetListaPartidas->getCell('H' . $r)->getCalculatedValue();
                }

                $index[$value] = [
                    'adValorem' => $adValorem,
                    'isc' => $sheetListaPartidas->getCell('I' . $r)->getValue(),
                    'antiDumping' => $sheetListaPartidas->getCell('J' . $r)->getValue(),
                ];
                break;
            }
        }

        Log::info('Índice aduanero creado', ['items' => count($index)]);

        return $index;
    }

    /**
     * Procesa información aduanera
     */
    private function processCustomsInfo($sheet, $row, $itemN, array $customsIndex)
    {
        $customs = $this->findCustomsForItem($customsIndex, $itemN);
        if ($customs === null) {
            return;
        }

        $isc = $customs['isc'];
        $antiDumping = $customs['antiDumping'];

        $sheet->setCellValue('R' . $row, $customs['adValorem']);
        $sheet->setCellValue('S' . $row, $isc == 0 ? '-' : $isc);
        $sheet->setCellValue('T' . $row, $antiDumping == 0 ? '-' : $antiDumping);
    }

    /**
     * Busca aduana del ítem. Mantiene la igualdad suelta (==) del código original:
     * "01" == 1 y "5.0" == 5 coinciden, el índice estricto no.
     */
    private function findCustomsForItem(array $customsIndex, $itemN): ?array
    {
        $key = trim((string) $itemN);
        if ($key === '') {
            return null;
        }

        if (isset($customsIndex[$key])) {
            return $customsIndex[$key];
        }

        foreach ($customsIndex as $indexedItem => $customs) {
            if ($indexedItem == $itemN || $indexedItem == $key) {
                return $customs;
            }
        }

        return null;
    }

    /**
     * Procesa datos del sistema
     */
    private function processSystemData($sheet, $row, $client, $dataSystem)
    {
        $volumen_cotizacion = "-";
        $volumen_selected = '';
        $volumen_china = "-";
        $volumen_doc = "-";
        $valor_doc = "-";
        $valor_cot = "-";
        $tipoCliente = "No existe en contenedor";

        $item = $this->findSystemClient($client, $dataSystem);
        if ($item !== null) {
            $volumen_cotizacion = $item->volumen;
            $volumen_china = $item->volumen_china;
            $volumen_selected = $item->vol_selected ?? '';
            $volumen_doc = $item->volumen_doc;
            $valor_doc = $item->valor_doc;
            $tipoCliente = $item->name;
        }

        // Seleccionar volumen apropiado
        if ($volumen_selected == 'volumen_doc') {
            $volumen_cotizacion = $volumen_doc;
        } elseif ($volumen_selected == 'volumen_china') {
            $volumen_cotizacion = $volumen_china;
        }

        $sheet->setCellValue('U' . $row, $volumen_cotizacion);
        $sheet->setCellValue('C' . $row, $tipoCliente);
    }

    /**
     * Busca el cliente del sistema: primero coincidencia exacta (normalizada) y, si no hay,
     * la más parecida. Evita que "Jhon Mamani 2" tome los datos de "Jhon Mamani".
     */
    private function findSystemClient($client, $dataSystem)
    {
        $target = $this->normalizeClientName($client);
        if ($target === '') {
            return null;
        }

        $best = null;
        $bestSimilarity = 0;
        foreach ($dataSystem as $item) {
            $candidate = $this->normalizeClientName($item->nombre);
            if ($candidate === $target) {
                return $item;
            }
            // Nombres con distintos números (ej. "Jhon Mamani" vs "Jhon Mamani 2") son clientes distintos
            if ($this->nameDigits($candidate) !== $this->nameDigits($target)) {
                continue;
            }
            $similarity = 0;
            similar_text($target, $candidate, $similarity);
            if ($similarity >= 85 && $similarity > $bestSimilarity) {
                $best = $item;
                $bestSimilarity = $similarity;
            }
        }

        return $best;
    }

    private function nameDigits($normalizedName)
    {
        preg_match_all('/\d+/', (string) $normalizedName, $m);

        return implode(' ', $m[0]);
    }

    /**
     * Aplica estilos a la fila
     */
    private function applyRowStyles($sheet, $row)
    {
        $styleArray = [
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                ]
            ]
        ];

        $sheet->getStyle('R' . $row . ':U' . $row)->applyFromArray($styleArray);
        $sheet->getStyle('R' . $row . ':U' . $row)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle('R' . $row . ':U' . $row)->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);
        $sheet->getStyle('R' . $row)->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_PERCENTAGE_00);
        $sheet->getStyle('S' . $row)->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_PERCENTAGE_00);
    }

    /**
     * Desmerge celdas de forma segura sin lanzar errores
     */
    private function safeUnmergeCells($sheet, $cellAddress)
    {
        try {
            // Obtener todas las celdas mergeadas
            $mergedCells = $sheet->getMergeCells();

            foreach ($mergedCells as $mergedRange) {
                // Si la celda está dentro del rango mergeado, desmergear
                if ($this->isCellInRange($cellAddress, $mergedRange)) {
                    $sheet->unmergeCells($mergedRange);
                    Log::info('🔓 Desmergeado: ' . $mergedRange . ' (contiene ' . $cellAddress . ')');
                    break;
                }
            }
        } catch (\Exception $e) {
            // Silenciar errores de unmerge - puede que la celda no esté mergeada
            Log::info('ℹ️ No se pudo desmergar ' . $cellAddress . ': ' . $e->getMessage());
        }
    }

    /**
     * Verifica si una celda está dentro de un rango
     */
    private function isCellInRange($cellAddress, $range)
    {
        try {
            // Parsear la celda objetivo
            $coordinate = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::coordinateFromString($cellAddress);
            $cellCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($coordinate[0]);
            $cellRow = $coordinate[1];

            // Parsear el rango (ej: "C5:C7" -> ["C5", "C7"])
            $rangeParts = explode(':', $range);
            if (count($rangeParts) !== 2) {
                return false;
            }

            // Parsear coordenadas de inicio y fin del rango
            $startCoordinate = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::coordinateFromString($rangeParts[0]);
            $endCoordinate = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::coordinateFromString($rangeParts[1]);

            $startCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($startCoordinate[0]);
            $startRow = $startCoordinate[1];
            $endCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($endCoordinate[0]);
            $endRow = $endCoordinate[1];

            // Verificar si la celda está dentro del rango
            return ($cellCol >= $startCol && $cellCol <= $endCol && $cellRow >= $startRow && $cellRow <= $endRow);
        } catch (\Exception $e) {
            Log::warning('Error verificando si celda está en rango: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Aplica merges pendientes
     */
    private function applyPendingMerges($sheet, $pendingMerge, $currentClient, $clientStartRow, $clientEndRow, $isAdditionalSheet = false)
    {
        if ($currentClient !== "" && $currentClient !== null && $clientStartRow > 0) {
            $pendingMerge[] = [
                'client' => $currentClient,
                'start' => $clientStartRow,
                'end' => $clientEndRow
            ];
        }

        foreach ($pendingMerge as $merge) {
            if ($merge['start'] < $merge['end'] && $merge['start'] > 0 && $merge['end'] > 0) {
                try {
                    Log::info('🔗 Procesando merge para cliente: ' . $merge['client'] . ' desde fila ' . $merge['start'] . ' hasta ' . $merge['end']);

                    // Primero desmergar todas las celdas en el rango para evitar conflictos
                    for ($row = $merge['start']; $row <= $merge['end']; $row++) {
                        $this->safeUnmergeCells($sheet, 'C' . $row);
                        $this->safeUnmergeCells($sheet, 'D' . $row);
                        $this->safeUnmergeCells($sheet, 'U' . $row);
                    }

                    // Ahora aplicar los nuevos merges
                    $sheet->mergeCells('C' . $merge['start'] . ':C' . $merge['end']);
                    $sheet->mergeCells('D' . $merge['start'] . ':D' . $merge['end']);
                    $sheet->mergeCells('U' . $merge['start'] . ':U' . $merge['end']);

                    // Re-aplicar formatos numéricos al rango extendido COMPLETO
                    // IMPORTANTE: Para columnas mergeadas (U), aplicar formato solo a la primera celda
                    // Para columnas NO mergeadas (R, S, O, Q), aplicar formato a todas las filas
                    
                    // Aplicar formatos a TODAS las filas para columnas no mergeadas
                    for ($row = $merge['start']; $row <= $merge['end']; $row++) {
                        // Para hojas adicionales, SIEMPRE aplicar formatos a columnas O y Q (no mergeadas)
                        // Usar formato de contabilidad con 2 decimales (igual que la primera hoja)
                        // Esto asegura que todas las filas del rango extendido tengan el formato correcto
                        if ($isAdditionalSheet) {
                            // Formato de contabilidad USD con 2 decimales
                            $sheet->getStyle('O' . $row)->getNumberFormat()->setFormatCode('_("$"* #,##0.00_);_("$"* (#,##0.00);_("$"* "-"??_);_(@_)');
                            $sheet->getStyle('Q' . $row)->getNumberFormat()->setFormatCode('_("$"* #,##0.00_);_("$"* (#,##0.00);_("$"* "-"??_);_(@_)');
                        }
                        // Aplicar formato a columnas R y S (no mergeadas) en todas las filas
                        $sheet->getStyle('R' . $row)->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_PERCENTAGE_00);
                        $sheet->getStyle('S' . $row)->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_PERCENTAGE_00);
                    }
                    
                    // Aplicar formato a columna U (mergeada) solo a la primera celda del merge (la visible)
                    $sheet->getStyle('U' . $merge['start'])->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_NUMBER_00);

                    Log::info('✅ Merge aplicado exitosamente para cliente: ' . $merge['client'] . ' con formatos reaplicados');
                } catch (\Exception $e) {
                    Log::error('❌ Error merging cells for client ' . $merge['client'] . ': ' . $e->getMessage());
                }
            }
        }
    }

    /**
     * Procesa merge de cliente para hojas adicionales
     */
    private function processAdditionalClientMerge($sheet, $row, $client, &$currentClient, &$clientStartRow, &$clientEndRow, &$pendingMerge)
    {
        // Usar isNameMatch para comparar clientes, no comparación estricta
        // Esto permite detectar el mismo cliente incluso si hay diferencias menores (espacios, acentos, etc.)
        $isSameClient = !empty($currentClient) && $this->isNameMatch($client, $currentClient);
        
        if (!$isSameClient) {
            // Si hay un cliente anterior válido, guardarlo para merge
            if ($currentClient !== "" && $currentClient !== null && $clientStartRow > 0) {
                $pendingMerge[] = [
                    'client' => $currentClient,
                    'start' => $clientStartRow,
                    'end' => $clientEndRow
                ];
            }

            // Iniciar nuevo cliente
            $currentClient = $client;
            $clientStartRow = $row;
        } else {
            // Si es el mismo cliente que el último de la hoja anterior, extender el merge
            // El merge del último cliente ya fue aplicado al final de la hoja anterior,
            // así que necesitamos desmergearlo y volver a aplicarlo con el rango extendido
            if ($clientStartRow > 0 && $clientEndRow > 0 && $clientEndRow >= $clientStartRow) {
                try {
                    Log::info('🔄 Cliente continuo detectado: ' . $currentClient . ' - Extendiendo merge desde fila ' . $clientStartRow . ' hasta ' . $row);
                    
                    for ($r = $clientStartRow; $r <= $clientEndRow; $r++) {
                        $this->safeUnmergeCells($sheet, 'C' . $r);
                        $this->safeUnmergeCells($sheet, 'D' . $r);
                        $this->safeUnmergeCells($sheet, 'U' . $r);
                        
                        // Formato de contabilidad USD con 2 decimales (igual que la primera hoja)
                        $sheet->getStyle('O' . $r)->getNumberFormat()->setFormatCode('_("$"* #,##0.00_);_("$"* (#,##0.00);_("$"* "-"??_);_(@_)');
                        $sheet->getStyle('Q' . $r)->getNumberFormat()->setFormatCode('_("$"* #,##0.00_);_("$"* (#,##0.00);_("$"* "-"??_);_(@_)');
                    }
                    
                    Log::info('✅ Celdas desmergeadas y formatos O/Q reaplicados para extender merge del cliente continuo');
                } catch (\Exception $e) {
                    Log::warning('⚠️ Error al desmergear cliente continuo (continuando de todas formas): ' . $e->getMessage());
                }
            }
            // Mantener clientStartRow desde donde empezó en la hoja anterior
            // No cambiar currentClient ni clientStartRow
            // El merge se aplicará al final con el rango extendido (clientStartRow hasta la nueva clientEndRow)
        }

        $clientEndRow = $row;
    }

    /**
     * Procesa hojas adicionales
     */
    private function processAdditionalSheets($facturaExcel, $itemToClientMap, $dataSystem, array $customsIndex, $lastClientInfo)
    {
        $sheetCount = $facturaExcel->getSheetCount();
        if ($sheetCount <= 1) return;

        $sheet0 = $facturaExcel->getSheet(0);
        $highestFirstSheetRow = $this->getHighestRowFirstSheet($facturaExcel);
        Log::info('Procesando hojas adicionales de factura', [
            'hojas' => $sheetCount,
            'fila_insercion' => $highestFirstSheetRow,
        ]);

        for ($i = 1; $i < $sheetCount; $i++) {
            $sheet = $facturaExcel->getSheet($i);
            $lastClientInfo = $this->processAdditionalSheet($sheet, $sheet0, $itemToClientMap, $dataSystem, $customsIndex, $highestFirstSheetRow, $lastClientInfo);
        }
    }

    /**
     * Obtiene la fila más alta de la primera hoja (donde insertar elementos de hojas adicionales)
     */
    private function getHighestRowFirstSheet($facturaExcel)
    {
        $sheet0 = $facturaExcel->getSheet(0);
        $highestRow = $sheet0->getHighestRow();
        $lastValidRow = $highestRow;

        for ($row = 26; $row <= $highestRow; $row++) {
            $itemN = $sheet0->getCell('B' . $row)->getValue();

            // Si encontramos TOTAL, la posición de inserción debe ser DESPUÉS del último elemento válido
            if (stripos(trim((string) $itemN), "TOTAL") !== false) {
                // Retornar la fila de TOTAL para insertar ANTES de ella
                return $row;
            }

            // Si no es TOTAL y tiene contenido, actualizar última fila válida
            if (!empty(trim((string) $itemN))) {
                $lastValidRow = $row + 1; // +1 para insertar después
            }
        }

        return $lastValidRow;
    }

    /**
     * Procesa hoja adicional
     */
    private function processAdditionalSheet($sheet, $sheet0, $itemToClientMap, $dataSystem, array $customsIndex, &$highestFirstSheetRow, $lastClientInfo)
    {
        $highestRow = $sheet->getHighestRow();
        $startIndex = 26;

        // Variables para manejar merge de clientes - inicializar con info de hoja anterior
        $currentClient = $lastClientInfo['lastClient'] ?? "";
        // Si hay un último cliente, usar su startRow para continuar el merge si es el mismo cliente
        $clientStartRow = $lastClientInfo['lastClientStartRow'] ?? 0;
        $clientEndRow = $lastClientInfo['lastClientEndRow'] ?? 0;
        $pendingMerge = [];

        for ($row = $startIndex; $row <= $highestRow; $row++) {
            $itemN = $sheet->getCell('B' . $row)->getValue();

            // Procesar datos válidos si no contiene TOTAL
            if (stripos(trim((string) $itemN), "TOTAL") === false) {
                // Insertar nueva fila
                $sheet0->insertNewRowBefore($highestFirstSheetRow, 1);

                // Copiar datos del producto
                $this->copyProductData($sheet, $sheet0, $row, $highestFirstSheetRow);

                // Procesar cliente y datos del sistema - búsqueda mejorada
                $client = $this->findClientForItem($itemToClientMap, $itemN);

                // Solo escribir cliente y procesar merge si hay un cliente válido
                if (!empty($client)) {
                    // ESCRIBIR EL CLIENTE EN LA COLUMNA D
                    $sheet0->setCellValue('D' . $highestFirstSheetRow, $client);

                    // Procesar merge de cliente (similar a processClientMerge pero adaptado)
                    $this->processAdditionalClientMerge($sheet0, $highestFirstSheetRow, $client, $currentClient, $clientStartRow, $clientEndRow, $pendingMerge);
                }

                $this->processSystemData($sheet0, $highestFirstSheetRow, $client, $dataSystem);

                // Procesar información aduanera
                $this->processCustomsInfo($sheet0, $highestFirstSheetRow, $itemN, $customsIndex);

                // Aplicar estilos
                $this->applyAdditionalRowStyles($sheet0, $highestFirstSheetRow);

                $highestFirstSheetRow++;
            }

            // Verificar si contiene TOTAL después de procesar
            if (stripos(trim((string) $itemN), "TOTAL") !== false) {
                break;
            }
        }

        // Aplicar merges pendientes al final (hoja adicional, pasar true)
        $this->applyPendingMerges($sheet0, $pendingMerge, $currentClient, $clientStartRow, $clientEndRow, true);

        // Retornar información del último cliente para la siguiente hoja
        return [
            'lastClient' => $currentClient,
            'lastClientStartRow' => $clientStartRow,
            'lastClientEndRow' => $clientEndRow,
            'lastProcessedRow' => $highestFirstSheetRow - 1
        ];
    }

    /**
     * Copia datos del producto
     */
    private function copyProductData($sourceSheet, $targetSheet, $sourceRow, $targetRow)
    {
        $targetSheet->setCellValue('B' . $targetRow, $sourceSheet->getCell('B' . $sourceRow)->getValue());
        $targetSheet->setCellValue('E' . $targetRow, $sourceSheet->getCell('D' . $sourceRow)->getValue());
        $targetSheet->setCellValue('M' . $targetRow, $sourceSheet->getCell('L' . $sourceRow)->getValue());
        $targetSheet->setCellValue('N' . $targetRow, $sourceSheet->getCell('M' . $sourceRow)->getValue());
        $targetSheet->setCellValue('O' . $targetRow, $sourceSheet->getCell('N' . $sourceRow)->getValue());
        $targetSheet->setCellValue('P' . $targetRow, $sourceSheet->getCell('O' . $sourceRow)->getValue());
        $targetSheet->setCellValue('Q' . $targetRow, '=M' . $targetRow . '*O' . $targetRow);

        // Merge de celdas
        $targetSheet->mergeCells('E' . $targetRow . ':L' . $targetRow);
    }

    /**
     * Aplica estilos a fila adicional
     */
    private function applyAdditionalRowStyles($sheet, $row)
    {
        $styleArray = [
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                ]
            ]
        ];

        $sheet->getStyle('R' . $row . ':U' . $row)->applyFromArray($styleArray);
        $sheet->getStyle('R' . $row . ':U' . $row)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle('R' . $row . ':U' . $row)->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);
        // Formato de contabilidad USD con 2 decimales (igual que la primera hoja)
        $sheet->getStyle('O' . $row)->getNumberFormat()->setFormatCode('_("$"* #,##0.00_);_("$"* (#,##0.00);_("$"* "-"??_);_(@_)');
        $sheet->getStyle('Q' . $row)->getNumberFormat()->setFormatCode('_("$"* #,##0.00_);_("$"* (#,##0.00);_("$"* "-"??_);_(@_)');
        $sheet->getStyle('R' . $row)->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_PERCENTAGE_00);
        $sheet->getStyle('S' . $row)->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_PERCENTAGE_00);
        // Aplicar formato numérico con 2 decimales para columna U (volumen)
        $sheet->getStyle('U' . $row)->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_NUMBER_00);
    }

    /**
     * Aplica estilos finales
     */
    private function applyFinalStyles($sheet)
    {
        $highestRow = $sheet->getHighestRow();

        // Configurar dimensiones de columnas
        $sheet->getColumnDimension('C')->setWidth(30);
        $sheet->getColumnDimension('D')->setWidth(60);
        $sheet->getColumnDimension('R')->setWidth(20);
        $sheet->getColumnDimension('S')->setWidth(25);
        $sheet->getColumnDimension('T')->setWidth(25);
        $sheet->getColumnDimension('U')->setWidth(15);

        // Aplicar colores de fondo
        $this->applyBackgroundColors($sheet, $highestRow);

        // Configurar fórmulas de totales
        $this->setTotalFormulas($sheet, $highestRow);
    }

    /**
     * Aplica colores de fondo
     */
    private function applyBackgroundColors($sheet, $highestRow)
    {
        $startColumn = 26;

        if ($highestRow > 1) {
            // Columna C - Rosa
            $sheet->getStyle('C' . $startColumn . ':C' . ($highestRow - 1))->getFill()
                ->setFillType(Fill::FILL_SOLID)
                ->getStartColor()->setRGB('f5b7b1');

            // Columna D - Gris
            $sheet->getStyle('D' . $startColumn . ':D' . ($highestRow - 1))->getFill()
                ->setFillType(Fill::FILL_SOLID)
                ->getStartColor()->setRGB('dcdde1');

            // Columnas R, S y T - Azul cielo
            $sheet->getStyle('R' . $startColumn . ':T' . ($highestRow - 1))->getFill()
                ->setFillType(Fill::FILL_SOLID)
                ->getStartColor()->setRGB('85c1e9');

            // Columna U - Rosa
            $sheet->getStyle('U' . $startColumn . ':U' . ($highestRow - 1))->getFill()
                ->setFillType(Fill::FILL_SOLID)
                ->getStartColor()->setRGB('f5b7b1');
        }
    }

    /**
     * Configura fórmulas de totales
     */
    private function setTotalFormulas($sheet, $highestRow)
    {
        $startColumn = 26;

        if ($highestRow > 0 && ($highestRow - 1) > 0) {
            $sheet->setCellValue('Q' . $highestRow, '=SUM(Q' . $startColumn . ':Q' . ($highestRow - 1) . ')');
            $sheet->setCellValue('U' . $highestRow, '=SUM(U' . $startColumn . ':U' . ($highestRow - 1) . ')');
        }
    }

    /**
     * Verifica si dos nombres coinciden con normalización avanzada
     */
    private function isNameMatch($name1, $name2)
    {
        // Normalizar ambos nombres
        $normalized1 = $this->normalizeClientName($name1);
        $normalized2 = $this->normalizeClientName($name2);

        Log::info('Comparando clientes: "' . $name1 . '" (' . $normalized1 . ') vs "' . $name2 . '" (' . $normalized2 . ')');

        // Comparación exacta
        if ($normalized1 === $normalized2) {
            Log::info('✅ Coincidencia exacta encontrada');
            return true;
        }

        // Nombres con distintos números (ej. "Jhon Mamani" vs "Jhon Mamani 2") son clientes distintos
        if ($this->nameDigits($normalized1) !== $this->nameDigits($normalized2)) {
            return false;
        }

        // Comparación de similitud (85% o más)
        $similarity = 0;
        similar_text($normalized1, $normalized2, $similarity);
        if ($similarity >= 85) {
            Log::info('✅ Coincidencia por similitud encontrada: ' . round($similarity, 2) . '%');
            return true;
        }

        Log::info('❌ No hay coincidencia (similitud: ' . round($similarity, 2) . '%)');
        return false;
    }

    /**
     * Normaliza un nombre de cliente para comparación
     */
    private function normalizeClientName($name)
    {
        if (empty($name)) {
            return '';
        }

        // Convertir a string si no lo es
        $name = (string) $name;

        // Convertir a minúsculas
        $name = mb_strtolower($name, 'UTF-8');

        // Remover acentos y caracteres especiales
        $name = $this->removeAccents($name);

        // Remover caracteres que no sean letras, números o espacios
        $name = preg_replace('/[^a-z0-9\s]/', '', $name);

        // Normalizar espacios (múltiples espacios a uno solo)
        $name = preg_replace('/\s+/', ' ', $name);

        // Quitar espacios al inicio y final
        $name = trim($name);

        return $name;
    }

    /**
     * Remueve acentos de un texto
     */
    private function removeAccents($text)
    {
        $accents = [
            'á' => 'a',
            'à' => 'a',
            'ä' => 'a',
            'â' => 'a',
            'ā' => 'a',
            'ã' => 'a',
            'é' => 'e',
            'è' => 'e',
            'ë' => 'e',
            'ê' => 'e',
            'ē' => 'e',
            'í' => 'i',
            'ì' => 'i',
            'ï' => 'i',
            'î' => 'i',
            'ī' => 'i',
            'ó' => 'o',
            'ò' => 'o',
            'ö' => 'o',
            'ô' => 'o',
            'ō' => 'o',
            'õ' => 'o',
            'ú' => 'u',
            'ù' => 'u',
            'ü' => 'u',
            'û' => 'u',
            'ū' => 'u',
            'ñ' => 'n',
            'ç' => 'c'
        ];

        return strtr($text, $accents);
    }
    /**
     * @OA\Delete(
     *     path="/carga-consolidada/contenedor/documentacion/delete/{idFile}",
     *     tags={"Documentación"},
     *     summary="Eliminar archivo de documentación",
     *     description="Elimina un archivo de documentación específico",
     *     operationId="deleteFileDocumentation",
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(name="idFile", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Archivo eliminado exitosamente"),
     *     @OA\Response(response=404, description="Archivo no encontrado")
     * )
     */
    public function deleteFileDocumentation(Request $request, $idFile)
    {
        $file = DocumentacionFile::query()->whereKey($idFile)->first();
        if (!$file) {
            return response()->json([
                'success' => false,
                'message' => 'Archivo no encontrado'
            ], 404);
        }

        $user = JWTAuth::user();
        $contenedor = Contenedor::find($file->id_contenedor);
        $denied = $this->denySocioDocumentacionMutation($user, $contenedor);
        if ($denied) {
            return $denied;
        }

        $folder = DocumentacionFolder::find($file->id_folder);
        if ($this->esFolderPackingListChina($folder, $this->esContenedorSocio($contenedor))) {
            return response()->json([
                'success' => false,
                'message' => 'El Packing China no se elimina desde esta vista.',
            ], 403);
        }

        Log::info('deleteFileDocumentation invoked for idFile=' . $idFile . ', id_folder=' . ($file->id_folder ?? 'NULL') . ', id_contenedor=' . ($file->id_contenedor ?? 'NULL') . ', file_url=' . ($file->file_url ?? 'NULL'));

        // Intentar eliminar imports vinculados a este archivo (aplica a folder 9 y también a otros folders)
        try {
            $productosController = new ProductosController();

            // Intentar localizar imports por varios criterios para ser robustos
            $filename = basename($file->file_url);

            $imports = ImportProducto::where(function ($q) use ($file, $filename) {
                $q->where('id_contenedor_consolidado_documentacion_files', $file->id)
                  ->orWhere('id_contenedor_consolidado_documentacion_files', $file->id_contenedor)
                  ->orWhere('ruta_archivo', 'like', '%' . $filename . '%');
            })->get();

            Log::info('deleteFileDocumentation: imports query completed, found count=' . ($imports ? $imports->count() : 0));
            foreach ($imports as $impLog) {
                Log::info('deleteFileDocumentation: matched import id=' . $impLog->id . ', id_contenedor_consolidado_documentacion_files=' . ($impLog->id_contenedor_consolidado_documentacion_files ?? 'NULL') . ', ruta_archivo=' . ($impLog->ruta_archivo ?? 'NULL'));
            }

            foreach ($imports as $import) {
                try {
                    // Llamar al método existente en ProductosController que elimina la importación por id
                    Log::info('deleteFileDocumentation: calling ProductosController::deleteExcel for import id=' . $import->id);
                    $res = $productosController->deleteExcel($import->id);
                    try {
                        // Intentar loguear el contenido de la respuesta si existe
                        if (is_object($res) && method_exists($res, 'getContent')) {
                            Log::info('deleteFileDocumentation: deleteExcel response: ' . $res->getContent());
                        }
                    } catch (\Exception $e) {
                        Log::warning('deleteFileDocumentation: could not log deleteExcel response: ' . $e->getMessage());
                    }
                } catch (\Exception $e) {
                    Log::error('Error calling deleteExcel for import id=' . $import->id . ': ' . $e->getMessage());
                }
            }

            // Si no se encontró ningún import vinculado, aplicar borrados alternativos
            if (count($imports) === 0) {
                Log::info('deleteFileDocumentation: no imports matched - applying fallback deletion');
                // Fallback 1: eliminar por idContenedor (si los productos fueron importados con idContenedor)
                try {
                    $deletedByCont = ProductoImportadoExcel::where('idContenedor', $file->id_contenedor)->delete();
                    Log::info('deleteFileDocumentation: fallback deleted productos by idContenedor=' . $file->id_contenedor . ' count=' . $deletedByCont);
                } catch (\Exception $e) {
                    Log::warning('deleteFileDocumentation: error deleting productos by idContenedor: ' . $e->getMessage());
                }

                // Fallback 2: eliminar por ventana temporal alrededor de la fecha de creación del archivo
                if ($file->created_at) {
                    try {
                        $start = Carbon::parse($file->created_at)->subMinutes(5)->toDateTimeString();
                        $end = Carbon::parse($file->created_at)->addMinutes(60)->toDateTimeString();
                        $deletedByTime = ProductoImportadoExcel::whereNull('idContenedor')
                            ->whereBetween('created_at', [$start, $end])
                            ->delete();
                        Log::info('deleteFileDocumentation: fallback deleted productos by time window (' . $start . ' - ' . $end . ') count=' . $deletedByTime);
                    } catch (\Exception $e) {
                        Log::warning('deleteFileDocumentation: error deleting productos by time window: ' . $e->getMessage());
                    }
                }
            }
        } catch (\Exception $e) {
            Log::error('Error al buscar/eliminar imports asociados al DocumentacionFile id=' . $file->id . ': ' . $e->getMessage());
        }

        // Eliminar el registro del archivo de documentación
        try {
            $file->delete();
        } catch (\Exception $e) {
            Log::error('Error al eliminar DocumentacionFile id=' . $idFile . ': ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al eliminar archivo: ' . $e->getMessage()
            ], 500);
        }

        return response()->json([
            'success' => true,
            'message' => 'Archivo eliminado correctamente'
        ]);
    }

    /**
     * @OA\Get(
     *     path="/carga-consolidada/contenedor/documentacion/download-zip/{idContenedor}",
     *     tags={"Documentación"},
     *     summary="Descargar documentación en ZIP",
     *     description="Descarga toda la documentación de un contenedor en formato ZIP",
     *     operationId="downloadDocumentacionZip",
     *     security={{"bearerAuth":{}}},
     *     @OA\Parameter(name="idContenedor", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Archivo ZIP descargado"),
     *     @OA\Response(response=404, description="No se encontraron archivos")
     * )
     *
     * Descarga la documentación completa en formato ZIP
     */
    public function downloadDocumentacionZip($id)
    {
        try {
            if (!Contenedor::where('id', $id)->exists()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Contenedor no encontrado'
                ], 404);
            }

            // Obtener carpetas y archivos de documentación
            $folders = DB::table('contenedor_consolidado_documentacion_folders as main')
                ->join('contenedor_consolidado_documentacion_files as files', 'files.id_folder', '=', 'main.id')
                ->select('main.*', 'files.id as id_file', 'files.file_url')
                ->where('files.id_contenedor', $id)
                ->get();

            if ($folders->isEmpty()) {
                return response()->json([
                    'success' => false,
                    'message' => 'No se encontraron archivos de documentación para este contenedor'
                ], 404);
            }

            // Crear nombre del archivo ZIP
            $zipName = 'contenedor_' . $id . '_' . time() . '.zip';
            $zipPath = storage_path('app/public/temp/' . $zipName);

            // Crear directorio temporal si no existe
            $tempDir = dirname($zipPath);
            if (!file_exists($tempDir)) {
                $created = mkdir($tempDir, 0755, true);
                Log::info('Directorio temporal creado: ' . $tempDir . ' - Resultado: ' . ($created ? 'exitoso' : 'fallido'));
            } else {
                Log::info('Directorio temporal ya existe: ' . $tempDir);
            }

            // Verificar permisos del directorio
            if (is_dir($tempDir)) {
                Log::info('Permisos del directorio temporal: ' . substr(sprintf('%o', fileperms($tempDir)), -4));
                Log::info('Directorio es escribible: ' . (is_writable($tempDir) ? 'SÍ' : 'NO'));
            }

            // Eliminar ZIP anterior si existe
            if (file_exists($zipPath)) {
                $deleted = unlink($zipPath);
                Log::info('ZIP anterior eliminado: ' . $zipPath . ' - Resultado: ' . ($deleted ? 'exitoso' : 'fallido'));
            }

            $zip = new \ZipArchive();

            Log::info('Intentando crear ZIP en: ' . $zipPath);
            Log::info('Directorio temporal existe: ' . (is_dir($tempDir) ? 'SÍ' : 'NO'));
            Log::info('Directorio temporal es escribible: ' . (is_writable($tempDir) ? 'SÍ' : 'NO'));

            if ($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === TRUE) {
                $filesAdded = 0;

                // Agregar archivos al ZIP
                foreach ($folders as $folder) {
                    if (empty($folder->file_url)) {
                        continue; // Saltar si no hay archivo
                    }

                    Log::info('Procesando archivo para ZIP:', [
                        'folder_name' => $folder->folder_name,
                        'file_url' => $folder->file_url,
                        'id_contenedor' => $id
                    ]);

                    // Verificar si es una URL externa o ruta local
                    if (filter_var($folder->file_url, FILTER_VALIDATE_URL)) {
                        Log::info('Archivo es URL externa, saltando: ' . $folder->file_url);
                        continue; // Saltar archivos externos
                    }

                    $fileFound = false;
                    $finalFilePath = null;

                    try {
                        $relative = $this->objectStorage()->normalizeRelativePath($folder->file_url);
                        if ($relative && $this->objectStorage()->exists($relative)) {
                            $finalFilePath = $this->storageLocalPath($relative);
                            $fileFound = is_readable($finalFilePath);
                        }
                    } catch (\Throwable $e) {
                        Log::warning('No se pudo resolver archivo para ZIP: ' . $e->getMessage(), [
                            'file_url' => $folder->file_url,
                        ]);
                    }

                    if ($fileFound && $finalFilePath) {
                        // Obtener nombre del archivo
                        $fileName = basename($folder->file_url);

                        // Normalizar nombre del archivo (remover caracteres especiales)
                        $fileName = $this->sanitizeFileName($fileName);

                        // Crear estructura de carpetas en el ZIP
                        $zipFilePath = $folder->folder_name . '/' . $fileName;

                        // Agregar archivo al ZIP
                        if ($zip->addFile($finalFilePath, $zipFilePath)) {
                            $filesAdded++;
                            Log::info('Archivo agregado al ZIP exitosamente: ' . $zipFilePath);
                        } else {
                            Log::warning('No se pudo agregar al ZIP: ' . $finalFilePath);
                        }
                    } else {
                        Log::warning('Archivo local no encontrado en ninguna ruta:', [
                            'file_url' => $folder->file_url,
                            'tried_paths' => $filePaths
                        ]);
                    }
                }

                $closeResult = $zip->close();
                Log::info('ZIP cerrado - Resultado: ' . ($closeResult ? 'exitoso' : 'fallido'));

                if (!$closeResult) {
                    Log::error('Error al cerrar ZIP: ' . $zip->getStatusString());
                    return response()->json([
                        'success' => false,
                        'message' => 'Error al cerrar archivo ZIP'
                    ], 500);
                }

                if ($filesAdded === 0) {
                    return response()->json([
                        'success' => false,
                        'message' => 'No se pudieron agregar archivos al ZIP'
                    ], 500);
                }

                // Verificar que el archivo ZIP existe antes de descargarlo
                Log::info('Verificando archivo ZIP después de cerrarlo...');
                Log::info('Ruta del ZIP: ' . $zipPath);
                Log::info('Archivo existe: ' . (file_exists($zipPath) ? 'SÍ' : 'NO'));

                if (file_exists($zipPath)) {
                    Log::info('Tamaño del ZIP: ' . filesize($zipPath) . ' bytes');
                    Log::info('Permisos del ZIP: ' . substr(sprintf('%o', fileperms($zipPath)), -4));
                    Log::info('ZIP es legible: ' . (is_readable($zipPath) ? 'SÍ' : 'NO'));
                }

                if (!file_exists($zipPath)) {
                    Log::error('Archivo ZIP no encontrado después de crearlo: ' . $zipPath);
                    return response()->json([
                        'success' => false,
                        'message' => 'Error al generar archivo ZIP'
                    ], 500);
                }

                Log::info('ZIP generado exitosamente con ' . $filesAdded . ' archivos: ' . $zipPath);

                // Retornar archivo ZIP para descarga
                return response()->download($zipPath, $zipName)
                    ->deleteFileAfterSend();
            } else {
                Log::error('Error al crear archivo ZIP');
                return response()->json([
                    'success' => false,
                    'message' => 'Error al crear archivo ZIP'
                ], 500);
            }
        } catch (\Exception $e) {
            Log::error('Error en downloadDocumentacionZip: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al generar ZIP: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Sanitiza el nombre del archivo para el ZIP
     */
    private function sanitizeFileName($fileName)
    {
        // Remover caracteres especiales y espacios
        $fileName = preg_replace('/[\x00-\x1F\x7F<>:"\/\\|?*]/', '', $fileName);

        // Normalizar espacios y guiones
        $fileName = str_replace([' ', '_'], '-', $fileName);

        // Remover caracteres duplicados
        $fileName = preg_replace('/-+/', '-', $fileName);

        // Limpiar al inicio y final
        $fileName = trim($fileName, '-');

        return $fileName;
    }

    /**
     * Limpia archivos obsoletos con URLs externas
     */
    /**
     * Obtiene la ruta local de un archivo, ya sea desde URL o ruta local
     */
    private function getLocalPath($fileUrl)
    {
        try {
            // Si es una URL externa
            if (filter_var($fileUrl, FILTER_VALIDATE_URL)) {
                // Crear directorio temporal si no existe
                $tempDir = storage_path('app/temp');
                if (!file_exists($tempDir)) {
                    mkdir($tempDir, 0755, true);
                }

                // Generar nombre de archivo temporal
                $tempFile = $tempDir . '/' . time() . '_' . basename($fileUrl);

                // Descargar archivo
                $fileContent = file_get_contents($fileUrl);
                if ($fileContent === false) {
                    throw new \Exception("No se pudo descargar el archivo: " . $fileUrl);
                }

                // Guardar archivo temporal
                if (file_put_contents($tempFile, $fileContent) === false) {
                    throw new \Exception("No se pudo guardar el archivo temporal");
                }

                return $tempFile;
            }

            $relative = $this->objectStorage()->normalizeRelativePath($fileUrl);
            if ($relative && $this->objectStorage()->exists($relative)) {
                return $this->storageLocalPath($relative);
            }

            if (file_exists($fileUrl)) {
                return $fileUrl;
            }

            throw new \Exception("No se encontró el archivo en ninguna ubicación: " . $fileUrl);
        } catch (\Exception $e) {
            Log::error('Error en getLocalPath: ' . $e->getMessage(), [
                'fileUrl' => $fileUrl,
                'trace' => $e->getTraceAsString()
            ]);
            throw $e;
        }
    }

    public function cleanObsoleteFiles()
    {
        try {
            $obsoleteFiles = DocumentacionFile::where('file_url', 'like', 'https://%')
                ->orWhere('file_url', 'like', 'http://%')
                ->get();

            $cleanedCount = 0;
            foreach ($obsoleteFiles as $file) {
                Log::info('Limpiando archivo obsoleto: ' . $file->file_url);
                $file->delete();
                $cleanedCount++;
            }

            return response()->json([
                'success' => true,
                'message' => 'Se limpiaron ' . $cleanedCount . ' archivos obsoletos',
                'cleaned_count' => $cleanedCount
            ]);
        } catch (\Exception $e) {
            Log::error('Error limpiando archivos obsoletos: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al limpiar archivos: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * @OA\Post(
     *     path="/carga-consolidada/contenedor/documentacion/create-folder",
     *     tags={"Documentación"},
     *     summary="Crear carpeta de documentación",
     *     description="Crea una nueva carpeta de documentación con su archivo asociado",
     *     operationId="createDocumentacionFolder",
     *     security={{"bearerAuth":{}}},
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\MediaType(
     *             mediaType="multipart/form-data",
     *             @OA\Schema(
     *                 @OA\Property(property="folder_name", type="string"),
     *                 @OA\Property(property="idContenedor", type="integer"),
     *                 @OA\Property(property="file", type="string", format="binary"),
     *                 @OA\Property(property="categoria", type="string"),
     *                 @OA\Property(property="icon", type="string")
     *             )
     *         )
     *     ),
     *     @OA\Response(response=200, description="Carpeta creada exitosamente"),
     *     @OA\Response(response=400, description="Tipo de archivo no permitido")
     * )
     *
     * Crea una nueva carpeta de documentación con su archivo asociado
     */
    public function createDocumentacionFolder(Request $request)
    {
        try {
            // Validar request
            $request->validate([
                'folder_name' => 'required|string',
                'idContenedor' => 'required|integer',
                'file' => 'required|file|max:1000',
                'categoria' => 'nullable|string',
                'icon' => 'nullable|string'
            ]);

            // Obtener usuario autenticado
            $user = JWTAuth::parseToken()->authenticate();
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Usuario no autenticado'
                ], 401);
            }

            $contenedor = Contenedor::find($request->idContenedor);
            $denied = $this->denySocioDocumentacionMutation($user, $contenedor);
            if ($denied) {
                return $denied;
            }

            // Validar extensión del archivo
            $allowedExtensions = ['jpg', 'jpeg', 'png', 'gif', 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'txt'];
            if (!in_array($request->file('file')->getClientOriginalExtension(), $allowedExtensions)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Tipo de archivo no permitido'
                ], 400);
            }

            // Generar nombre único y guardar archivo
            $filename = time() . '_' . uniqid() . '.' . $request->file('file')->getClientOriginalExtension();
            $path = 'assets/images/agentecompra/';
            $fileUrl = $this->storageStoreUpload($request->file('file'), $path, $filename);

            if (!$fileUrl) {
                return response()->json([
                    'success' => false,
                    'message' => 'Error al subir el archivo'
                ], 500);
            }

            // En contenedor socio el extra debe ser visible para el socio (solo lectura).
            $isDocumentationProfile = $user->getNombreGrupo() === $this->roleDocumentacion
                && !$this->esContenedorSocio($contenedor);

            // Crear carpeta de documentación
            DB::beginTransaction();
            try {
                $folder = DocumentacionFolder::create([
                    'id_contenedor' => $request->idContenedor,
                    'folder_name' => $request->folder_name,
                    'categoria' => $request->categoria,
                    'b_icon' => $request->icon,
                    'only_doc_profile' => $isDocumentationProfile,
                ]);

                if (!$folder) {
                    throw new \Exception('Error al crear la carpeta de documentación');
                }

                // Crear archivo de documentación
                $file = DocumentacionFile::create([
                    'id_folder' => $folder->id,
                    'file_url' => $fileUrl,
                    'id_contenedor' => $request->idContenedor
                ]);

                if (!$file) {
                    throw new \Exception('Error al crear el archivo de documentación');
                }

                DB::commit();

                return response()->json([
                    'success' => true,
                    'message' => 'Carpeta y archivo creados exitosamente',
                    'data' => [
                        'folder' => $folder,
                        'file' => $file
                    ]
                ]);
            } catch (\Exception $e) {
                DB::rollback();
                // Si hay error, eliminar el archivo subido
                if ($fileUrl && $this->objectStorage()->exists($fileUrl)) {
                    $this->objectStorage()->delete($fileUrl);
                }
                throw $e;
            }
        } catch (\Exception $e) {
            Log::error('Error en createDocumentacionFolder: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al crear carpeta de documentación: ' . $e->getMessage()
            ], 500);
        }
    }
    public function downloadZipAdministracion($idContenedor)
    {
        try {
            // Obtener datos del contenedor
            $contenedor = Contenedor::find($idContenedor);
            if (!$contenedor) {
                return response()->json([
                    'success' => false,
                    'message' => 'No se encontró el contenedor'
                ], 404);
            }

            // Extraer datos de la factura comercial
            $productosData = $this->extractProductosFromFacturaComercial($idContenedor);
            
            if (empty($productosData)) {
                return response()->json([
                    'success' => false,
                    'message' => 'No se encontraron productos en la factura comercial'
                ], 404);
            }

            // Verificar que los archivos de plantilla existen (locales o URLs)
            $templateFiles = [
                'plantilla_productos.xlsx', 
                'plantilla_stock.xlsx',
                'plantilla_precios.xlsx',
                'plantilla_clientes.xlsx'
            ];
            
            $templatePath = public_path('assets/templates/');
            $existingFiles = [];
            
            foreach ($templateFiles as $file) {
                $fullPath = $templatePath . $file;
                if (file_exists($fullPath)) {
                    $existingFiles[] = $fullPath;
                } else {
                    Log::warning("Archivo de plantilla no encontrado: {$file}");
                }
            }
            
            if (empty($existingFiles)) {
                return response()->json([
                    'success' => false,
                    'message' => 'No se encontraron archivos de plantilla para descargar'
                ], 404);
            }
            
            // Crear archivo ZIP temporal
            $zipFileName = 'plantillas_pobladas_' . $contenedor->carga . '_' . time() . '.zip';
            $zipPath = storage_path('app/temp/' . $zipFileName);
            
            // Crear directorio temp si no existe
            if (!file_exists(storage_path('app/temp'))) {
                mkdir(storage_path('app/temp'), 0755, true);
            }
            
            $zip = new \ZipArchive();
            $result = $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
            
            if ($result !== TRUE) {
                throw new \Exception("No se pudo crear el archivo ZIP. Código de error: {$result}");
            }
            
            // Obtener datos de entregas (clientes) desde EntregaController
            $clientesEntregaData = $this->getEntregasData($idContenedor);

            // Generar plantillas pobladas (ahora también reciben datos de clientes/entregas)
            $poblatedFiles = $this->generatePoblatedTemplates($productosData, $contenedor->carga, $clientesEntregaData);
            
            // Agregar solo plantillas pobladas al ZIP
            foreach ($poblatedFiles as $filePath) {
                $fileName = basename($filePath);
                $zip->addFile($filePath, $fileName);
            }
            
            $zip->close();
            
            // Verificar que el ZIP se creó correctamente
            if (!file_exists($zipPath)) {
                throw new \Exception("El archivo ZIP no se creó correctamente");
            }
            
            // Limpiar archivos temporales
            foreach ($poblatedFiles as $filePath) {
                if (file_exists($filePath)) {
                    unlink($filePath);
                }
            }
            
            // Descargar el archivo ZIP
            return response()->download($zipPath, 'plantillas_pobladas_' . $contenedor->carga . '.zip')->deleteFileAfterSend(true);
            
        } catch (\Exception $e) {
            Log::error('Error en downloadZipAdministracion: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al descargar el zip: ' . $e->getMessage()
            ], 500);
        }
    }
    /**
     * Crea una carpeta de documentación para proveedor
     */
    public function createProveedorDocumentacionFolder(Request $request)
    {
        try {
            // Validar request
            $request->validate([
                'name' => 'required|string',
                'file' => 'required|file|max:30720', // 30MB
                'id_cotizacion' => 'required|integer',
                'id_proveedor' => 'required|integer'
            ]);

            // Obtener usuario autenticado
            $user = JWTAuth::parseToken()->authenticate();
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Usuario no autenticado'
                ], 401);
            }

            $name = $request->name;
            $categoria = 'proveedor';
            $icon = $request->icon;
            $idCotizacion = $request->id_cotizacion;
            $idContenedor = Cotizacion::where('id', $idCotizacion)->first()->id_contenedor;
            $idProveedor = $request->id_proveedor;
            $file = $request->file('file');

            // Validar extensión del archivo
            $allowedExtensions = ['jpg', 'jpeg', 'png', 'gif', 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'txt', 'zip', 'rar'];
            $fileExtension = strtolower($file->getClientOriginalExtension());

            if (!in_array($fileExtension, $allowedExtensions)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Tipo de archivo no permitido'
                ], 400);
            }

            // Validar tamaño del archivo (30MB)
            $maxFileSize = 30 * 1024 * 1024;
            if ($file->getSize() > $maxFileSize) {
                return response()->json([
                    'success' => false,
                    'message' => 'El archivo excede el tamaño máximo permitido (30MB)'
                ], 400);
            }

            // Generar nombre único y guardar archivo
            $filename = time() . '_' . uniqid() . '.' . $fileExtension;
            $path = 'assets/images/agentecompra/';
            $fileUrl = $this->storageStoreUpload($file, $path, $filename);

            if (!$fileUrl) {
                return response()->json([
                    'success' => false,
                    'message' => 'Error al subir el archivo'
                ], 500);
            }

            // Verificar si el usuario tiene perfil de documentación
            $isDocumentationProfile = $user->getNombreGrupo() === $this->roleDocumentacion;

            // Crear carpeta y archivo usando transacciones
            DB::beginTransaction();
            try {
                // Crear carpeta de documentación
                $folder = DocumentacionFolder::create([
                    'id_contenedor' => $idContenedor,
                    'folder_name' => $name,
                    'categoria' => $categoria,
                    'b_icon' => 'proveedor',
                    'only_doc_profile' => $isDocumentationProfile,
                ]);

                if (!$folder) {
                    throw new \Exception('Error al crear la carpeta de documentación');
                }

                // Crear archivo de documentación
                $documentacionFile = DocumentacionFile::create([
                    'id_folder' => $folder->id,
                    'file_url' => $fileUrl,
                    'id_contenedor' => $idContenedor
                ]);

                if (!$documentacionFile) {
                    throw new \Exception('Error al crear el archivo de documentación');
                }

                // Insertar en la tabla de documentación de proveedor
                $proveedorDocumentacion = DB::table($this->table_contenedor_cotizacion_documentacion)->insert([
                    'id_cotizacion' => $idCotizacion,
                    'name' => $name,
                    'file_url' => $fileUrl,
                    'id_proveedor' => $idProveedor
                ]);

                if (!$proveedorDocumentacion) {
                    throw new \Exception('Error al crear la documentación del proveedor');
                }

                DB::commit();

                return response()->json([
                    'success' => true,
                    'message' => 'Carpeta de documentación para proveedor creada exitosamente',
                    'data' => [
                        'folder' => $folder,
                        'file' => $documentacionFile,
                        'proveedor_documentacion' => $proveedorDocumentacion
                    ]
                ]);
            } catch (\Exception $e) {
                DB::rollback();
                // Si hay error, eliminar el archivo subido
                if ($fileUrl && $this->objectStorage()->exists($fileUrl)) {
                    $this->objectStorage()->delete($fileUrl);
                }
                throw $e;
            }
        } catch (\Exception $e) {
            Log::error('Error en createProveedorDocumentacionFolder: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Error al crear carpeta de documentación para proveedor: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Extrae datos de productos de la factura comercial
     */
    private function extractProductosFromFacturaComercial($idContenedor)
    {
        $tempFile = null; // Para rastrear archivos temporales
        
        try {
            // Buscar archivo de factura comercial
            $facturaComercial = $this->getDocumentacionFile($idContenedor, 'Factura Comercial');
            if (!$facturaComercial || !$this->isExcelFile($facturaComercial->file_url)) {
                return [];
            }

            // Cargar archivo Excel
            $facturaPath = $this->getLocalPath($facturaComercial->file_url);
            
            // Si es un archivo temporal (descargado desde URL), marcarlo para limpieza
            // Verificamos si el path contiene el directorio temp y un timestamp
            if (strpos($facturaPath, storage_path('app/temp')) !== false && 
                preg_match('/\d+_\w+\.xlsx?$/', basename($facturaPath))) {
                $tempFile = $facturaPath;
            }
            
            $objPHPExcel = IOFactory::load($facturaPath);
            
            $productos = [];
            $sheetCount = $objPHPExcel->getSheetCount();
            
            // Procesar todas las hojas
            for ($sheetIndex = 0; $sheetIndex < $sheetCount; $sheetIndex++) {
                $sheet = $objPHPExcel->getSheet($sheetIndex);
                $highestRow = $sheet->getHighestRow();
                
                // Buscar filas de datos (empezando desde la fila 26 como en el código original)
                for ($row = 26; $row <= $highestRow; $row++) {
                    $itemN = $sheet->getCell('B' . $row)->getValue();
                    
                    // Verificar si no es una fila de total
                    if (!empty($itemN) && stripos(trim($itemN), "TOTAL") === false) {
                        $nombreProducto = $sheet->getCell('D' . $row)->getValue();
                        $cantidad = $sheet->getCell('L' . $row)->getValue();
                        $precio = $sheet->getCell('N' . $row)->getValue();
                        
                        // Validar que tenemos datos válidos
                        if (!empty($nombreProducto) && !empty($cantidad) && !empty($precio)) {
                            $precioVenta = floatval($precio) * 1.18; // Aplicar IGV
                            
                            $productos[] = [
                                'nombre' => trim($nombreProducto),
                                'cantidad' => floatval($cantidad),
                                'precio' => floatval($precio),
                                'precio_venta' => round($precioVenta, 2),
                                'codigo' => '' // Se generará después
                            ];
                        }
                    }
                }
            }
            
            // Generar códigos únicos para cada producto
            $productos = $this->generateProductCodes($productos, $idContenedor);
            
            return $productos;
            
        } catch (\Exception $e) {
            Log::error('Error extrayendo productos de factura comercial: ' . $e->getMessage());
            return [];
        } finally {
            // Limpiar archivo temporal si existe
            if ($tempFile && file_exists($tempFile)) {
                unlink($tempFile);
                Log::info("Archivo temporal limpiado: {$tempFile}");
            }
        }
    }

    /**
     * Genera códigos únicos para los productos
     */
    private function generateProductCodes($productos, $idContenedor)
    {
        // Obtener carga del contenedor
        $contenedor = Contenedor::find($idContenedor);
        $carga = $contenedor ? $contenedor->carga : 'CONS';
        
        $codigosGenerados = [];
        $productosConCodigo = [];
        
        foreach ($productos as $producto) {
            $codigo = $this->generateUniqueCode($producto['nombre'], $carga, $codigosGenerados);
            $codigosGenerados[] = $codigo;
            
            $productosConCodigo[] = array_merge($producto, ['codigo' => $codigo]);
        }
        
        return $productosConCodigo;
    }

    /**
     * Genera un código único para un producto
     */
    private function generateUniqueCode($nombreProducto, $carga, $codigosExistentes)
    {
        // Limpiar y obtener palabras del nombre
        $palabras = preg_split('/\s+/', trim($nombreProducto));
        $palabras = array_filter($palabras, function($palabra) {
            return strlen(trim($palabra)) > 0;
        });
        
        // Obtener año actual
        $year = date('Y');
        
        $codigoBase = 'CONS' . $carga . '-' . $year;
        $longitudInicial = min(10, max(1, count($palabras)));
        
        // Intentar con diferentes longitudes hasta encontrar un código único
        for ($longitud = $longitudInicial; $longitud >= 1; $longitud--) {
            $iniciales = '';
            $caracteresUsados = 0;
            
            foreach ($palabras as $palabra) {
                if ($caracteresUsados >= $longitud) break;
                
                $palabraLimpia = preg_replace('/[^a-zA-Z0-9]/', '', $palabra);
                if (!empty($palabraLimpia)) {
                    $iniciales .= strtoupper(substr($palabraLimpia, 0, 1));
                    $caracteresUsados++;
                }
            }
            
            // Si no tenemos suficientes caracteres, usar más de las primeras palabras
            if ($caracteresUsados < $longitud) {
                foreach ($palabras as $palabra) {
                    if ($caracteresUsados >= $longitud) break;
                    
                    $palabraLimpia = preg_replace('/[^a-zA-Z0-9]/', '', $palabra);
                    for ($i = 1; $i < strlen($palabraLimpia) && $caracteresUsados < $longitud; $i++) {
                        $iniciales .= strtoupper(substr($palabraLimpia, $i, 1));
                        $caracteresUsados++;
                    }
                }
            }
            
            $codigoCompleto = $codigoBase . $iniciales;
            
            if (!in_array($codigoCompleto, $codigosExistentes)) {
                return $codigoCompleto;
            }
        }
        
        // Si no se puede generar un código único, agregar un número
        $contador = 1;
        do {
            $codigoCompleto = $codigoBase . 'PROD' . $contador;
            $contador++;
        } while (in_array($codigoCompleto, $codigosExistentes));
        
        return $codigoCompleto;
    }

    /**
     * Obtiene los datos de entregas (clientes) reutilizando la lógica de EntregaController::getEntregas
     */
    private function getEntregasData($idContenedor, $queryParams = [])
    {
        try {
            // Crear una Request con parámetros de consulta si se proporcionan
            $req = \Illuminate\Http\Request::create('/', 'GET', $queryParams);

            // Instanciar el controller de Entrega y llamar al método
            $entregaController = new \App\Http\Controllers\CargaConsolidada\EntregaController();
            $resp = $entregaController->getEntregasDocumentacion($req, $idContenedor);

            // Extraer datos del JsonResponse
            if ($resp instanceof \Illuminate\Http\JsonResponse) {
                $arr = $resp->getData(true);
            } else {
                $arr = json_decode($resp->getContent(), true);
            }

            $baseItems = isset($arr['data']) && is_array($arr['data']) ? $arr['data'] : [];

            // Enriquecer cada fila con datos adicionales de getEntregasDetalle
            $enriched = [];
            foreach ($baseItems as $row) {
                $cotizacionId = $row['id'] ?? null; // en getEntregas la cotización está en CC.id -> id
                $detalle = null;
                if ($cotizacionId) {
                    try {
                        $detalleResp = $entregaController->getEntregasDetalle($cotizacionId);
                        if ($detalleResp instanceof \Illuminate\Http\JsonResponse) {
                            $detalleArr = $detalleResp->getData(true);
                        } else {
                            $detalleArr = json_decode($detalleResp->getContent(), true);
                        }
                        $detalle = $detalleArr['data'] ?? null;
                    } catch (\Exception $e) {
                        Log::warning('No se pudo obtener detalle para cotizacion ' . $cotizacionId . ': ' . $e->getMessage());
                    }
                }

                // Preparar campos adicionales seguros
                $direccion = '';
                $provinciaName = '';
                $distritoName = '';
                $departamentoName = $row['department_name'] ?? '';
                $deliveryDateStruct = null;
                $formUserStruct = null;

                if (is_array($detalle)) {
                    // delivery struct
                    if (isset($detalle['delivery']) && is_array($detalle['delivery'])) {
                        $deliveryDateStruct = $detalle['delivery'];
                    }
                    if (isset($detalle['form_user']) && is_array($detalle['form_user'])) {
                        $formUserStruct = $detalle['form_user'];
                    }
                    // Province form
                    if (isset($detalle['province']) && is_array($detalle['province'])) {
                        $prov = $detalle['province'];
                        $direccion = $prov['agency_address_final_delivery'] ?? $prov['importer_address'] ?? ($prov['r_address'] ?? $direccion);
                        $provinciaName = $prov['province_name'] ?? '';
                        $distritoName = $prov['district_name'] ?? '';
                        $departamentoName = $prov['department_name'] ?? $departamentoName;
                    }
                    // Lima form
                    if (empty($direccion) && isset($detalle['lima']) && is_array($detalle['lima'])) {
                        $lima = $detalle['lima'];
                        $direccion = $lima['final_destination_place'] ?? $lima['conductor_address'] ?? $direccion;
                        // Lima usa departamento/provincia/distrito LIMA por defecto
                        if (!empty($direccion)) {
                            $departamentoName = 'LIMA';
                            $provinciaName = 'LIMA';
                            if (isset($lima['final_destination_district'])) {
                                $distritoKey = $lima['final_destination_district'];
                                $distrito = null;
                                // Si viene como ID numérico, buscar por PK
                                if (is_numeric($distritoKey)) {
                                    $distrito = Distrito::find($distritoKey);
                                }
                                // Si viene como texto, intentar coincidencia exacta por nombre
                                if (!$distrito && is_string($distritoKey) && $distritoKey !== '') {
                                    $distrito = Distrito::where('No_Distrito', trim($distritoKey))->first();
                                }
                                if ($distrito) {
                                    $distritoName = $distrito->No_Distrito;
                                }
                            }
                        }
                    }
                }
                    
                

                // Añadir campos normalizados para la plantilla
                $row['direccion'] = $direccion;
                $row['departamento_name'] = $departamentoName; // mantener campo original y actualizado
                $row['provincia_name'] = $provinciaName;
                $row['distrito_name'] = $distritoName;
                if ($formUserStruct) {
                    $row['form_user_name'] = $formUserStruct['name'] ?? ($row['form_user_name'] ?? null);
                    $row['form_user_email'] = $formUserStruct['email'] ?? ($row['form_user_email'] ?? null);
                }
                if ($deliveryDateStruct) {
                    // Prefiera delivery_date ya existente; si falta usar struct
                    if (empty($row['delivery_date'])) {
                        $row['delivery_date'] = $deliveryDateStruct['date'] ?? null;
                    }
                    if (empty($row['delivery_start_time'])) {
                        $row['delivery_start_time'] = $deliveryDateStruct['start_time'] ?? null;
                    }
                    if (empty($row['delivery_end_time'])) {
                        $row['delivery_end_time'] = $deliveryDateStruct['end_time'] ?? null;
                    }
                }

                $enriched[] = $row;
            }

            return $enriched;
        } catch (\Exception $e) {
            Log::error('Error obteniendo entregas: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Genera las plantillas pobladas
     */
    private function generatePoblatedTemplates($productosData, $carga, $clientesData = [])
    {
        $templatePath = public_path('assets/templates/');
        $tempPath = storage_path('app/temp/');
        $poblatedFiles = [];
        
        try {
            // Plantilla de productos
            $productosTemplate = $templatePath . 'plantilla_productos.xlsx';
            if (file_exists($productosTemplate)) {
                $productosPoblado = $this->populateProductosTemplate($productosTemplate, $productosData);
                $productosPath = $tempPath . '1_Laesystems_Plantilla_Productos.xlsx';
                $writer = new Xlsx($productosPoblado);
                $writer->save($productosPath);
                $poblatedFiles[] = $productosPath;
            }
            
            // Plantilla de stock
            $stockTemplate = $templatePath . 'plantilla_stock.xlsx';
            if (file_exists($stockTemplate)) {
                $stockPoblado = $this->populateStockTemplate($stockTemplate, $productosData);
                $stockPath = $tempPath . '1_Laesystems_Plantilla_Stock.xlsx';
                $writer = new Xlsx($stockPoblado);
                $writer->save($stockPath);
                $poblatedFiles[] = $stockPath;
            }
            
            // Plantilla de precios
            $preciosTemplate = $templatePath . 'plantilla_precios.xlsx';
            if (file_exists($preciosTemplate)) {
                $preciosPoblado = $this->populatePreciosTemplate($preciosTemplate, $productosData);
                $preciosPath = $tempPath . '1_Laesystems_Plantilla_Precios.xlsx';
                $writer = new Xlsx($preciosPoblado);
                $writer->save($preciosPath);
                $poblatedFiles[] = $preciosPath;
            }

            // Plantilla de formularios (puede recibir datos de clientes/entregas)
            $formsTemplate = $templatePath . 'plantilla_clientes.xlsx';
            if (file_exists($formsTemplate)) {
                $formsPoblado = $this->populateFormulariosTemplate($formsTemplate, $clientesData);
                $formsPath = $tempPath . '1_Laesystems_Plantilla_Clientes.xlsx';
                $writer = new Xlsx($formsPoblado);
                $writer->save($formsPath);
                $poblatedFiles[] = $formsPath;
            }
            
        } catch (\Exception $e) {
            Log::error('Error generando plantillas pobladas: ' . $e->getMessage());
        }
        
        return $poblatedFiles;
    }

    /**
     * Pobla la plantilla de productos
     */
    private function populateProductosTemplate($templatePath, $productosData)
    {
        $excel = IOFactory::load($templatePath);
        $sheet = $excel->getActiveSheet();
        
        $row = 2; // Empezar en la fila 2
        foreach ($productosData as $producto) {
            $sheet->setCellValue('A' . $row, 1);
            $sheet->setCellValue('B' . $row, ''); // VACIO
            $sheet->setCellValue('C' . $row, $producto['codigo']);
            $sheet->setCellValue('D' . $row, ''); // VACIO
            $sheet->setCellValue('E' . $row, $producto['nombre']);
            $sheet->setCellValue('F' . $row, 'Gravado - Operación Onerosa');
            $sheet->setCellValue('G' . $row, 'UNIDAD (BIENES)');
            $sheet->setCellValue('H' . $row, ''); // VACIO
            $sheet->setCellValue('I' . $row, 'GENERAL');
            $sheet->setCellValue('J' . $row, ''); // VACIO
            $sheet->setCellValue('K' . $row, ''); // VACIO
            $sheet->setCellValue('L' . $row, ''); // VACIO
            $sheet->setCellValue('M' . $row, ''); // VACIO
            $sheet->setCellValue('N' . $row, $producto['precio_venta']);
            // O-P...AA -> VACIO (se dejan vacías por defecto)
            
            $row++;
        }
        
        return $excel;
    }

    /**
     * Pobla la plantilla de stock
     */
    private function populateStockTemplate($templatePath, $productosData)
    {
        $excel = IOFactory::load($templatePath);
        $sheet = $excel->getActiveSheet();
        
        $row = 2; // Empezar en la fila 2
        foreach ($productosData as $producto) {
            $sheet->setCellValue('A' . $row, $producto['codigo']);
            $sheet->setCellValue('B' . $row, $producto['nombre']);
            $sheet->setCellValue('C' . $row, 'Gravado - Operación Onerosa');
            $sheet->setCellValue('D' . $row, ''); // VACIO
            $sheet->setCellValue('E' . $row, $producto['cantidad']);
            $sheet->setCellValue('F' . $row, ''); // VACIO
            $sheet->setCellValue('G' . $row, ''); // VACIO
            
            $row++;
        }
        
        return $excel;
    }

    /**
     * Pobla la plantilla de precios
     */
    private function populatePreciosTemplate($templatePath, $productosData)
    {
        $excel = IOFactory::load($templatePath);
        $sheet = $excel->getActiveSheet();
        
        $row = 2; // Empezar en la fila 2
        foreach ($productosData as $producto) {
            $sheet->setCellValue('A' . $row, $producto['codigo']);
            $sheet->setCellValue('B' . $row, ''); // VACIO
            $sheet->setCellValue('C' . $row, ''); // VACIO
            $sheet->setCellValue('D' . $row, $producto['precio_venta']);
            
            $row++;
        }
        
        return $excel;
    }

    /**
     * Pobla la plantilla de formularios
     */
    private function populateFormulariosTemplate($templatePath, $formularioData)
    {
        $excel = IOFactory::load($templatePath);
        $sheet = $excel->getActiveSheet();
        
        $row = 2; // Empezar en la fila 2
        foreach ($formularioData as $item) {
            // - clientes/entregas (campos de cliente y contacto)
            if (is_array($item)) {
                // Cliente/Entrega: columnas A..P según la plantilla de tus capturas
                $docNumber = $item['documento'] ?? ($item['r_doc'] ?? ($item['voucher_doc'] ?? ($item['pick_doc'] ?? '')));
                $docDigits = preg_replace('/\D+/', '', (string)$docNumber);
                $docType = $this->inferDocumentTypeCode($docNumber);
                $name = $item['nombre'] ?? ($item['cliente'] ?? ($item['r_name'] ?? ''));
                $phone = $this->normalizePhoneDigits($item['telefono'] ?? '');
                $cell = $phone; // Si no hay celular separado, usamos el mismo
                $email = $item['correo'] ?? '';
                $contactName = $item['form_user_name'] ?? '';
                $contactPhone = $this->normalizePhoneDigits($item['telefono'] ?? ''); // sin campo específico, reusar
                $contactEmail = $item['form_user_email'] ?? '';
                $pais = 'PERU';
                $isLima = isset($item['type_form']) && ((int)$item['type_form'] === 1);
                $departamento = $isLima ? 'LIMA' : ($item['departamento_name'] ?? ($item['department_name'] ?? ''));
                $provincia = $isLima ? 'LIMA' : ($item['provincia_name'] ?? '');
                $distrito = $item['distrito_name'] ?? '';
                $nota = $item['nota'] ?? '';
                $diasCredito = '';

                $sheet->setCellValue('A' . $row, $docType);
                // Documento: solo dígitos y como texto; si queda vacío, dejar celda en blanco
                if ($docDigits === '') {
                    $sheet->setCellValue('B' . $row, null);
                } else {
                    $sheet->setCellValueExplicit('B' . $row, $docDigits, DataType::TYPE_STRING);
                    $sheet->getStyle('B' . $row)->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
                }
                $sheet->setCellValue('C' . $row, $name);
                $direccionLima = $item['final_destination_place'] ?? ($item['home_adress_delivery'] ?? ($item['direccion'] ?? ''));
                $direccionProvincia = $item['home_adress_delivery'] ?? ($item['final_destination_place'] ?? ($item['direccion'] ?? ''));
                $sheet->setCellValue('D' . $row, $isLima ? $direccionLima : $direccionProvincia);
                $sheet->setCellValue('E' . $row, '');
                $sheet->setCellValue('F' . $row, $cell);
                $sheet->setCellValue('G' . $row, $email);
                $sheet->setCellValue('H' . $row, '');
                $sheet->setCellValue('I' . $row, '');
                $sheet->setCellValue('J' . $row, '');
                $sheet->setCellValue('K' . $row, '');
                $sheet->setCellValue('L' . $row, '');
                $sheet->setCellValue('M' . $row, '');
                $sheet->setCellValue('N' . $row, '');
                $sheet->setCellValue('O' . $row, '');
                $sheet->setCellValue('P' . $row, '');
            }

            $row++;
        }
        
        return $excel;
    }

    /**
     * Inferir tipo de documento de identidad para la plantilla (1..6)
     * 1=OTROS, 2=DNI, 3=CARNET EXTRANJERIA, 4=RUC, 5=PASAPORTE, 6=CÉDULA DIPLOMÁTICA
     */
    private function inferDocumentTypeCode($doc)
    {
        if (empty($doc)) return 1; // OTROS
        $digits = preg_replace('/\D+/', '', (string)$doc);
        if (strlen($digits) === 11) return 4; // RUC
        if (strlen($digits) === 8) return 2;  // DNI
        if (strlen($digits) === 9) return 5;  // PASAPORTE
        if (strlen($digits) === 12) return 3; // CARNET EXTRANJERIA
        // sin mejor señal, OTROS
        return 1;
    }

    /**
     * Normaliza teléfono a solo dígitos (sin prefijos internacionales)
     */
    private function normalizePhoneDigits($raw)
    {
        if (is_null($raw)) return '';
        $digits = preg_replace('/\D+/', '', (string)$raw);
        if ($digits === null) return '';
        // Quitar prefijo 0051 o 51 si existe
        if (strpos($digits, '0051') === 0) {
            $digits = substr($digits, 4);
        } elseif (strpos($digits, '51') === 0) {
            $digits = substr($digits, 2);
        }
        return $digits;
    }
}
