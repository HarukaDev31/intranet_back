<?php

namespace App\Services\CargaConsolidada;

use App\Support\CargaConsolidada\ResumenClienteCampos;
use App\Support\CargaConsolidada\ResumenCostoClasificador;
use Illuminate\Support\Facades\Log;

/**
 * Servicio para extracción de datos de documentos (PDF/Word) usando Gemini.
 *
 * Modelo usado: gemini-1.5-flash (soporta visión/documentos; estable y disponible).
 * Puedes cambiar a gemini-2.5-flash en GEMINI_MODEL si tu cuenta tiene acceso.
 *
 * Configuración (config/services.php → .env):
 *   GEMINI_API_KEY=<tu clave en Google AI Studio>
 *   GEMINI_MODEL=gemini-1.5-flash (opcional; por defecto gemini-1.5-flash)
 *
 * No usar env() aquí: con `config:cache` (deploy QA/PROD) Laravel deja de
 * cargar .env en runtime y env() queda vacío.
 */
class GeminiService
{
    const GEMINI_MODEL_DEFAULT = 'gemini-1.5-flash';

    protected static function getApiKey()
    {
        return (string) config('services.gemini.api_key', '');
    }

    protected static function getModel(): string
    {
        $model = config('services.gemini.model', self::GEMINI_MODEL_DEFAULT);

        return $model ? (string) $model : self::GEMINI_MODEL_DEFAULT;
    }

    protected static function getApiUrl(): string
    {
        return 'https://generativelanguage.googleapis.com/v1beta/models/' . self::getModel() . ':generateContent';
    }

    /**
     * Extrae datos de un comprobante (factura/boleta) peruano.
     *
     * Campos extraídos:
     *   - tipo_comprobante: 'Factura' | 'Boleta' | null
     *   - valor_comprobante: float|null — importe TOTAL del comprobante
     *   - tiene_detraccion: bool — true si el documento tiene detracción
     *   - monto_detraccion_dolares: float|null — monto de detracción en la moneda del comprobante
     *   - monto_detraccion_soles: float|null — monto de detracción en soles (campo "Importe de la detracción (SOLES)")
     *
     * @param string $filePath  Ruta absoluta del archivo
     * @param string $mimeType  MIME type: 'application/pdf' | 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
     * @return array
     */
    public function extractFromComprobante($filePath, $mimeType)
    {
        $prompt = 'Analiza este documento que es una factura electrónica o boleta de venta peruana. ' .
            'Extrae los datos indicados. ' .
            'Reglas: ' .
            '- tipo_comprobante: "Factura" si es FACTURA ELECTRÓNICA, "Boleta" si es BOLETA DE VENTA, null si no aplica. ' .
            '- valor_comprobante: el importe TOTAL del comprobante (TOTAL con IGV). Solo el número, sin símbolo de moneda. null si no se encuentra. ' .
            '- tiene_detraccion: true si menciona detracción o "Sistema de Pago de Obligaciones Tributarias", false si no. ' .
            '- monto_detraccion_dolares: si hay detracción, monto en moneda del comprobante (usualmente USD); si no, null. ' .
            '- monto_detraccion_soles: si hay detracción, monto en soles ("Importe de la detracción (SOLES)"); si no, null. ' .
            'Responde solo con el JSON del schema (una línea, compacto).';

        // Schema + tokens altos: Gemini 2.5 gasta output en "thinking" y truncaba el JSON (MAX_TOKENS).
        $result = $this->callGemini(
            $filePath,
            $mimeType,
            $prompt,
            (int) config('services.gemini.comprobante_max_tokens', 4096),
            self::comprobanteResponseSchema()
        );

        if (!$result['success']) {
            return array_merge($this->errorResultComprobante(), ['error' => $result['error']]);
        }

        $extracted = $result['data'];

        Log::info('GeminiService extractFromComprobante: datos extraídos', [
            'file'      => basename($filePath),
            'extracted' => $extracted,
        ]);

        return [
            'success'                  => true,
            'error'                    => null,
            'tipo_comprobante'         => isset($extracted['tipo_comprobante']) ? $extracted['tipo_comprobante'] : null,
            'valor_comprobante'        => isset($extracted['valor_comprobante']) ? (float)$extracted['valor_comprobante'] : null,
            'tiene_detraccion'         => !empty($extracted['tiene_detraccion']),
            'monto_detraccion_dolares' => isset($extracted['monto_detraccion_dolares']) ? (float)$extracted['monto_detraccion_dolares'] : null,
            'monto_detraccion_soles'   => isset($extracted['monto_detraccion_soles']) ? (float)$extracted['monto_detraccion_soles'] : null,
        ];
    }

