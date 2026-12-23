<?php

namespace App\Http\Controllers\CargaConsolidada;

use App\Http\Controllers\Controller;
use App\Models\CargaConsolidada\Contenedor;
use App\Services\CargaConsolidada\ContenedorCubicaje;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Tymon\JWTAuth\Facades\JWTAuth;

class ContenedorCubicajeController extends Controller
{
    public function pendientes(): JsonResponse
    {
        $user = JWTAuth::parseToken()->authenticate();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Usuario no autenticado'], 401);
        }
        if (!ContenedorCubicaje::puedeDefinir($user)) {
            return response()->json(['success' => false, 'message' => 'No tienes permiso para definir el cubicaje'], 403);
        }

        return response()->json([
            'success' => true,
            'data' => ContenedorCubicaje::pendientes((int) $user->getAttribute('ID_Organizacion')),
            'opciones' => ContenedorCubicaje::opciones(),
        ]);
    }

    public function definir(Request $request, $id): JsonResponse
    {
        $user = JWTAuth::parseToken()->authenticate();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Usuario no autenticado'], 401);
        }
        if (!ContenedorCubicaje::puedeDefinir($user)) {
            return response()->json(['success' => false, 'message' => 'No tienes permiso para definir el cubicaje'], 403);
        }

        $tipo = trim((string) $request->input('tipo_contenedor', ''));
        if (ContenedorCubicaje::cbmDeTipo($tipo) === null) {
            return response()->json(['success' => false, 'message' => 'Elige el tamaño del contenedor'], 422);
        }

        $contenedor = Contenedor::query()->find($id);
        if (!$contenedor) {
            return response()->json(['success' => false, 'message' => 'Contenedor no encontrado'], 404);
        }
        if ((int) $contenedor->organizacion_id !== (int) $user->getAttribute('ID_Organizacion')) {
            return response()->json(['success' => false, 'message' => 'Contenedor no encontrado'], 404);
        }
        if (!in_array($contenedor->estado_china, [Contenedor::CONTEDOR_PENDIENTE, 'RECIBIENDO'], true)) {
            return response()->json(['success' => false, 'message' => 'El contenedor ya no está abierto'], 422);
        }

        $contenedor = ContenedorCubicaje::definir($contenedor, $tipo);
        $cbm = ContenedorCubicaje::cbmConfirmado([(int) $contenedor->id]);
        $maximo = ContenedorCubicaje::maximo($contenedor);

        return response()->json([
            'success' => true,
            'message' => 'Cubicaje definido',
            'data' => [
                'id' => (int) $contenedor->id,
                'tipo_contenedor' => $contenedor->tipo_contenedor,
                'cubicaje_maximo' => $maximo,
                'cbm_confirmado' => round((float) ($cbm[$contenedor->id] ?? 0), 2),
                'progreso' => ContenedorCubicaje::progreso((float) ($cbm[$contenedor->id] ?? 0), $maximo),
            ],
        ]);
    }
}
