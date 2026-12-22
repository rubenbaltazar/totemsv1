<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\Ventas\VentaController;


Route::middleware('auth:sanctum')->group(function () {
    Route::get('/user', function (Request $request) {
        return $request->user();
    });

    Route::prefix('ventas')->group(function () {
        Route::get('/deudas', [VentaController::class, 'buscarDeuda']);
        Route::get('/qr/bmsc', [VentaController::class, 'getQRVenta']);
        Route::get('/qr/estadoerp', [VentaController::class, 'getQREstadoErp']);
        Route::get('/deudas/saldopago', [VentaController::class, 'getSaldoPagoErp']);
        Route::post('/cognos/facturar', [VentaController::class, 'setFacturaCognos']);
    });

});

/*
Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');


Route::get('/ventas/deudas', [VentaController::class, 'buscarDeuda']);
Route::get('/ventas/qrbm', [VentaController::class, 'getQRVenta']);*/