    /**
     * Extrae el monto de depósito de una constancia de pago de detracción (SPOT/Banco de la Nación).
     *
     * Campos extraídos:
     *   - monto_constancia_soles: float|null — "Monto depósito" en soles
     *
     * @param string $filePath
     * @param string $mimeType
     * @return array
     */
    public function extractFromConstancia($filePath, $mimeType)
    {
        $prompt = 'Analiza este documento que es una constancia de depósito del Sistema de Pago de Obligaciones Tributarias (SPOT/Detracción) del Banco de la Nación de Perú. ' .
            'Extrae ÚNICAMENTE el monto del depósito y devuelve un JSON con esta estructura exacta: ' .
            '{"monto_constancia_soles": numero | null}. ' .
            'Reglas: ' .
            '- monto_constancia_soles: el valor del campo "Monto depósito" o "Monto de depósito" en soles. Solo el número, sin el prefijo "S/". null si no se encuentra. ' .
            'Responde ÚNICAMENTE con el objeto JSON. No escribas ninguna frase antes o después del JSON.';

        $result = $this->callGemini($filePath, $mimeType, $prompt, 256);

        if (!$result['success']) {
            return ['success' => false, 'error' => $result['error'], 'monto_constancia_soles' => null];
        }

        $extracted = $result['data'];

        Log::info('GeminiService extractFromConstancia: datos extraídos', [
            'file'      => basename($filePath),
            'extracted' => $extracted,
        ]);

        return [
            'success'               => true,
            'error'                 => null,
            'monto_constancia_soles' => isset($extracted['monto_constancia_soles']) ? (float)$extracted['monto_constancia_soles'] : null,
        ];
    }

    /**
     * Método legado — llama a extractFromComprobante para compatibilidad.
     *
     * @deprecated Usar extractFromComprobante() directamente.
     */
    public function extractFromDocument($filePath, $mimeType)
    {
        return $this->extractFromComprobante($filePath, $mimeType);
    }

    /**
     * Extrae datos de cliente y proveedores desde un documento de cotización
     * (usado por el flujo "resumen": organizaciones sin items, que suben un
     * documento en vez de cargar la calculadora item por item).
     *
     * @param string $filePath  Ruta absoluta del archivo
     * @param string $mimeType  MIME type soportado (ver COTIZACION_RESUMEN_SUPPORTED_MIMES)
     * @return array{success: bool, error: string|null, data: array{cliente: array, proveedores: array}|null}
     */
    public function extractFromCotizacionResumen($filePath, $mimeType, $formato = 'default')
    {
        if ($formato === 'bolivia') {
            $result = $this->callGemini(
                $filePath,
                $mimeType,
                self::cotizacionResumenBoliviaPrompt(),
                8192,
                self::cotizacionResumenBoliviaResponseSchema()
            );
            if (!$result['success']) {
                return ['success' => false, 'error' => $result['error'], 'data' => null];
            }

            return $this->packCotizacionResumenBolivia($result['data'], basename($filePath));
        }

        $prompt = 'Analiza este documento de cotización de importación (puede ser una cotización de proveedor, ' .
            'una factura proforma o una lista de productos con costos). Extrae los datos del cliente y de cada ' .
            'proveedor/producto que encuentres. ' .
            'Reglas: ' .
            '- cliente.nombre: nombre o razón social del cliente/destinatario. null si no aparece. ' .
            '- cliente.tipo_documento: "RUC" si el identificador del CLIENTE tiene formato de RUC (11 dígitos), "ID" solo si es DNI/cédula del cliente. ' .
            '- cliente.documento: SOLO DNI (8 dígitos), cédula o RUC (11 dígitos) del CLIENTE/destinatario. NUNCA uses el teléfono, WhatsApp, N° de cotización, N° de boleta, N° de factura, código interno, ID de usuario, ID de la boleta, ni el RUC de la empresa emisora. Si no hay DNI/RUC/cédula claro del cliente, null (JSON null, no el texto "null"). ' .
            '- cliente.whatsapp: teléfono de contacto del cliente, con código de país si aparece. Nunca lo pongas en documento. Si no aparece, null. ' .
            '- cliente.correo: correo electrónico real del cliente (debe llevar @). Si no aparece, null. Nunca escribas la palabra null. ' .
            '- proveedores: un elemento por cada ítem o línea de producto (al menos uno). No combines varios ítems en un solo elemento aunque compartan proveedor. Si el documento lista varios productos, genera un elemento por cada uno. ' .
            '- proveedores[].cbm_total: volumen total en CBM/m3 de ese proveedor. null si no aparece. ' .
            '- proveedores[].peso_total: peso total en KG de ese proveedor. null si no aparece. ' .
            '- proveedores[].qty_cajas: cantidad de cajas/bultos de ese proveedor. null si no aparece. ' .
            '- proveedores[].unidades: cantidad de unidades/piezas de ese proveedor. null si no aparece. ' .
            '- proveedores[].incoterm: Incoterm si aparece (FOB, EXW, CIF, DDP, Consolidado, etc.). null si no aparece. ' .
            '- proveedores[].productos: descripción breve de ese ítem (solo ese producto, no juntes varios). null si no aparece. ' .
            '- proveedores[].logistica: monto de logística si aparece como total suelto (Servicio de importación o cualquier concepto que diga logística). No pongas flete, transferencia ni seguro. El desglose va en costos. ' .
            '- proveedores[].fob, impuesto, isd: totales del DOCUMENTO, solo en el primer elemento; en los demás null. ' .
            '- proveedores[].costos: desglose de inversión del DOCUMENTO (tabla de conceptos). Ponlo SOLO en el primer elemento; en los demás array vacío. ' .
            'No copies FOB, ISD, flete ni impuestos en cada ítem: si lo haces se duplican al guardar. ' .
            'Incluye cada concepto con su nombre tal cual aparece: Valor de Mercadería, FOB, Servicio de importación, Flete, Transferencia, ISD, Logística Internacional, Tributos, Impuestos Aduaneros, Seguro, etc. ' .
            'Cada elemento tiene concepto (texto) y valor (número sin símbolo de moneda). Si el concepto no tiene monto, valor null. ' .
            'Responde solo con el JSON del schema (una línea, compacto).';

        $result = $this->callGemini(
            $filePath,
            $mimeType,
            $prompt,
            8192,
            self::cotizacionResumenResponseSchema()
        );

        if (!$result['success']) {
            return ['success' => false, 'error' => $result['error'], 'data' => null];
        }

        return $this->packCotizacionResumenExtracted($result['data'], basename($filePath));
    }

