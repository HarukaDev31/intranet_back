<?php

namespace App\Http\Controllers\Clientes;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\CargaConsolidada\Contenedor;
use App\Models\CargaConsolidada\Scopes\OrganizacionScope;
use App\Services\CargaConsolidada\ContenedorCubicaje;
use App\Helpers\UsuarioDatosFacturacionHelper;
use Tymon\JWTAuth\Facades\JWTAuth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class ContainersController extends Controller
{
    /**
     * @OA\Get(
     *     path="/external/containers",
     *     tags={"Contenedores"},
     *     summary="Listar contenedores para clientes externos",
     *     description="Obtiene la lista de contenedores no completados disponibles para clientes externos",
     *     operationId="getContainersExternal",
     *     security={{"bearerAuth":{}}},
     *     @OA\Response(
     *         response=200,
     *         description="Contenedores obtenidos exitosamente",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean", example=true),
     *             @OA\Property(property="data", type="array", @OA\Items(type="object",
     *                 @OA\Property(property="id", type="integer"),
     *                 @OA\Property(property="carga", type="string"),
     *                 @OA\Property(property="cbm_confirmado", type="number"),
     *                 @OA\Property(property="progress", type="number")
     *             ))
     *         )
     *     ),
     *     @OA\Response(response=401, description="No autenticado")
     * )
     *
     * Obtener lista de contenedores no completados para clientes externos
     * 
     * @return \Illuminate\Http\JsonResponse
     */
    public function index(Request $request)
    {
        try {
            // Autenticar usuario con JWT external
            $user = JWTAuth::parseToken()->authenticate();
            
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Usuario no autenticado'
                ], 401);
            }

            // El portal de clientes no usa el usuario staff: el alcance sale de X-Org-Key / origen.
            $orgId = (int) $request->attributes->get('organizacion_id', 0);
            if ($orgId <= 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'Organización no válida',
                ], 403);
            }

            $query = Contenedor::withoutGlobalScope(OrganizacionScope::class)
                ->with('pais')
                ->where('organizacion_id', $orgId)
                ->where('estado_china', '!=', Contenedor::CONTEDOR_CERRADO)
                ->where('empresa', '!=', 1);

            // Ordenar por carga descendente
            $query->orderBy(DB::raw('CAST(carga AS UNSIGNED)'), 'desc');
            
            $contenedores = $query->get();

            // Obtener IDs de contenedores para las consultas agregadas
            $contenedorIds = $contenedores->pluck('id')->all();
            
            $cbmVendidos = [];
            $cotizacionesPorContenedor = [];
            
            if ($contenedorIds) {
                // Obtener CBM confirmado por los cotizadores (volumen de cotizaciones confirmadas)
                $cbmConfirmados = DB::table('contenedor_consolidado_cotizacion')
                    ->whereIn('id_contenedor', $contenedorIds)
                    ->whereNull('deleted_at')
                    ->where('estado_cotizador', 'CONFIRMADO')
                    ->select('id_contenedor', DB::raw('COALESCE(SUM(volumen), 0) as cbm_confirmado'))
                    ->groupBy('id_contenedor')
                    ->get();
                
                foreach ($cbmConfirmados as $cbm) {
                    $cbmVendidos[$cbm->id_contenedor] = (float)$cbm->cbm_confirmado;
                }
                
                // Verificar si el usuario tiene cotizaciones en cada contenedor usando teléfono normalizado
                // (misma lógica que PhoneHelper::normalizePhone)
                $telefonoUsuario = $user->telefono ?? $user->celular ?? '';
                $telefonoNormalizado = normalizePhone($telefonoUsuario);
                
                if (!empty($telefonoNormalizado)) {
                    $cotizaciones = DB::table('contenedor_consolidado_cotizacion')
                        ->whereIn('id_contenedor', $contenedorIds)
                        ->whereNull('deleted_at')
                        ->where(function($query) use ($telefonoNormalizado) {
                            // Búsqueda flexible del teléfono normalizado
                            $query->whereRaw('REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(telefono), " ", ""), "-", ""), "(", ""), ")", ""), "+", "") LIKE ?', ["%{$telefonoNormalizado}%"])
                                // Búsqueda con prefijo 51
                                ->orWhereRaw('REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(telefono), " ", ""), "-", ""), "(", ""), ")", ""), "+", "") LIKE ?', ["%51{$telefonoNormalizado}%"]);
                        })
                        ->select('id_contenedor')
                        ->groupBy('id_contenedor')
                        ->pluck('id_contenedor')
                        ->toArray();
                        
                    foreach ($cotizaciones as $idContenedor) {
                        $cotizacionesPorContenedor[$idContenedor] = true;
                    }
                }
            }

            // Formatear los datos según la estructura requerida
            $data = $contenedores->map(function ($contenedor) use ($cbmVendidos, $cotizacionesPorContenedor) {
                // CBM confirmado por los cotizadores, contra el cubicaje definido cerca del cierre.
                $cbmConfirmado = $cbmVendidos[$contenedor->id] ?? 0;
                $cubicajeMaximo = ContenedorCubicaje::maximo($contenedor);
                $progress = ContenedorCubicaje::progreso((float) $cbmConfirmado, $cubicajeMaximo);

                // Determinar status basado en el estado
                $status = 'active';
                if ($contenedor->estado_china == Contenedor::CONTEDOR_CERRADO || 
                    $contenedor->estado_documentacion == Contenedor::CONTEDOR_CERRADO) {
                    $status = 'completed';
                } elseif ($progress >= 100) {
                    $status = 'full';
                } elseif ($progress < 0.5) {
                    $status = 'inactive';
                }
                
                return [
                    'id' => $contenedor->id,
                    'carga' => (int)$contenedor->carga,
                    'type' => $contenedor->id_pais, // 1 = Perú, 2 = China
                    'progress' => $progress,
                    'cubicaje_maximo' => $cubicajeMaximo,
                    'tipo_contenedor' => $contenedor->tipo_contenedor ?: null,
                    'status' => $status,
                    'userIsPresent' => isset($cotizacionesPorContenedor[$contenedor->id]),
                    'closeDate' => $contenedor->f_cierre ? Carbon::parse($contenedor->f_cierre)->format('Y-m-d') : null,
                    'shipDate' => $contenedor->lista_embarque_uploaded_at ? Carbon::parse($contenedor->lista_embarque_uploaded_at)->format('Y-m-d') : null,
                    'arrivalDate' => $contenedor->f_puerto ? Carbon::parse($contenedor->f_puerto)->format('Y-m-d') : null,
                    'deliveryDate' => $contenedor->f_entrega ? Carbon::parse($contenedor->f_entrega)->format('Y-m-d') : null,
                    'createdAt' => $contenedor->created_at ? Carbon::parse($contenedor->created_at)->toIso8601String() : null,
                ];
            });

            return response()->json([
                'success' => true,
                'data' => $data,
                /** 1 = Lima, 0 = Provincia; desde último usuario_datos_facturacion.destino del usuario JWT */
                'type_form' => UsuarioDatosFacturacionHelper::getLatestTypeFormForUserId((int) $user->id),
                'message' => 'Contenedores obtenidos exitosamente'
            ], 200);

        } catch (\Exception $e) {
            Log::error('Error al obtener contenedores para cliente: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Error al obtener contenedores',
                'error' => $e->getMessage()
            ], 500);
        }
    }
}

