<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Clientes\ComprobanteFormController;

Route::group(['prefix' => 'clientes/comprobante-form', 'middleware' => ['org.key', 'jwt.external']], function () {
    // Obtener importadores (cotizaciones confirmadas) para un contenedor
    Route::get('/{referencia}', [ComprobanteFormController::class, 'getClientes']);
    // Guardar formulario
    Route::post('/{referencia}', [ComprobanteFormController::class, 'store']);
});
