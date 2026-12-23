<?php

namespace App\Jobs;

use App\Models\ApiClient;
use App\Models\CargaConsolidada\CotizacionProveedor;
use App\Services\Integration\RecepcionBodegaService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Avisa a los tokens de la organización que entró (o se fotografiaron) bultos en bodega.
 */
class NotificarRecepcionBodegaJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** @var int */
    public $tries = 3;

    /** @var int */
    protected $proveedorId;

    /** @var string */
    protected $evento;

    public function __construct(int $proveedorId, string $evento)
    {
        $this->proveedorId = $proveedorId;
        $this->evento = $evento;
    }

    public function handle(RecepcionBodegaService $recepciones): void
    {
        $proveedor = CotizacionProveedor::query()->find($this->proveedorId);
        if (!$proveedor || !$proveedor->organizacion_id) {
            return;
        }

        $orgId = (int) $proveedor->organizacion_id;
        $fila = $recepciones->encontrar($orgId, (int) $proveedor->id);
        if (!$fila) {
            $proveedor->load(['cotizacion', 'contenedor', 'inspectionAlmacen']);
            $data = $recepciones->fila($proveedor);
        } else {
            $data = $recepciones->fila($fila);
        }

        $cuerpo = json_encode([
            'evento' => $this->evento,
            'data' => $data,
        ], JSON_UNESCAPED_UNICODE);
        if ($cuerpo === false) {
            return;
        }

        $clientes = ApiClient::query()
            ->where('organizacion_id', $orgId)
            ->where('activo', true)
            ->whereNull('revoked_at')
            ->whereNotNull('webhook_recepcion_url')
            ->where('webhook_recepcion_url', '!=', '')
            ->get();

        $reintentar = false;
        foreach ($clientes as $cliente) {
            if (!$cliente->tieneScope('recepciones:webhook')) {
                continue;
            }
            if ($this->enviar($cliente, $cuerpo, $recepciones) === 'servidor') {
                $reintentar = true;
            }
        }
        if ($reintentar && $this->attempts() < $this->tries) {
            $this->release(30 * $this->attempts());
        }
    }

    /**
     * @return string ok|cliente|servidor
     */
    private function enviar(ApiClient $cliente, string $cuerpo, RecepcionBodegaService $recepciones): string
    {
        $url = trim((string) $cliente->webhook_recepcion_url);
        if ($url === '' || !$recepciones->urlAvisoPermitida($url)) {
            Log::warning('Webhook de recepción con URL no permitida', [
                'api_client_id' => $cliente->id,
                'evento' => $this->evento,
            ]);

            return 'cliente';
        }
        $secreto = (string) $cliente->webhook_recepcion_secret;
        try {
            $respuesta = Http::timeout(10)
                ->withHeaders([
                    'Content-Type' => 'application/json',
                    'User-Agent' => 'Probusiness-Integracion/1',
                    'X-Probusiness-Event' => $this->evento,
                    'X-Probusiness-Signature' => hash_hmac('sha256', $cuerpo, $secreto),
                ])
                ->withBody($cuerpo, 'application/json')
                ->post($url);
            if ($respuesta->serverError() || $respuesta->status() === 429) {
                Log::warning('Webhook de recepción rechazado', [
                    'api_client_id' => $cliente->id,
                    'status' => $respuesta->status(),
                    'evento' => $this->evento,
                ]);

                return 'servidor';
            }
            if ($respuesta->failed()) {
                Log::warning('Webhook de recepción rechazado por el destino', [
                    'api_client_id' => $cliente->id,
                    'status' => $respuesta->status(),
                    'evento' => $this->evento,
                ]);

                return 'cliente';
            }

            return 'ok';
        } catch (\Throwable $e) {
            Log::warning('Webhook de recepción no llegó', [
                'api_client_id' => $cliente->id,
                'evento' => $this->evento,
                'error' => $e->getMessage(),
            ]);

            return 'servidor';
        }
    }
}
