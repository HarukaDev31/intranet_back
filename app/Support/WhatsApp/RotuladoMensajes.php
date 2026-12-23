<?php

namespace App\Support\WhatsApp;

/**
 * Textos de los avisos de rotulado especial (propuesta v2).
 *
 * Se usan para el texto que se escribe en el chat y para el fallback del inbox.
 * El cuerpo aprobado en WhatsApp (Meta) debe coincidir con estos textos.
 * El placeholder {{codigo_proveedor}} se reemplaza por el código del proveedor
 * en el chat; en Meta se mantiene como variable.
 */
class RotuladoMensajes
{
    public const TEXTIL = <<<'TXT'
¡ATENCIÓN! Etiqueta Obligatoria: Prendas y Textiles

Por regulación de Aduanas - Perú, todo producto textil requiere una etiqueta cosida o sublimada de manera obligatoria.

Pide a tu proveedor (#{{codigo_proveedor}}) que cumpla con esto antes de despachar:
1. La etiqueta debe estar en ESPAÑOL (NO en chino).
2. Debe tomar una foto de la etiqueta ya cosida/sublimada en la prenda antes de enviarla a nuestro almacén y mandarla al WhatsApp: 938 787 951.

De no cumplir, la carga NO podrá ser embarcada. Evita sanciones, multas, retenciones o el decomiso de tu mercadería por incumplimiento aduanero.
TXT;

    public const MAQUINARIA = <<<'TXT'
¡ATENCIÓN! Placa Obligatoria: Maquinarias y Equipos

Por regulación de Aduanas - Perú, toda maquinaria requiere tener su placa de identificación pegada o remachada directamente en el producto.

Pide a tu proveedor (#{{codigo_proveedor}}) que cumpla con esto antes de despachar:
1. La placa debe estar en ESPAÑOL (NO en chino).
2. Debe tomar una foto de la placa ya pegada en el mismo equipo antes de enviarlo a nuestro almacén y mandarla al WhatsApp: 938 787 951.

De no cumplir, la carga NO podrá ser embarcada. Evita sanciones, multas o retenciones de tu mercadería por incumplimiento aduanero.
TXT;

    public const VMP = <<<'TXT'
¡ATENCIÓN! Grabado Obligatorio: Códigos VIN y Motor (VMP)

Por regulación de Aduanas - Perú, todo Vehículo de Movilidad Personal (VMP) requiere tener grabados de fábrica el código VIN (chasis) y el código de motor directamente en la estructura del vehículo (no sirven stickers ni etiquetas pegadas).

Pide a tu proveedor (#{{codigo_proveedor}}) que cumpla con estos 3 pasos antes de despachar:
1. Verificar que ambos códigos (VIN y Motor) estén grabados/troquelados de forma legible y permanente en cada VMP.
2. Llenar el formato Excel con la lista completa y exacta de la relación de códigos VIN y Motor de toda la carga.
3. Tomar fotos claras de ambos grabados en el vehículo antes de enviarlo a nuestro almacén y mandar las fotos junto con el Excel al WhatsApp: 938 787 951.

De no cumplir, la carga NO podrá ser embarcada. Evita sanciones, multas, retenciones o el decomiso de tu mercadería por incumplimiento aduanero.
TXT;

    public const CALZADO = <<<'TXT'
¡ATENCIÓN! Etiqueta Obligatoria: Calzado

Por regulación de Aduanas - Perú, todo calzado requiere tener su etiqueta cosida, estampada o adherida de forma permanente en la lengüeta (no sirve que venga únicamente en la caja o en un sticker suelto).

Pide a tu proveedor (#{{codigo_proveedor}}) que cumpla con esto antes de despachar:
1. La etiqueta en la lengüeta debe estar en ESPAÑOL (NO en chino), detallando materiales (capellada, forro, planta) y país de origen.
2. Debe tomar una foto clara de la etiqueta ya colocada en la lengüeta del calzado antes de enviarlo a nuestro almacén y mandarla al WhatsApp: 938 787 951.

De no cumplir, la carga NO podrá ser embarcada. Evita sanciones, multas, retenciones o el decomiso de tu mercadería por incumplimiento aduanero.
TXT;

    public static function chat(string $text, string $supplierCode): string
    {
        return str_replace('{{codigo_proveedor}}', $supplierCode, $text);
    }
}