    /**
     * Misma extracción, pero a partir del texto de un Excel/CSV.
     *
     * @param string $spreadsheetText
     * @return array{success: bool, error: string|null, data: array{cliente: array, proveedores: array}|null}
     */
    public function extractFromCotizacionResumenText($spreadsheetText, $formato = 'default')
    {
        if ($formato === 'bolivia') {
            $result = $this->analyzeTextAsJson(
                self::cotizacionResumenBoliviaPrompt() . "\nContenido:\n" . $spreadsheetText,
                8192,
                0.1,
                self::cotizacionResumenBoliviaResponseSchema()
            );
            if (!$result['success']) {
                return ['success' => false, 'error' => $result['error'], 'data' => null];
            }

            return $this->packCotizacionResumenBolivia($result['data'], 'spreadsheet');
        }

        $prompt = 'Analiza este documento de cotización de importación extraído de una hoja de cálculo. ' .
            'Extrae los datos del cliente y de cada proveedor/producto. ' .
            'cliente.nombre, cliente.tipo_documento (RUC o ID), cliente.documento (SOLO DNI/cédula/RUC del cliente, nunca teléfono ni N° de boleta/cotización ni ID de usuario), cliente.whatsapp (teléfono, no en documento), cliente.correo (email real o JSON null, nunca el texto "null"). ' .
            'Un elemento en proveedores por cada ítem o línea de producto; no combines varios ítems en uno. ' .
            'Por ítem: cbm_total, peso_total, qty_cajas, unidades, incoterm, productos (solo ese ítem). ' .
            'logistica es Servicio de importación o cualquier concepto que diga logística (no flete ni seguro). fob, impuesto, isd y costos son totales del DOCUMENTO: ponlos SOLO en el primer ítem; en los demás null / array vacío. No los copies en cada línea. ' .
            'Si un dato no aparece, null. ' .
            "Contenido:\n" . $spreadsheetText;

        $result = $this->analyzeTextAsJson(
            $prompt,
            8192,
            0.1,
            self::cotizacionResumenResponseSchema()
        );

        if (!$result['success']) {
            return ['success' => false, 'error' => $result['error'], 'data' => null];
        }

        return $this->packCotizacionResumenExtracted($result['data'], 'spreadsheet');
    }

    /**
     * Prompt de la proforma LCL de Bolivia (USD + Bs con tipo de cambio).
     *
     * @return string
     */
    private static function cotizacionResumenBoliviaPrompt()
    {
        return 'Analiza esta PROFORMA LCL de una empresa de importaciones de Bolivia (ya sea PDF o texto de hoja de cálculo). ' .
            'Extrae el cliente y el producto con sus costos. ' .
            'FORMATO NUMÉRICO BOLIVIANO: el punto es separador de miles y la coma es decimal. "17.430" = 17430, "9,68" = 9.68, "5,3" = 5.3, "22.453" = 22453. Devuelve números planos sin símbolo ni separador de miles. ' .
            'Reglas: ' .
            '- cliente.nombre: valor del campo CLIENTE. ' .
            '- cliente.whatsapp: valor del campo Telf del cliente (no el teléfono ni el correo de la empresa emisora del pie de página). ' .
            '- cliente.documento: SIEMPRE null. La proforma no trae documento de identidad; el campo Telf es un teléfono (7 u 8 dígitos) y NUNCA va en documento. cliente.tipo_documento: null. ' .
            '- cliente.correo: SIEMPRE null. El correo del pie de página es de la empresa emisora, no del cliente. ' .
            '- proveedores: UN solo elemento con el producto de la proforma (campo Producto). ' .
            '- proveedores[0].productos: valor del campo Producto. ' .
            '- proveedores[0].cbm_total: valor del campo CBM. ' .
            '- proveedores[0].unidades: valor del campo Cantidad. peso_total, qty_cajas, incoterm, logistica, fob, impuesto, isd: null. ' .
            '- proveedores[0].tipo_cambio: valor del campo Tipo de Cambio (ej. 9.68). ' .
            '- proveedores[0].costos: una fila por cada concepto de las tablas "EXPRESADO EN DÓLARES AMERICANOS" (moneda "USD") y "EXPRESADO EN BOLIVIANOS" (moneda "BS"), con el concepto tal cual aparece y su valor numérico en esa moneda. ' .
            'NO incluyas las filas de Sub Total ni TOTAL (Sub Total en USD, TOTAL en USD, TOTAL en BS) ni nada de la hoja "FORMA DE PAGO" ni de las notas. ' .
            'Responde solo con el JSON del schema (una línea, compacto).';
    }

