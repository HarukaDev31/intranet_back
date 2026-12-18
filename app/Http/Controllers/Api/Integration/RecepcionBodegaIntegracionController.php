<?php

namespace App\Http\Controllers\Api\Integration;

use App\Http\Controllers\Controller;
use App\Models\ApiClient;
use App\Services\Integration\RecepcionBodegaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * API de integración: recepciones de bodega de la organización del token.
 */
class RecepcionBodegaIntegracionController extends Controller
{
    /** @var RecepcionBodegaService */
    private $recepciones;

    public function __construct(RecepcionBodegaService $recepciones)
    {
        $this->recepciones = $recepciones;
    }

    public function listar(Request $request): JsonResponse
    {
        /** @var ApiClient $client */
        $client = $request->attributes->get('api_client');
        if (!$request->filled('code_supplier')) {
            $alias = trim((string) $request->query('shipping_mark', $request->query('codigo', '')));
            if ($alias !== '') {
                $request->query->set('code_supplier', $alias);
            }
        }
        $v = Validator::make($request->query(), [
            'code_supplier' => 'nullable|string|max:60',
            'search' => 'nullable|string|max:120',
            'fecha_desde' => 'nullable|date_format:Y-m-d',
            'fecha_hasta' => 'nullable|date_format:Y-m-d',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:50',
        ]);
        if ($v->fails()) {
            return $this->error('Datos inválidos.', 422, $v->errors()->toArray());
        }

        $pagina = $this->recepciones->listar(
            (int) $client->organizacion_id,
            $v->validated(),
            (int) ($request->query('per_page') ?: 20)
        );
        $data = [];
        foreach ($pagina->items() as $proveedor) {
            $data[] = $this->recepciones->fila($proveedor);
        }
        $request->attributes->set('audit_meta', ['resultados' => count($data), 'page' => $pagina->currentPage()]);

        return response()->json([
            'success' => true,
            'data' => $data,
            'pagination' => [
                'current_page' => $pagina->currentPage(),
                'per_page' => $pagina->perPage(),
                'total' => $pagina->total(),
                'last_page' => $pagina->lastPage(),
            ],
        ]);
    }

    public function ver(Request $request, $id): JsonResponse
    {
        /** @var ApiClient $client */
        $client = $request->attributes->get('api_client');
        $proveedor = $this->recepciones->encontrar((int) $client->organizacion_id, (int) $id);
        if (!$proveedor) {
            return $this->error('Recepción no encontrada.', 404);
        }
        $request->attributes->set('audit_meta', ['id_proveedor' => $proveedor->id]);

        return response()->json([
            'success' => true,
            'data' => $this->recepciones->fila($proveedor),
        ]);
    }

    public function archivo(Request $request, $id, $archivoId): JsonResponse
    {
        /** @var ApiClient $client */
        $client = $request->attributes->get('api_client');
        $archivo = $this->recepciones->archivo((int) $client->organizacion_id, (int) $id, (int) $archivoId);
        if (!$archivo) {
            return $this->error('Archivo no encontrado.', 404);
        }
        $foto = $this->recepciones->foto($archivo);
        if (!$foto['url']) {
            return $this->error('El archivo no está disponible.', 404);
        }
        $request->attributes->set('audit_meta', ['id_proveedor' => (int) $id, 'id_archivo' => (int) $archivoId]);

        return response()->json(['success' => true, 'data' => $foto]);
    }

    public function guardarWebhook(Request $request): JsonResponse
    {
        /** @var ApiClient $client */
        $client = $request->attributes->get('api_client');
        $v = Validator::make($request->all(), [
            'url' => 'required|string|max:500',
        ]);
        if ($v->fails()) {
            return $this->error('Datos inválidos.', 422, $v->errors()->toArray());
        }
        if ($extra = array_diff(array_keys($request->all()), ['url'])) {
            return $this->error('Campos no permitidos: ' . implode(', ', array_slice($extra, 0, 5)), 422);
        }
        $url = trim((string) $request->input('url'));
        if (!$this->recepciones->urlAvisoPermitida($url)) {
            return $this->error('La URL del aviso tiene que ser https y pública.', 422);
        }

        $secreto = bin2hex(random_bytes(24));
        $client->webhook_recepcion_url = $url;
        $client->webhook_recepcion_secret = $secreto;
        $client->save();
        $request->attributes->set('audit_meta', ['webhook' => 'recepcion']);

        return response()->json([
            'success' => true,
            'message' => 'Aviso de recepción guardado. Guarda el secreto: no se vuelve a mostrar.',
            'data' => [
                'url' => $url,
                'secret' => $secreto,
            ],
        ]);
    }

    public function quitarWebhook(Request $request): JsonResponse
    {
        /** @var ApiClient $client */
        $client = $request->attributes->get('api_client');
        $client->webhook_recepcion_url = null;
        $client->webhook_recepcion_secret = null;
        $client->save();

        return response()->json([
            'success' => true,
            'message' => 'Aviso de recepción desactivado.',
        ]);
    }

    /**
     * @param array<string, mixed>|null $errores
     */
    private function error(string $mensaje, int $status, ?array $errores = null): JsonResponse
    {
        $cuerpo = ['success' => false, 'message' => $mensaje];
        if ($errores !== null) {
            $cuerpo['errors'] = $errores;
        }

        return response()->json($cuerpo, $status);
    }
}
