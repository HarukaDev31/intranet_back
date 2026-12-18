<?php

use App\Http\Controllers\Api\Integration\CotizacionResumenIntegracionController;
use App\Http\Controllers\Api\Integration\ProveedorCodigoIntegracionController;
use App\Http\Controllers\Api\Integration\RecepcionBodegaIntegracionController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API de integración para otras organizaciones
|--------------------------------------------------------------------------
| Base: /api/integration/v1
| Autenticación: Authorization: Bearer pbk_... (ver AuthenticateApiClient).
| Cada ruta exige un scope; cada token pertenece a UNA organización y solo ve/modifica
| lo suyo. El middleware aplica límite por minuto, cuota diaria y registra la auditoría.
| Sin sesión web/JWT: no mezclar con los grupos jwt.auth.
*/
Route::prefix('integration/v1')->group(function () {
    Route::get('cotizaciones-resumen', [CotizacionResumenIntegracionController::class, 'listar'])
        ->middleware('api.client:cotizaciones-resumen:read')
        ->name('integration.cotizaciones-resumen.listar');

    Route::post('cotizaciones-resumen', [CotizacionResumenIntegracionController::class, 'crear'])
        ->middleware('api.client:cotizaciones-resumen:create')
        ->name('integration.cotizaciones-resumen.crear');

    // PUT (JSON, sin PDF) o POST con _method=PUT (multipart, con PDF): PHP no lee multipart en PUT real.
    Route::match(['put', 'post'], 'cotizaciones-resumen/{id}', [CotizacionResumenIntegracionController::class, 'actualizar'])
        ->whereNumber('id')
        ->middleware('api.client:cotizaciones-resumen:update')
        ->name('integration.cotizaciones-resumen.actualizar');

    Route::put('cotizaciones-resumen/{id}/estado', [CotizacionResumenIntegracionController::class, 'actualizarEstado'])
        ->whereNumber('id')
        ->middleware('api.client:cotizaciones-resumen:update-state')
        ->name('integration.cotizaciones-resumen.estado');

    Route::delete('cotizaciones-resumen/{id}', [CotizacionResumenIntegracionController::class, 'eliminar'])
        ->whereNumber('id')
        ->middleware('api.client:cotizaciones-resumen:delete')
        ->name('integration.cotizaciones-resumen.eliminar');

    Route::put('proveedores/{id}/code-supplier', [ProveedorCodigoIntegracionController::class, 'actualizar'])
        ->whereNumber('id')
        ->middleware('api.client:proveedores:update-code')
        ->name('integration.proveedores.code-supplier');

    Route::get('recepciones', [RecepcionBodegaIntegracionController::class, 'listar'])
        ->middleware('api.client:recepciones:read')
        ->name('integration.recepciones.listar');

    Route::get('recepciones/{id}', [RecepcionBodegaIntegracionController::class, 'ver'])
        ->whereNumber('id')
        ->middleware('api.client:recepciones:read')
        ->name('integration.recepciones.ver');

    Route::get('recepciones/{id}/archivos/{archivoId}', [RecepcionBodegaIntegracionController::class, 'archivo'])
        ->whereNumber(['id', 'archivoId'])
        ->middleware('api.client:recepciones:read')
        ->name('integration.recepciones.archivo');

    Route::put('webhooks/recepciones', [RecepcionBodegaIntegracionController::class, 'guardarWebhook'])
        ->middleware('api.client:recepciones:webhook')
        ->name('integration.recepciones.webhook');

    Route::delete('webhooks/recepciones', [RecepcionBodegaIntegracionController::class, 'quitarWebhook'])
        ->middleware('api.client:recepciones:webhook')
        ->name('integration.recepciones.webhook.quitar');
});