    /**
     * @return array<string, mixed>
     */
    private static function cotizacionResumenBoliviaResponseSchema()
    {
        $schema = self::cotizacionResumenResponseSchema();
        $schema['properties']['proveedores']['items']['properties']['tipo_cambio'] = ['type' => 'NUMBER', 'nullable' => true];
        $schema['properties']['proveedores']['items']['properties']['costos']['items']['properties']['moneda'] = ['type' => 'STRING', 'nullable' => true];
        $schema['properties']['proveedores']['items']['properties']['costos']['items']['required'][] = 'moneda';
        $schema['properties']['proveedores']['items']['required'][] = 'tipo_cambio';

        return $schema;
    }

    /**
     * Bolivia: cada concepto queda con valor en USD (`valor`), valor en Bs y la tasa del documento.
     * Los montos en Bs se convierten a USD con el tipo de cambio; los USD se llevan a Bs.
     *
     * @param mixed $extracted
     * @param string $source
     * @return array{success: bool, error: null, data: array{cliente: array, proveedores: array}}
     */
    private function packCotizacionResumenBolivia($extracted, $source)
    {
        $extracted = is_array($extracted) ? $extracted : [];
        $proveedores = isset($extracted['proveedores']) && is_array($extracted['proveedores'])
            ? array_values($extracted['proveedores'])
            : [];

        $salida = [];
        foreach ($proveedores as $prov) {
            if (!is_array($prov)) {
                continue;
            }
            $tc = isset($prov['tipo_cambio']) && (float) $prov['tipo_cambio'] > 0 ? (float) $prov['tipo_cambio'] : null;
            $costos = [];
            foreach (isset($prov['costos']) && is_array($prov['costos']) ? $prov['costos'] : [] as $costo) {
                if (!is_array($costo)) {
                    continue;
                }
                $concepto = isset($costo['concepto']) ? trim((string) $costo['concepto']) : '';
                if ($concepto === '' || !isset($costo['valor'])) {
                    continue;
                }
                $valor = (float) $costo['valor'];
                $moneda = strtoupper(trim((string) ($costo['moneda'] ?? 'USD')));
                $esBs = in_array($moneda, ['BS', 'BOB', 'BOLIVIANOS'], true);
                if ($esBs) {
                    $valorBs = round($valor, 2);
                    $valorUsd = $tc ? round($valor / $tc, 2) : 0.0;
                } else {
                    $valorUsd = round($valor, 2);
                    $valorBs = $tc ? round($valor * $tc, 2) : null;
                }
                $costos[] = [
                    'concepto' => $concepto,
                    'valor' => $valorUsd,
                    'valor_bs' => $valorBs,
                    'tasa_cambio' => $tc,
                ];
            }
            $prov['costos'] = $costos;
            foreach (['logistica', 'fob', 'impuesto', 'isd'] as $campo) {
                $prov[$campo] = null;
            }
            unset($prov['tipo_cambio']);
            $salida[] = $prov;
        }

        $cliente = ResumenClienteCampos::sanitizar(
            isset($extracted['cliente']) && is_array($extracted['cliente']) ? $extracted['cliente'] : []
        );
        // El correo no se toma del documento (el que aparece es el de la empresa emisora).
        $cliente['correo'] = null;
        // La proforma de Bolivia no trae documento: el Telf (8 dígitos sin código de país) no se debe leer como ID.
        $cliente['documento'] = null;
        $cliente['tipo_documento'] = null;

        Log::info('GeminiService extractFromCotizacionResumen (Bolivia): datos extraídos', [
            'source' => $source,
            'extracted' => $extracted,
        ]);

        return [
            'success' => true,
            'error' => null,
            'data' => [
                'cliente' => $cliente,
                'proveedores' => $salida,
            ],
        ];
    }

    /**
     * @param mixed $extracted
     * @param string $source
     * @return array{success: bool, error: null, data: array{cliente: array, proveedores: array}}
     */
    private function packCotizacionResumenExtracted($extracted, $source)
    {
        $extracted = is_array($extracted) ? $extracted : [];
        $proveedores = isset($extracted['proveedores']) && is_array($extracted['proveedores'])
            ? $extracted['proveedores']
            : [];

        foreach ($proveedores as $idx => $prov) {
            if (!is_array($prov)) {
                unset($proveedores[$idx]);
                continue;
            }
            $costos = isset($prov['costos']) && is_array($prov['costos']) ? $prov['costos'] : [];
            $normalizados = [];
            foreach ($costos as $costo) {
                if (!is_array($costo)) {
                    continue;
                }
                $concepto = isset($costo['concepto']) ? trim((string) $costo['concepto']) : '';
                if ($concepto === '') {
                    continue;
                }
                $normalizados[] = [
                    'concepto' => $concepto,
                    'valor' => array_key_exists('valor', $costo) && $costo['valor'] !== null
                        ? (float) $costo['valor']
                        : null,
                ];
            }
            $proveedores[$idx]['costos'] = $this->completarCostosDesdeTotales($normalizados, $prov);
        }

        $proveedores = $this->deduplicarCostosDocumento(array_values($proveedores));
        $cliente = ResumenClienteCampos::sanitizar(
            isset($extracted['cliente']) && is_array($extracted['cliente']) ? $extracted['cliente'] : []
        );

        Log::info('GeminiService extractFromCotizacionResumen: datos extraídos', [
            'source'    => $source,
            'extracted' => $extracted,
        ]);

        return [
            'success' => true,
            'error'   => null,
            'data'    => [
                'cliente'     => $cliente,
                'proveedores' => array_values($proveedores),
            ],
        ];
    }

