# Rotulados especiales — textos para plantillas v2 (Meta)

Estos son los textos para crear las versiones nuevas en **WhatsApp Business (Meta)**.
Las plantillas **v1 siguen activas** hasta que Meta apruebe las v2.
El texto del chat y el fallback del inbox ya usan estos textos (`App\Support\WhatsApp\RotuladoMensajes`).

## Mapeo

| Tipo | Plantilla actual | Plantilla nueva |
|---|---|---|
| Ropa / Tela / Ropa interior | `pb_rotulado_etiqueta_ropa_v1` y `pb_rotulado_etiqueta_ropa_interior_v1` | `pb_rotulado_etiqueta_textil_v2` |
| Maquinaria | `pb_rotulado_etiqueta_maquinaria_v1` | `pb_rotulado_etiqueta_maquinaria_v2` |
| VMP | `pb_rotulado_pdf_producto_v1` (PDF) | `pb_rotulado_etiqueta_vmp_v2` |
| Calzado | `pb_rotulado_etiqueta_calzado_v1` | `pb_rotulado_etiqueta_calzado_v2` |

Todas: categoría **Utility**, idioma **es_PE**, encabezado **DOCUMENT** (PDF de ejemplo) y variable `{{codigo_proveedor}}`.
El enlace del Excel VIN (`pb_rotulado_vin_link_v1`) se mantiene como plantilla aparte.

## 1. Textil (ropa / tela / ropa interior)

**Plantilla:** `pb_rotulado_etiqueta_textil_v2`

```
¡ATENCIÓN! Etiqueta Obligatoria: Prendas y Textiles

Por regulación de Aduanas - Perú, todo producto textil requiere una etiqueta cosida o sublimada de manera obligatoria.

Pide a tu proveedor (#{{codigo_proveedor}}) que cumpla con esto antes de despachar:
1. La etiqueta debe estar en ESPAÑOL (NO en chino).
2. Debe tomar una foto de la etiqueta ya cosida/sublimada en la prenda antes de enviarla a nuestro almacén y mandarla al WhatsApp: 938 787 951.

De no cumplir, la carga NO podrá ser embarcada. Evita sanciones, multas, retenciones o el decomiso de tu mercadería por incumplimiento aduanero.
```

## 2. Maquinaria

**Plantilla:** `pb_rotulado_etiqueta_maquinaria_v2`

```
¡ATENCIÓN! Placa Obligatoria: Maquinarias y Equipos

Por regulación de Aduanas - Perú, toda maquinaria requiere tener su placa de identificación pegada o remachada directamente en el producto.

Pide a tu proveedor (#{{codigo_proveedor}}) que cumpla con esto antes de despachar:
1. La placa debe estar en ESPAÑOL (NO en chino).
2. Debe tomar una foto de la placa ya pegada en el mismo equipo antes de enviarlo a nuestro almacén y mandarla al WhatsApp: 938 787 951.

De no cumplir, la carga NO podrá ser embarcada. Evita sanciones, multas o retenciones de tu mercadería por incumplimiento aduanero.
```

## 3. VMP (VIN y motor)

**Plantilla:** `pb_rotulado_etiqueta_vmp_v2`

```
¡ATENCIÓN! Grabado Obligatorio: Códigos VIN y Motor (VMP)

Por regulación de Aduanas - Perú, todo Vehículo de Movilidad Personal (VMP) requiere tener grabados de fábrica el código VIN (chasis) y el código de motor directamente en la estructura del vehículo (no sirven stickers ni etiquetas pegadas).

Pide a tu proveedor (#{{codigo_proveedor}}) que cumpla con estos 3 pasos antes de despachar:
1. Verificar que ambos códigos (VIN y Motor) estén grabados/troquelados de forma legible y permanente en cada VMP.
2. Llenar el formato Excel con la lista completa y exacta de la relación de códigos VIN y Motor de toda la carga.
3. Tomar fotos claras de ambos grabados en el vehículo antes de enviarlo a nuestro almacén y mandar las fotos junto con el Excel al WhatsApp: 938 787 951.

De no cumplir, la carga NO podrá ser embarcada. Evita sanciones, multas, retenciones o el decomiso de tu mercadería por incumplimiento aduanero.
```

> Si se quiere que el mismo mensaje lleve el enlace del Excel, agregar al final:
> `Formato Excel: {{link_vin}}`

## 4. Calzado

**Plantilla:** `pb_rotulado_etiqueta_calzado_v2`

```
¡ATENCIÓN! Etiqueta Obligatoria: Calzado

Por regulación de Aduanas - Perú, todo calzado requiere tener su etiqueta cosida, estampada o adherida de forma permanente en la lengüeta (no sirve que venga únicamente en la caja o en un sticker suelto).

Pide a tu proveedor (#{{codigo_proveedor}}) que cumpla con esto antes de despachar:
1. La etiqueta en la lengüeta debe estar en ESPAÑOL (NO en chino), detallando materiales (capellada, forro, planta) y país de origen.
2. Debe tomar una foto clara de la etiqueta ya colocada en la lengüeta del calzado antes de enviarlo a nuestro almacén y mandarla al WhatsApp: 938 787 951.

De no cumplir, la carga NO podrá ser embarcada. Evita sanciones, multas, retenciones o el decomiso de tu mercadería por incumplimiento aduanero.
```

## Activación

1. Crear y aprobar las 4 plantillas v2 en Meta.
2. Cambiar en `app/Support/WhatsApp/CoordinacionWhatsappPayload.php` los nombres `_v1` por `_v2` en los métodos de rotulado.
3. Desplegar. Mientras no se aprueben, la v1 sigue saliendo.

Largos de referencia (límite Meta: 1024 caracteres): textil 676, maquinaria 597, VMP 972, calzado 796.
