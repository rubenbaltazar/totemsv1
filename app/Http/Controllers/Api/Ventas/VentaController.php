<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Ventas;

use App\Http\Controllers\Controller;
use App\Services\Ventas\VentaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class VentaController extends Controller
{
    public function __construct(
        protected VentaService $ventaService
    ) {
    }

    /**
     * Consulta las deudas del cliente por CI, código o apellido.
     */
    public function buscarDeuda(Request $request): JsonResponse
    {
        $validator = Validator::make($request->query(), [
            'tipo' => ['required', 'string', 'in:ci,codigo,apellido'],
            'criterio' => ['required', 'string', 'min:1', 'max:100'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'title' => 'Datos inválidos',
                'msg' => 'Debe ingresar un tipo (ci, codigo, apellido) y criterio de búsqueda válidos.',
                'data' => null,
            ], 400);
        }

        $deudas = $this->ventaService->obtenerDeudaCliente(
            tipo: $request->query('tipo'),
            criterio: trim($request->query('criterio'))
        );

        return response()->json([
            'success' => true,
            'title' => 'OK',
            'msg' => count($deudas) > 0 ? 'Deudas encontradas.' : 'El cliente no tiene deudas pendientes.',
            'data' => $deudas,
            'consultado_por' => $request->user()?->name ?? 'Sistema',
        ], 200);
    }

    /**
     * Genera un código QR en el banco BMSC para una venta.
     */
    public function getQRVenta(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'id_venta' => ['required', 'integer', 'min:1'],
            'monto' => ['required', 'numeric', 'gt:0'],
            'id_usuario' => ['nullable', 'integer', 'min:1'],
            'aliasqr' => ['nullable', 'string', 'max:50'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'title' => 'Datos inválidos',
                'msg' => 'Verifique el id_venta y que el monto sea mayor a 0.',
                'data' => null,
            ], 400);
        }

        $resultadoQR = $this->ventaService->generarQrVenta([
            'id_venta' => (int) $request->input('id_venta'),
            'id_usuario' => (int) $request->input('id_usuario', 1),
            'monto' => (float) $request->input('monto')
        ]);
        // si existe algun error o $resultadoQR['success']==false
        if (!$resultadoQR['success']) {

            return response()->json($resultadoQR, $resultadoQR['http_code']);


        }

        return response()->json([
            'success' => true,
            'title' => 'OK',
            'msg' => $resultadoQR['msg'] ?? 'QR generado correctamente.',
            'data' => $resultadoQR['data'],
        ], 200);
    }

    /**
     * Consulta el estado de un QR en el ERP.
     */
    public function getQREstadoErp(Request $request): JsonResponse
    {
        $validator = Validator::make($request->input(), [
            'qrId' => ['required', 'string', 'min:1', 'max:150'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'title' => 'Datos inválidos',
                'msg' => 'Debe ingresar un qrId válido.',
                'data' => null,
            ], 400);
        }

        $resultado = $this->ventaService->verificarEstadoQr([
            'qrId' => trim($request->input('qrId')),
            'id_venta' => (int)$request->input('id_venta')

        ]);
/*
        $resultado = $this->ventaService->verificarEstadoQr([
            'qrId' => $request->string('qrId')->trim()->toString(),
            'id_venta' => (int) $request->input('id_venta'),
        ]);*/

        if (!$resultado) {
            return response()->json([
                'success' => false,
                'title' => 'No encontrado',
                'msg' => 'No se encontró el estado para el QR proporcionado.',
                'data' => null,
            ], 404);

        }

        return response()->json([
            'success' => true,
            'title' => 'OK',
            'msg' => 'Existe QR válido.',
            'data' => $resultado,
        ], 200);
    }

    /**
     * Calcula el saldo pendiente de pago de una venta.
     */
    public function getSaldoPagoErp(Request $request): JsonResponse
    {
        $validator = Validator::make($request->query(), [
            'id_venta' => ['required', 'integer', 'min:1'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'title' => 'Datos inválidos',
                'msg' => 'Debe ingresar un id_venta válido.',
                'data' => null,
            ], 400);
        }

        $resultado = $this->ventaService->ServSaldoPagoVenta([
            'id_venta' => (int) $request->query('id_venta'),
        ]);

        if (!$resultado) {
            return response()->json([
                'success' => false,
                'title' => 'No encontrado',
                'msg' => 'No se encontró la venta proporcionada.',
                'data' => null,
            ], 404);
        }

        return response()->json([
            'success' => true,
            'title' => 'OK',
            'msg' => 'Saldo calculado correctamente.',
            'data' => $resultado,
        ], 200);
    }
    // En tu controlador de /ventas/facturar
    public function setFacturaCognos(Request $request, VentaService $service)
    {
        $resultado = $service->setFacturaVenta($request->all());

        if (!($resultado['success'] ?? false)) {
            return response()->json([
                'success' => false,
                'title' => 'Controller:Error en el servicio de Facturacion (setFacturaVenta)',
                'msg' => $resultado['msg'] ?? 'Error al facturar.Controller Respuesta',
                'data' => null,

            ], 422);
        }

        return response()->json([
            'success' => $resultado['success'],
            'title' => 'Controller: Repuesta Correcta',
            'msg' => $resultado['msg'] ?? 'QR generado correctamente.',
            'data' => $resultado['data'],
        ], 200);
    }
}