    /**
     * @param array<int, array{concepto: string, valor: float|null}> $costos
     * @param array<string, mixed> $prov
     * @return array<int, array{concepto: string, valor: float|null}>
     */
    private function completarCostosDesdeTotales(array $costos, array $prov)
    {
        $mapa = [
            'logistica' => 'Logística Internacional',
            'fob' => 'FOB',
            'impuesto' => 'Impuestos',
            'isd' => 'ISD',
        ];
        foreach ($mapa as $campo => $concepto) {
            if (!isset($prov[$campo]) || (float) $prov[$campo] <= 0) {
                continue;
            }
            $yaExiste = false;
            foreach ($costos as $costo) {
                if (ResumenCostoClasificador::tipo($costo['concepto'] ?? '') === $campo) {
                    $yaExiste = true;
                    break;
                }
            }
            if (!$yaExiste) {
                $costos[] = ['concepto' => $concepto, 'valor' => (float) $prov[$campo]];
            }
        }

        return $costos;
    }

    /**
     * FOB/ISD/logística/impuestos son totales del documento. Si Gemini los
     * copia en cada ítem, al sumar quedan multiplicados.
     *
     * @param array<int, array<string, mixed>> $proveedores
     * @return array<int, array<string, mixed>>
     */
    private function deduplicarCostosDocumento(array $proveedores)
    {
        $n = count($proveedores);
        if ($n < 2) {
            return $proveedores;
        }

        $repetidos = [];
        $conteo = [];
        foreach ($proveedores as $p) {
            $vistos = [];
            foreach ($p['costos'] ?? [] as $costo) {
                $key = $this->firmaCosto($costo);
                if ($key === '' || isset($vistos[$key])) {
                    continue;
                }
                $vistos[$key] = true;
                if (!isset($conteo[$key])) {
                    $conteo[$key] = 0;
                }
                $conteo[$key]++;
            }
        }
        foreach ($conteo as $key => $count) {
            if ($count === $n) {
                $repetidos[$key] = true;
            }
        }

        if (count($repetidos) === 0) {
            return $proveedores;
        }

        foreach ($proveedores as $idx => $p) {
            if ($idx === 0) {
                continue;
            }
            $nuevos = [];
            foreach ($p['costos'] ?? [] as $costo) {
                $key = $this->firmaCosto($costo);
                if ($key !== '' && isset($repetidos[$key])) {
                    continue;
                }
                $nuevos[] = $costo;
            }
            $proveedores[$idx]['costos'] = $nuevos;
            $proveedores[$idx]['logistica'] = null;
            $proveedores[$idx]['fob'] = null;
            $proveedores[$idx]['impuesto'] = null;
            $proveedores[$idx]['isd'] = null;
        }

        return $proveedores;
    }

    /**
     * @param mixed $costo
     * @return string
     */
    private function firmaCosto($costo)
    {
        if (!is_array($costo)) {
            return '';
        }
        $concepto = mb_strtolower(trim((string) ($costo['concepto'] ?? '')));
        if ($concepto === '') {
            return '';
        }

        return $concepto . '|' . number_format((float) ($costo['valor'] ?? 0), 4, '.', '');
    }

    /**
     * Genera y parsea JSON desde un prompt de texto (sin archivo adjunto).
     *
     * @param  string  $prompt
     * @param  int  $maxOutputTokens
     * @param  float  $temperature
     * @return array{success: bool, data: array|null, error: string|null}
     */
    /**
     * N.° de BL de un BL draft en PDF.
     *
     * @return array{success: bool, data: array<string, mixed>|null, error: string|null}
     */
    public function extractBlNumber(string $filePath, string $mimeType): array
    {
        $result = $this->callGemini(
            $filePath,
            $mimeType,
            'Este documento es un BL draft. Devuelve bl_number: el número que figura en "B/L. NO." (o "BL No."), sin espacios. Si no aparece, null. No inventes datos.',
            4096,
            ['type' => 'OBJECT', 'properties' => ['bl_number' => ['type' => 'STRING', 'nullable' => true]]]
        );

        return ['success' => (bool) $result['success'], 'data' => $result['data'] ?? null, 'error' => $result['error'] ?? null];
    }

