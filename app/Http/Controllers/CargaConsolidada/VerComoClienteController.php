<?php

namespace App\Http\Controllers\CargaConsolidada;

use App\Http\Controllers\Controller;
use App\Models\BaseDatos\Clientes\Cliente;
use App\Models\CargaConsolidada\Cotizacion;
use App\Models\Usuario;
use App\Services\Auth\ImpersonacionClienteService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Tymon\JWTAuth\Facades\JWTAuth;

class VerComoClienteController extends Controller
{
    private const MENSAJES = [
        'SIN_CUENTA' => 'Este cliente todavía no tiene una cuenta en el portal.',
        'CUENTA_AMBIGUA' => 'Hay más de una cuenta del portal con los datos de este cliente.',
    ];

    /** Link de un solo uso para ver el portal como el cliente de la cotización (solo Coordinación). */
    public function store(Request $request, int $idCotizacion, ImpersonacionClienteService $impersonacion): JsonResponse
    {
        $cotizacion = Cotizacion::query()->find($idCotizacion);
        if (! $cotizacion instanceof Cotizacion) {
            return response()->json(['success' => false, 'message' => 'Cotización no encontrada'], 404);
        }

        return $this->responderLink($request, $impersonacion, $impersonacion->cuentaDeCotizacion($cotizacion), [
            'id_cotizacion' => $idCotizacion,
        ]);
    }

    /** Link de un solo uso desde la base de datos de clientes (cualquier usuario interno de su organización). */
    public function storeDesdeCliente(Request $request, int $id, ImpersonacionClienteService $impersonacion): JsonResponse
    {
        // El scope de organización del modelo deja fuera a los clientes de otras organizaciones.
        $cliente = Cliente::query()->find($id);
        if (! $cliente instanceof Cliente) {
            return response()->json(['success' => false, 'message' => 'Cliente no encontrado'], 404);
        }

        return $this->responderLink($request, $impersonacion, $impersonacion->cuentaDeCliente($cliente), [
            'id_cliente' => $id,
        ]);
    }

    /**
     * @param array{user: \App\Models\User|null, error: string|null} $cuenta
     * @param array<string, int> $origen
     */
    private function responderLink(
        Request $request,
        ImpersonacionClienteService $impersonacion,
        array $cuenta,
        array $origen
    ): JsonResponse {
        $interno = JWTAuth::user();
        if (! $interno instanceof Usuario) {
            return response()->json(['success' => false, 'message' => 'Solo el personal interno puede abrir el portal de un cliente.'], 403);
        }

        if ($cuenta['user'] === null) {
            return response()->json([
                'success' => false,
                'code' => $cuenta['error'],
                'message' => self::MENSAJES[$cuenta['error']] ?? 'No se pudo abrir el portal del cliente.',
            ], $cuenta['error'] === 'SIN_CUENTA' ? 404 : 409);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'url' => $impersonacion->crearLink($cuenta['user'], (int) $interno->getKey(), $origen, $request->ip()),
            ],
        ]);
    }
}