    /**
     * @param  string  $prompt
     * @param  int  $maxOutputTokens
     * @param  float  $temperature
     * @param  array<string, mixed>|null  $responseSchema  Schema Gemini (tipos OBJECT, STRING, etc.)
     * @return array{success: bool, data: array|null, error: string|null, finish_reason: string|null}
     */
    public function analyzeTextAsJson($prompt, $maxOutputTokens = 2048, $temperature = 0.2, $responseSchema = null)
    {
        $apiKey = self::getApiKey();

        if (!$apiKey) {
            Log::error('GeminiService: GEMINI_API_KEY no configurado');
            return ['success' => false, 'data' => null, 'error' => 'GEMINI_API_KEY no configurado', 'finish_reason' => null];
        }

        $generationConfig = [
            'temperature' => (float) $temperature,
            'maxOutputTokens' => (int) $maxOutputTokens,
            'responseMimeType' => 'application/json',
        ];
        if (is_array($responseSchema) && !empty($responseSchema)) {
            $generationConfig['responseSchema'] = $responseSchema;
        }

        $payload = [
            'contents' => [
                [
                    'parts' => [
                        ['text' => (string) $prompt],
                    ],
                ],
            ],
            'generationConfig' => $generationConfig,
        ];

        $url = self::getApiUrl() . '?key=' . $apiKey;

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        curl_setopt($ch, CURLOPT_TIMEOUT, 90);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($curlError) {
            Log::error('GeminiService analyzeTextAsJson: cURL error', ['error' => $curlError]);
            return ['success' => false, 'data' => null, 'error' => 'Error de conexión: ' . $curlError, 'finish_reason' => null];
        }

        if ($httpCode !== 200) {
            Log::error('GeminiService analyzeTextAsJson: HTTP ' . $httpCode, ['response' => $response]);
            return ['success' => false, 'data' => null, 'error' => 'Error de API Gemini (HTTP ' . $httpCode . ')', 'finish_reason' => null];
        }

        $decoded = json_decode($response, true);
        if (!$decoded) {
            return ['success' => false, 'data' => null, 'error' => 'Respuesta inválida de Gemini', 'finish_reason' => null];
        }

        $candidate = isset($decoded['candidates'][0]) ? $decoded['candidates'][0] : [];
        $finishReason = isset($candidate['finishReason']) ? (string) $candidate['finishReason'] : null;

        $textContent = '';
        $parts = isset($candidate['content']['parts']) ? $candidate['content']['parts'] : [];
        foreach ($parts as $part) {
            if (!empty($part['text'])) {
                $textContent .= $part['text'];
            }
        }

        $textContent = preg_replace('/```(?:json)?\s*/', '', trim($textContent));
        $extracted = self::parseJsonPayload($textContent);
        if (!$extracted) {
            $extracted = self::salvageTruncatedJsonObject($textContent);
            if ($extracted) {
                Log::warning('GeminiService analyzeTextAsJson: JSON truncado recuperado parcialmente', [
                    'finish_reason' => $finishReason,
                    'keys' => array_keys($extracted),
                ]);
            }
        }

        if (!$extracted || !is_array($extracted)) {
            Log::warning('GeminiService analyzeTextAsJson: JSON inválido', [
                'finish_reason' => $finishReason,
                'text_preview' => mb_substr($textContent, 0, 600),
                'text_len' => mb_strlen($textContent),
            ]);
            $error = 'No se pudo parsear el JSON de Gemini';
            if ($finishReason === 'MAX_TOKENS') {
                $error = 'Respuesta Gemini truncada (MAX_TOKENS)';
            }

            return ['success' => false, 'data' => null, 'error' => $error, 'finish_reason' => $finishReason];
        }

        return ['success' => true, 'data' => $extracted, 'error' => null, 'finish_reason' => $finishReason];
    }

    /**
     * @param  string  $text
     * @return array<string, mixed>|null
     */
    private static function parseJsonPayload($text)
    {
        $text = trim((string) $text);
        if ($text === '') {
            return null;
        }

        $direct = json_decode($text, true);
        if (is_array($direct)) {
            return $direct;
        }

        $jsonString = self::extractJsonFromText($text);
        if ($jsonString === null) {
            return null;
        }

        $extracted = json_decode($jsonString, true);

        return is_array($extracted) ? $extracted : null;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Privados
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Schema Gemini para comprobantes (fuerza JSON compacto y completo).
     *
     * @return array<string, mixed>
     */
    private static function comprobanteResponseSchema()
    {
        return [
            'type' => 'OBJECT',
            'properties' => [
                'tipo_comprobante' => [
                    'type' => 'STRING',
                    'nullable' => true,
                ],
                'valor_comprobante' => [
                    'type' => 'NUMBER',
                    'nullable' => true,
                ],
                'tiene_detraccion' => [
                    'type' => 'BOOLEAN',
                ],
                'monto_detraccion_dolares' => [
                    'type' => 'NUMBER',
                    'nullable' => true,
                ],
                'monto_detraccion_soles' => [
                    'type' => 'NUMBER',
                    'nullable' => true,
                ],
            ],
            'required' => [
                'tipo_comprobante',
                'valor_comprobante',
                'tiene_detraccion',
                'monto_detraccion_dolares',
                'monto_detraccion_soles',
            ],
        ];
    }

    /**
     * Schema Gemini para el flujo "resumen" (cliente + proveedores sin items).
     *
     * @return array<string, mixed>
     */
    private static function cotizacionResumenResponseSchema()
    {
        return [
            'type' => 'OBJECT',
            'properties' => [
                'cliente' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'nombre' => ['type' => 'STRING', 'nullable' => true],
                        'tipo_documento' => ['type' => 'STRING', 'nullable' => true],
                        'documento' => ['type' => 'STRING', 'nullable' => true],
                        'whatsapp' => ['type' => 'STRING', 'nullable' => true],
                        'correo' => ['type' => 'STRING', 'nullable' => true],
                    ],
                    'required' => ['nombre', 'tipo_documento', 'documento', 'whatsapp', 'correo'],
                ],
                'proveedores' => [
                    'type' => 'ARRAY',
                    'items' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'cbm_total' => ['type' => 'NUMBER', 'nullable' => true],
                            'peso_total' => ['type' => 'NUMBER', 'nullable' => true],
                            'qty_cajas' => ['type' => 'NUMBER', 'nullable' => true],
                            'unidades' => ['type' => 'NUMBER', 'nullable' => true],
                            'incoterm' => ['type' => 'STRING', 'nullable' => true],
                            'productos' => ['type' => 'STRING', 'nullable' => true],
                            'logistica' => ['type' => 'NUMBER', 'nullable' => true],
                            'fob' => ['type' => 'NUMBER', 'nullable' => true],
                            'impuesto' => ['type' => 'NUMBER', 'nullable' => true],
                            'isd' => ['type' => 'NUMBER', 'nullable' => true],
                            'costos' => [
                                'type' => 'ARRAY',
                                'items' => [
                                    'type' => 'OBJECT',
                                    'properties' => [
                                        'concepto' => ['type' => 'STRING', 'nullable' => true],
                                        'valor' => ['type' => 'NUMBER', 'nullable' => true],
                                    ],
                                    'required' => ['concepto', 'valor'],
                                ],
                            ],
                        ],
                        'required' => ['cbm_total', 'peso_total', 'qty_cajas', 'unidades', 'incoterm', 'productos', 'logistica', 'fob', 'impuesto', 'isd', 'costos'],
                    ],
                ],
            ],
            'required' => ['cliente', 'proveedores'],
        ];
    }

    /**
     * Realiza la llamada HTTP a la API de Gemini y retorna el JSON extraído.
     *
     * @param  array<string, mixed>|null  $responseSchema
     * @return array ['success' => bool, 'data' => array|null, 'error' => string|null]
     */
    private function callGemini($filePath, $mimeType, $prompt, $maxOutputTokens = 256, $responseSchema = null)
    {
        $apiKey = self::getApiKey();

        if (!$apiKey) {
            Log::error('GeminiService: GEMINI_API_KEY no configurado');
            return ['success' => false, 'data' => null, 'error' => 'GEMINI_API_KEY no configurado'];
        }

        if (!file_exists($filePath)) {
            Log::error('GeminiService: Archivo no encontrado: ' . $filePath);
            return ['success' => false, 'data' => null, 'error' => 'Archivo no encontrado'];
        }

        $fileContent = file_get_contents($filePath);
        if ($fileContent === false) {
            return ['success' => false, 'data' => null, 'error' => 'No se pudo leer el archivo'];
        }

        $fileBase64 = base64_encode($fileContent);
        $result = $this->requestGeminiJson(
            $mimeType,
            $prompt,
            $maxOutputTokens,
            $responseSchema,
            $fileBase64
        );

        // Reintento solo si Gemini cortó por MAX_TOKENS.
        if (
            empty($result['success'])
            && ($result['finish_reason'] ?? null) === 'MAX_TOKENS'
            && $maxOutputTokens < 8192
        ) {
            $retryTokens = min(8192, max(4096, (int) $maxOutputTokens * 2));
            Log::warning('GeminiService: reintento por MAX_TOKENS', [
                'max_output_tokens' => $retryTokens,
            ]);

            $retry = $this->requestGeminiJson(
                $mimeType,
                $prompt,
                $retryTokens,
                $responseSchema,
                $fileBase64
            );
            if (!empty($retry['success'])) {
                return $retry;
            }

            return $retry;
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>|null  $responseSchema
     * @return array{success: bool, data: array|null, error: string|null, finish_reason?: string|null}
     */
    private function requestGeminiJson(
        $mimeType,
        $prompt,
        $maxOutputTokens,
        $responseSchema,
        $fileBase64,
        $useThinkingBudgetZero = true
    ) {
        $apiKey = self::getApiKey();

        $generationConfig = [
            'temperature' => 0,
            'maxOutputTokens' => (int) $maxOutputTokens,
            'responseMimeType' => 'application/json',
        ];
        if (is_array($responseSchema) && $responseSchema !== []) {
            $generationConfig['responseSchema'] = $responseSchema;
        }

        // Gemini 2.5: thinking consume maxOutputTokens y deja el JSON a medias.
        $model = strtolower(self::getModel());
        $supportsThinkingConfig = str_contains($model, '2.5') || str_contains($model, '2.0');
        if ($useThinkingBudgetZero && $supportsThinkingConfig) {
            $generationConfig['thinkingConfig'] = [
                'thinkingBudget' => 0,
            ];
        }

        $payload = [
            'contents' => [
                [
                    'parts' => [
                        [
                            'inline_data' => [
                                'mime_type' => $mimeType,
                                'data' => $fileBase64,
                            ],
                        ],
                        ['text' => $prompt],
                    ],
                ],
            ],
            'generationConfig' => $generationConfig,
        ];

        $url = self::getApiUrl() . '?key=' . $apiKey;

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        curl_setopt($ch, CURLOPT_TIMEOUT, 90);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($curlError) {
            Log::error('GeminiService: Error cURL: ' . $curlError);

            return ['success' => false, 'data' => null, 'error' => 'Error de conexión: ' . $curlError, 'finish_reason' => null];
        }

        if ($httpCode !== 200) {
            // Si thinkingConfig no es soportado por el modelo, reintentar sin él.
            if (
                $httpCode === 400
                && $useThinkingBudgetZero
                && $supportsThinkingConfig
                && isset($generationConfig['thinkingConfig'])
            ) {
                Log::warning('GeminiService: thinkingConfig rechazado, reintento sin thinkingBudget');

                return $this->requestGeminiJson(
                    $mimeType,
                    $prompt,
                    $maxOutputTokens,
                    $responseSchema,
                    $fileBase64,
                    false
                );
            }

            Log::error('GeminiService: Error HTTP ' . $httpCode, ['response' => $response]);

            return ['success' => false, 'data' => null, 'error' => 'Error de API Gemini (HTTP ' . $httpCode . ')', 'finish_reason' => null];
        }

        $decoded = json_decode($response, true);
        if (!$decoded) {
            Log::error('GeminiService: Respuesta inválida de Gemini', ['response' => $response]);

            return ['success' => false, 'data' => null, 'error' => 'Respuesta inválida de Gemini', 'finish_reason' => null];
        }

        $candidate = isset($decoded['candidates'][0]) ? $decoded['candidates'][0] : [];
        $finishReason = isset($candidate['finishReason']) ? (string) $candidate['finishReason'] : null;

        $textContent = '';
        $parts = isset($candidate['content']['parts']) ? $candidate['content']['parts'] : [];
        foreach ($parts as $part) {
            if (!empty($part['text'])) {
                $textContent .= $part['text'];
            }
        }

        if (trim($textContent) === '') {
            Log::warning('GeminiService: Respuesta vacía', [
                'finish_reason' => $finishReason,
                'decoded' => $decoded,
            ]);

            return ['success' => false, 'data' => null, 'error' => 'Respuesta vacía de Gemini', 'finish_reason' => $finishReason];
        }

        $textContent = preg_replace('/```(?:json)?\s*/', '', $textContent);
        $textContent = trim($textContent);

        $extracted = self::parseJsonPayload($textContent);
        if (!$extracted) {
            $extracted = self::salvageTruncatedJsonObject($textContent);
            if ($extracted) {
                Log::warning('GeminiService: JSON truncado recuperado parcialmente', [
                    'finish_reason' => $finishReason,
                    'keys' => array_keys($extracted),
                    'text_preview' => mb_substr($textContent, 0, 400),
                ]);
            }
        }

        if (!$extracted || !is_array($extracted)) {
            Log::warning('GeminiService: No se pudo parsear JSON', [
                'text' => $textContent,
                'parts_count' => count($parts),
                'finish_reason' => $finishReason,
            ]);

            $error = 'No se pudo parsear el JSON extraído';
            if ($finishReason === 'MAX_TOKENS') {
                $error = 'Respuesta Gemini truncada (MAX_TOKENS)';
            }

            return ['success' => false, 'data' => null, 'error' => $error, 'finish_reason' => $finishReason];
        }

        return ['success' => true, 'data' => $extracted, 'error' => null, 'finish_reason' => $finishReason];
    }

    /**
     * Recupera un objeto JSON cortado a mitad (p. ej. ..."monto_detraccion_dolares": 106.00, "monto_).
     *
     * @return array<string, mixed>|null
     */
    private static function salvageTruncatedJsonObject($text)
    {
        $text = trim((string) $text);
        $first = strpos($text, '{');
        if ($first === false) {
            return null;
        }

        $chunk = substr($text, $first);

        // Quitar solo basura incompleta al final (no borrar el último campo válido).
        $chunk = preg_replace('/,\s*"[^"]*$/', '', $chunk);                 // ,"monto_
        $chunk = preg_replace('/,\s*"[^"]+"\s*:\s*"[^"]*$/', '', $chunk); // ,"k": "inc
        $chunk = preg_replace('/,\s*"[^"]+"\s*:\s*-?\d*\.$/', '', $chunk); // ,"k": 12.
        $chunk = preg_replace('/,\s*"[^"]+"\s*:\s*-$/', '', $chunk);       // ,"k": -
        $chunk = preg_replace('/,\s*"[^"]+"\s*:\s*$/', '', $chunk);        // ,"k":
        $chunk = rtrim((string) $chunk, ", \n\r\t");

        if ($chunk === '' || $chunk[0] !== '{') {
            return null;
        }

        if (substr($chunk, -1) !== '}') {
            $chunk .= '}';
        }

        $decoded = json_decode($chunk, true);

        return is_array($decoded) && $decoded !== [] ? $decoded : null;
    }

    /**
     * Extrae el primer objeto JSON de un texto que puede tener prefijo/sufijo
     * (ej. "Here is the JSON requested:\n\n{...}").
     */
    private static function extractJsonFromText(string $text): ?string
    {
        $text = trim($text);
        if ($text === '') {
            return null;
        }

        $first = strpos($text, '{');
        if ($first === false) {
            return null;
        }

        $depth = 0;
        $inString = false;
        $escape = false;
        $len = strlen($text);

        for ($i = $first; $i < $len; $i++) {
            $c = $text[$i];

            if ($escape) {
                $escape = false;
                continue;
            }

            if ($inString) {
                if ($c === '\\') {
                    $escape = true;
                } elseif ($c === '"') {
                    $inString = false;
                }
                continue;
            }

            if ($c === '"') {
                $inString = true;
                continue;
            }

            if ($c === '{') {
                $depth++;
            } elseif ($c === '}') {
                $depth--;
                if ($depth === 0) {
                    return substr($text, $first, $i - $first + 1);
                }
            }
        }

        return null;
    }

    private function errorResultComprobante()
    {
        return [
            'success'                  => false,
            'error'                    => null,
            'tipo_comprobante'         => null,
            'valor_comprobante'        => null,
            'tiene_detraccion'         => false,
            'monto_detraccion_dolares' => null,
            'monto_detraccion_soles'   => null,
        ];
    }
}
