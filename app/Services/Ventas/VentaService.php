<?php

declare(strict_types=1);

namespace App\Services\Ventas;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class VentaService
{
    /**
     * Consulta las deudas en PostgreSQL asociando sias_serv_venta con sias_gral_cliente.
     */
    public function obtenerDeudaCliente(string $tipo, string $criterio): array
    {
        return $this->obtenerDeudaClienteBase($tipo, $criterio);
    }
    private function obtenerDeudaClienteBase(string $tipo, string $criterio): array
    {
        $filtroCliente = '';
        $params = [];

        switch ($tipo) {
            case 'ci':
                $filtroCliente = 'AND (cli.cliente_numero_identificacion = :criterio OR cli.cliente_nit = :criterio)';
                $params['criterio'] = $criterio;
                break;

            case 'codigo':
                $filtroCliente = 'AND cli.cliente_codigo = :criterio';
                $params['criterio'] = $criterio;
                break;

            case 'apellido':
                $criterioSeguro = addcslashes($criterio, '%_\\');
                $filtroCliente = 'AND (cli.cliente_primer_apellido ILIKE :criterio OR cli.cliente_segundo_apellido ILIKE :criterio)';
                $params['criterio'] = "%{$criterioSeguro}%";
                break;

            default:
                return [];
        }
        ///venta_detalle_precio_parcial
        $sql = "
        SELECT
            v.*,
            COALESCE(d.articulos_venta, '') AS articulos_venta,
            COALESCE(d.venta_total_parcial, 0) AS venta_total_parcial,
             COALESCE(d.venta_detalle_precio_parcial, 0) AS venta_detalle_precio_parcial,
              COALESCE(d.venta_detalle_descuento_parcial, 0) AS venta_detalle_descuento_parcial,
               COALESCE(d.venta_detalle_recargo_parcial, 0) AS venta_detalle_recargo_parcial,

            COALESCE(p.total_pago_recibido, 0) AS total_pago_recibido,
            ROUND(
                (COALESCE(d.venta_total_parcial, 0) - COALESCE(p.total_pago_recibido, 0))::numeric,
                2
            ) AS saldo_venta_pagar
        FROM (
            SELECT
                v.id_venta,
                v.venta_fecha,
                v.venta_numero,
                v.venta_codigo,
                v.venta_numero_factura,
                v.venta_descripcion,
                v.et,
                v.venta_nit,
                v.venta_nit_razon_social,
                v.venta_nit_complemento,
                cli.id_cliente,
                cli.cliente_nombre_completo,
                cli.cliente_codigo,
                cli.cliente_nit,
                cli.cliente_razon_social,
                cli.cliente_nombre AS cliente_nombres,
                CONCAT_WS(' ', cli.cliente_primer_apellido, cli.cliente_segundo_apellido) AS cliente_apellidos,
                cli.cliente_numero_identificacion,
                cli.cliente_celular,
                cli.cliente_correo
            FROM sias_serv_venta v
            JOIN sias_gral_cliente cli ON v.id_cliente = cli.id_cliente
            WHERE v.et IN ('R', 'A', 'P')
            {$filtroCliente}
            ORDER BY v.id_venta DESC
            LIMIT 7
        ) v
        LEFT JOIN LATERAL (
            SELECT
                SUM(
                    ssvd.venta_detalle_cantidad *
                    ((ssvd.venta_detalle_precio + ssvd.venta_detalle_recargo) - ssvd.venta_detalle_descuento)
                ) AS venta_total_parcial,
                SUM(ssvd.venta_detalle_cantidad * ssvd.venta_detalle_precio) AS venta_detalle_precio_parcial,
                SUM(ssvd.venta_detalle_cantidad * ssvd.venta_detalle_descuento) AS venta_detalle_descuento_parcial,
                SUM(ssvd.venta_detalle_cantidad * ssvd.venta_detalle_recargo) AS venta_detalle_recargo_parcial,
                STRING_AGG(
                    CONCAT_WS(' - ', sia.articulo_codigo, sia.articulo_nombre),
                    ', '
                ) AS articulos_venta
            FROM sias_serv_venta_detalle ssvd
            JOIN sias_inv_articulo sia ON ssvd.id_articulo = sia.id_articulo
            WHERE ssvd.id_venta = v.id_venta
              AND ssvd.et IS DISTINCT FROM 'X'
        ) d ON TRUE
        LEFT JOIN LATERAL (
            SELECT SUM(ssfp.forma_pago_monto_final) AS total_pago_recibido
            FROM sias_serv_forma_pago ssfp
            WHERE ssfp.id_venta = v.id_venta
              AND ssfp.et IS DISTINCT FROM 'X'
        ) p ON TRUE
        ORDER BY v.id_venta DESC
    ";

        $resultados = DB::connection('pgsql')->select($sql, $params);

        return array_map(fn($item) => (array) $item, $resultados);
    }

    /**
     * Consulta el último estado registrado de un QR en el ERP.
     *
     * Busca por código QR, alias o id de venta (cualquiera de los tres).
     */
    public function verificarEstadoQr(array $data): ?array
    {
        $qrId = trim((string) ($data['qrId'] ?? ''));
        $idVenta = (int) ($data['id_venta'] ?? 0);

        if ($qrId === '' || $idVenta <= 0) {
            return null;
        }
        // revisar esto maniana
        $sql = "
                SELECT *
                FROM sias_serv_venta_qr
                WHERE venta_qr_codigo_qr = :busqueda
                AND id_venta = :id_venta
                ORDER BY id_venta_qr DESC
                LIMIT 1
            ";
        //echo $sql;

        $resultado = DB::connection('pgsql')->selectOne($sql, [
            'busqueda' => $qrId,
            'id_venta' => $idVenta,
        ]);

        return $resultado ? (array) $resultado : null;
    }

    /**
     * Genera un QR de cobro en el banco BMSC validando previamente el saldo pendiente.
     */
    public function generarQrVenta(array $datos_venta): array
    {
        $id_usuario = (int) ($datos_venta['id_usuario'] ?? 1);
        $montoGenerarQR = round((float) ($datos_venta['monto'] ?? 0), 2);
        $id_venta = (int) ($datos_venta['id_venta'] ?? 0);

        if ($montoGenerarQR <= 0 || $id_venta <= 0) {
            return [
                'success' => false,
                'http_code' => 400,
                'msg' => 'Datos de cobro inválidos: el ID de venta y el monto deben ser mayores a 0.',
                'data' => null,
            ];
        }

        // 1. Verificar saldo real en PostgreSQL antes de emitir el QR al banco
        $saldoInfo = $this->ServSaldoPagoVenta(['id_venta' => $id_venta]);

        if (!isset($saldoInfo['saldo_venta_pagar'])) {
            return [
                'success' => false,
                'http_code' => 404,
                'msg' => 'No se encontró saldo pendiente para la venta especificada.',
                'data' => null,
            ];
        }

        $saldoPendiente = round((float) $saldoInfo['saldo_venta_pagar'], 2);

        if ($saldoPendiente <= 0) {
            return [
                'success' => false,
                'http_code' => 422,
                'msg' => 'Esta venta no tiene saldo pendiente por pagar.',
                'data' => null,
            ];
        }

        if ($montoGenerarQR > $saldoPendiente) {
            return [
                'success' => false,
                'http_code' => 422,
                'msg' => "El monto ({$montoGenerarQR}) supera el saldo pendiente ({$saldoPendiente}).",
                'data' => null,
            ];
        }

        // 2. Preparar petición al banco BMSC
        $url = config('services.bmsc.url');
        $user = config('services.bmsc.user');
        $password = config('services.bmsc.password');
        $callback = config('services.bmsc.callback', 'https://rest.cba.com.bo/public/api/cba/qr/bmsc/confirmarPago');

        if (empty($url) || empty($user) || empty($password)) {
            return [
                'success' => false,
                'http_code' => 500,
                'msg' => 'Credenciales del servicio BMSC no configuradas en el servidor.',
                'data' => null,
            ];
        }

        // Alias único: incluye timestamp para evitar colisión si se genera
        // más de un QR el mismo día para la misma venta.
        $aliasqr = now()->format('dmY');
        $alias = "{$id_usuario}_{$id_venta}_{$aliasqr}";

        // Vencimiento: +24h desde ahora (configurable vía config, default 1 día).
        $diasVigencia = (int) config('services.bmsc.qr_vigencia_dias', 1);
        $fechaVencimiento = now()->addDays($diasVigencia)->format('d/m/Y');

        $datosQR = [
            'alias' => $alias,
            'identificador' => $id_venta,
            'callback' => $callback,
            'detalleGlosa' => "venta {$id_venta}",
            'monto' => $montoGenerarQR,
            'moneda' => 'BOB',
            'fechaVencimiento' => $fechaVencimiento,
            'tipoSolicitud' => 'API',
        ];

        try {
            $resultado = Http::withBasicAuth($user, $password)
                ->acceptJson()
                ->asJson()
                ->timeout(30)
                ->withOptions(['verify' => true])
                ->post($url, $datosQR);

            $json = $resultado->json();
            $isJson = is_array($json);

            Log::channel('bmsc')->info('Respuesta Servicio BMSC (RAW)', [
                'status' => $resultado->status(),
                'headers' => $resultado->headers(),
                'body' => $resultado->body(),
            ]);

            $success = (bool) ($json['success'] ?? $resultado->successful());



            return [
                'success' => $success,
                'http_code' => $resultado->status(),
                'msg' => $json['msg'] ?? ($resultado->successful() ? 'QR generado correctamente.' : 'Error al generar el QR en el banco.'),
                'data' => $isJson ? [
                    'qrId' => $json['qrId'] ?? null,
                    'qrImageFisica' => $json['qrImageFisica'] ?? null,
                    'dominio' => $json['dominio'] ?? null,
                    'alias' => $json['alias'] ?? $alias,
                    'identificador' => $json['identificador'] ?? $id_venta,
                    'monto' => $json['monto'] ?? $montoGenerarQR,
                    'imagen' => $json['imagen'] ?? ($json['resultsw']['objeto']['imagenQr'] ?? null),
                ] : $resultado->body(),
                'resultsw' => $isJson ? $json['resultsw'] : null,
                'content_type' => $resultado->header('Content-Type'),
            ];

        } catch (ConnectionException $e) {
            report($e);

            return [
                'success' => false,
                'http_code' => 502,
                'msg' => 'No se pudo conectar con el servicio bancario del ERP.',
                'data' => null,
            ];
        } catch (\Throwable $e) {
            report($e);

            return [
                'success' => false,
                'http_code' => 500,
                'msg' => 'Error interno inesperado al procesar la solicitud QR.',
                'data' => null,
            ];
        }
    }

    /**
     * Calcula el saldo pendiente de una venta redondeado a 2 decimales.
     */
    public function ServSaldoPagoVenta(array $data): ?array
    {
        $id_venta = $data['id_venta'] ?? null;

        if ($id_venta === null) {
            return null;
        }

        $sql = "
        WITH detalle AS (
            SELECT
                id_venta,
                COALESCE(SUM(venta_total_parcial), 0) AS total_detalle
            FROM vw_sias_serv_venta_detalle
            WHERE id_venta = :id_venta
            AND et IS DISTINCT FROM 'X'
            GROUP BY id_venta
        ),
        pagos AS (
            SELECT
                id_venta,
                COALESCE(SUM(total_recibido), 0) AS total_pagado
            FROM vw_sias_serv_forma_pago
            WHERE id_venta = :id_venta
            AND et IS DISTINCT FROM 'X'
            GROUP BY id_venta
        )
        SELECT
            v.id_venta,
            ROUND(
                COALESCE(d.total_detalle, 0) - COALESCE(p.total_pagado, 0),
                2
            ) AS saldo_venta_pagar,
            COALESCE(d.total_detalle, 0) AS venta_total_parcial,
            COALESCE(p.total_pagado, 0) AS venta_monto_pagado
        FROM sias_serv_venta v
        LEFT JOIN detalle d ON d.id_venta = v.id_venta
        LEFT JOIN pagos p ON p.id_venta = v.id_venta
        WHERE v.id_venta = :id_venta;
        ";

        $resultado = DB::connection('pgsql')->selectOne($sql, [
            'id_venta' => (int) $id_venta,
        ]);

        return $resultado ? (array) $resultado : null;
    }

    /**
     * Emite la factura de una venta consumiendo el motor impositivo externo.
     *
     * Flujo:
     *  1. Lock por venta (evita doble facturación concurrente).
     *  2. Idempotencia: revisar en motor impositivo.
     *  3. Validar saldo pagado.
     *  4. Armar payload.
     *  5. Enviar al motor.
     *  6. Normalizar respuesta.
     *  7. Persistir factura localmente (respaldo).
     */
    public function setFacturaVenta(array $request): array
    {
        $idVenta = (int) ($request['id_venta'] ?? 0);

        if ($idVenta <= 0) {
            return [
                'success' => false,
                'msg' => 'ID de venta inválido.',
                'data' => null,
            ];
        }

        // ─────────────────────────────────────────────────────────────
        // 0. LOCK POR VENTA (evita doble facturación concurrente)
        // ─────────────────────────────────────────────────────────────
        $lockKey = "factura_venta_{$idVenta}";
        $lock = Cache::lock($lockKey, 60);

        if (!$lock->get()) {
            return [
                'success' => false,
                'msg' => 'Ya hay una facturación en curso para esta venta. Intente nuevamente en unos segundos.',
                'data' => null,
            ];
        }

        try {
            // ─────────────────────────────────────────────────────────
            // 1. IDEMPOTENCIA: ¿ya se facturó esta venta?
            // ─────────────────────────────────────────────────────────
            $revisionMotor = $this->revisarFacturaEnMotor($idVenta);

            // 1.b Si el motor confirma factura existente, devolverla
            if ($revisionMotor['success'] === true && !empty($revisionMotor['record_factura'])) {
                $resultadoMotor = $revisionMotor['record_factura'];
                $facturaNormalizada = $this->normalizarFacturaDesdeMotor(
                    $resultadoMotor,
                    (float) ($request['monto_pagado'] ?? 0)
                );

                return [
                    'success' => true,
                    'msg' => 'La venta ya estaba facturada (verificado en motor impositivo).',
                    'data' => array_merge($facturaNormalizada, [
                        'ya_existia' => true,
                        'origen' => 'motor',
                    ]),
                    'resultsw' => $revisionMotor,
                ];
            }

            // ─────────────────────────────────────────────────────────
            // 2. VALIDAR QUE LA VENTA ESTÉ TOTALMENTE PAGADA
            // ─────────────────────────────────────────────────────────
            $saldoInfo = $this->ServSaldoPagoVenta(['id_venta' => $idVenta]);
            if (!$saldoInfo) {
                return [
                    'success' => false,
                    'msg' => 'No se encontró la venta para facturar.',
                    'data' => null,
                ];
            }

            $saldoPendiente = round((float) ($saldoInfo['saldo_venta_pagar'] ?? 0), 2);
            $venta_total_parcial = round((float) ($saldoInfo['venta_total_parcial'] ?? 0), 2);
            $venta_monto_pagado = round((float) ($saldoInfo['venta_monto_pagado'] ?? 0), 2);

            if ($venta_total_parcial <= 0) {
                return [
                    'success' => false,
                    'msg' => 'La venta no tiene monto a facturar (total = 0).',
                    'data' => null,
                ];
            }

            if ($saldoPendiente > 0.01) {
                return [
                    'success' => false,
                    'msg' => "La venta tiene saldo pendiente Bs({$saldoPendiente}); no se puede facturar hasta que esté completamente pagada.",
                    'data' => null,
                ];
            }

            if (abs($venta_monto_pagado - $venta_total_parcial) > 0.01) {
                return [
                    'success' => false,
                    'msg' => "El monto pagado Bs({$venta_monto_pagado}) no coincide con el total de la venta Bs({$venta_total_parcial}).",
                    'data' => null,
                ];
            }

            // ─────────────────────────────────────────────────────────
            // 3. CONSULTAR FORMAS DE PAGO Y DETALLE DE LA VENTA
            // ─────────────────────────────────────────────────────────
            $formasPago = DB::connection('pgsql')->select("
                SELECT * FROM vw_sias_serv_forma_pago_venta WHERE id_venta = :id_venta
            ", ['id_venta' => $idVenta]);

            $detalles = DB::connection('pgsql')->select("
                SELECT * FROM vw_sias_serv_venta_detalle WHERE id_venta = :id_venta
            ", ['id_venta' => $idVenta]);

            if (empty($detalles)) {
                return [
                    'success' => false,
                    'msg' => 'No existe detalle de venta para procesar.',
                    'data' => null,
                ];
            }

            // ─────────────────────────────────────────────────────────
            // 4. ARMAR PAYLOAD (cliente, cabecera, detalle, fpago)
            // ─────────────────────────────────────────────────────────
            $payload = $this->armarPayloadFactura($detalles, $formasPago, $request);

            if ($payload === null) {
                return [
                    'success' => false,
                    'msg' => 'No se pudo construir el payload de la factura. Faltan datos críticos (punto de venta, tipo de documento o ID de venta).',
                    'data' => null,
                ];
            }

            // ─────────────────────────────────────────────────────────
            // 5. ENVIAR AL MOTOR IMPOSITIVO EXTERNO
            // ─────────────────────────────────────────────────────────
            $resultado = $this->enviarFacturaMotor($payload);

            Log::channel('bmsc')->info('Factura motor impositivo', [
                'id_venta' => $idVenta,
                'payload' => $payload,
                'resultado' => $resultado,
            ]);

            if (!($resultado['success'] ?? false)) {
                return [
                    'success' => false,
                    'msg' => $resultado['msg'] ?? 'Error al emitir la factura en el motor impositivo.',
                    'data' => null,
                ];
            }

            // ─────────────────────────────────────────────────────────
            // 6. NORMALIZAR RESPUESTA
            // ─────────────────────────────────────────────────────────
            $facturaMotor = $resultado['data'] ?? [];
            $resultadoMotor = $facturaMotor['resultado'] ?? [];

            $code = $facturaMotor['code'] ?? null;
            $msg = $facturaMotor['msg'] ?? '';
            $success = ((string) $code === '0');

            $facturaNormalizada = $this->normalizarFacturaDesdeMotor(
                $resultadoMotor,
                (float) ($request['monto_pagado'] ?? 0)
            );

            // 6.a Validar que si success=true, vengan CUF y nro_factura
            if ($success && (empty($facturaNormalizada['cuf']) || empty($facturaNormalizada['nro_factura']))) {
                Log::channel('bmsc')->error('Factura motor OK pero sin CUF/nro_factura', [
                    'id_venta' => $idVenta,
                    'resultado_motor' => $resultadoMotor,
                ]);

                return [
                    'success' => false,
                    'msg' => 'El motor impositivo respondió OK pero no devolvió CUF/nro_factura válidos.',
                    'data' => array_merge($facturaNormalizada, [
                        'ya_existia' => false,
                        'origen' => 'error_motor_nuevo',
                    ]),
                    'resultsw' => $facturaMotor,
                ];
            }

            if ($success) {
                $this->persistirFacturaLocal($idVenta, $facturaNormalizada);
            }

            return [
                'success' => $success,
                'msg' => (string) 'El facturador Dice: ' . $msg,
                'data' => array_merge($facturaNormalizada, [
                    'ya_existia' => false,
                    'origen' => 'motor_nuevo',
                ]),
                'resultsw' => $facturaMotor,
            ];

        } finally {
            // Liberar lock siempre (incluso si hubo excepción)
            optional($lock)->release();
        }
    }

    /**
     * Persiste la factura en sias_serv_factura como respaldo local.
     * Si falla, solo loguea warning (no bloquea la respuesta al cliente).
     */



    private function armarPayloadFactura(array $detalles, array $formasPago, array $request): ?array
    {
        if (empty($detalles)) {
            return null;
        }
        Log::channel('bmsc')->error('Ingreso de datos para facturacion', [
            'detalles' => $detalles,
            'formasPago' => $formasPago,
            'request' => $request
        ]);

        $primerRegistro = (array) $detalles[0];

        // Helper pequeño para evitar que un '' del request pise el valor de $record
        $pick = static function (string $reqKey, string $recKey, array $req, array $rec): string {
            $val = $req[$reqKey] ?? null;
            if ($val !== null && trim((string) $val) !== '') {
                return trim((string) $val);
            }
            return trim((string) ($rec[$recKey] ?? ''));
        };

        $dirCI = $pick('cliente_nit', 'venta_nit', $request, $primerRegistro);
        $dirRuc = $pick('cliente_nit', 'cliente_nit', $request, $primerRegistro);
        $dirRazonSocial = $pick('cliente_razon_social', 'venta_nit_razon_social', $request, $primerRegistro);
        $dirComplemento = $pick('cliente_complemento', 'venta_nit_complemento', $request, $primerRegistro);

        $cliente = [
            'dirId' => $primerRegistro['cliente_codigo_novus'] ?? '',
            'dirCI' => $dirCI,
            'dirRuc' => $dirRuc,
            'dirRazonSocial' => $dirRazonSocial,
            'dirNombre' => $primerRegistro['cliente_nombre'] ?? '',
            'dirAppPaterno' => $primerRegistro['cliente_primer_apellido'] ?? '',
            'dirAppMaterno' => $primerRegistro['cliente_segundo_apellido'] ?? '',
            'dirFonoUno' => $primerRegistro['cliente_telefono'] ?? '',
            'dirDireccion' => $primerRegistro['cliente_direccion'] ?? '',
            'dirInternet' => $primerRegistro['venta_correo'] ?? '',
            'tdiId' => $primerRegistro['venta_tipo_documento'] ?? '',
            'dirComplemento' => $dirComplemento,
        ];

        $descuentoTotal = 0;
        $detalleItems = [];

        foreach ($detalles as $record) {
            $record = (array) $record;
            $descuentoTotal += (float) ($record['venta_detalle_descuento'] ?? 0);

            $detalleItems[] = [
                'artId' => $record['articulo_codigo_novus'] ?? '',
                'uniid' => config('services.motor_impositivo.unidad', 'Und'),
                'pvdPrecioMoneda' => $record['venta_detalle_precio'] ?? 0,
                'pvdCantidadVendida' => $record['venta_detalle_cantidad'] ?? 0,
                'pvdCantidadEntregada' => $record['venta_detalle_cantidad'] ?? 0,
                'pvdRecargoMoneda' => 0,
                'pvdDescuentoMoneda' => 0,
            ];
        }

        $fechaVenta = $primerRegistro['venta_fecha'] ?? null;
        $timestamp = $fechaVenta ? strtotime((string) $fechaVenta) : false;
        $periodoMes = $timestamp !== false ? date('m', $timestamp) : date('m');

        $cabecera = [
            'pveId' => (string) ($primerRegistro['punto_venta_codigo_externo'] ?? ''),
            'tipoDocumento' => (string) ($primerRegistro['categoria_codigo'] ?? ''),
            'monId' => config('services.motor_impositivo.moneda', 'BOL'),
            'vntRazonSocial' => $dirRazonSocial,
            'vntDescripcion' => $primerRegistro['venta_descripcion'] ?? '',
            'nroAutorizacion' => $primerRegistro['venta_nro_autorizacion'] ?? '',
            'idVentaSias' => $primerRegistro['id_venta'] ?? '',
            'idSucursal' => config('services.motor_impositivo.sucursal', 'cbacen'),
            'vntNroFactura' => '',
            'dosId' => (string) ($primerRegistro['venta_documento_sector_codigo'] ?? ''),
            'facturaMotor' => 'S',
            'facNombreEstudiante' => trim((string) ($primerRegistro['cliente_nombre_completo'] ?? '')),
            'facPeriodoFacturado' => $periodoMes,
            'facDescuentoAdicional' => (string) $descuentoTotal,
        ];

        if (
            $cabecera['pveId'] === ''
            || $cabecera['tipoDocumento'] === ''
            || (string) $cabecera['idVentaSias'] === ''
        ) {
            return null;
        }

        $fpagoItems = [];
        foreach ($formasPago as $recordPago) {
            $recordPago = (array) $recordPago;

            $referencia = ($recordPago['tdp_codigo'] ?? '') === 'CONCTACTE'
                ? ($recordPago['cliente_codigo'] ?? '')
                : ($recordPago['dpo_codigo'] ?? '');

            $fpagoItems[] = [
                'fpaTipo' => $recordPago['tdp_codigo'] ?? '',
                'referencia' => $referencia,
                'fpaMontoMoneda' => $recordPago['forma_pago_monto_pagado'] ?? 0,
                'refDestino' => 'B',
                'refIngreso' => $recordPago['dpo_descripcion'] ?? '',
            ];
        }

        return [
            ['cliente' => $cliente],
            ['cabecera' => $cabecera],
            ['detalle' => $detalleItems],
            ['fpago' => $fpagoItems],
        ];
    }

    private function enviarFacturaMotor(array $payload): array
    {
        $url = config('services.motor_impositivo.url');
        $user = config('services.motor_impositivo.user');
        $pass = config('services.motor_impositivo.password');

        Log::channel('bmsc')->info('Parametros de envio Facturacion', [
            'url' => $url,
            'payload' => $payload,
        ]);

        try {
            $response = Http::withBasicAuth($user, $pass)
                ->acceptJson()
                ->asJson()
                ->timeout(60) // facturación puede ser más lenta que consulta
                ->withOptions(['verify' => (bool) config('services.motor_impositivo.verify_tls', false)])
                ->post($url, $payload);

            $json = $response->json();
            Log::channel('bmsc')->info('Repuesta del servicio de Facturacion', [
                'resultado' => $json,
            ]);

            if (!is_array($json)) {
                return [
                    'success' => false,
                    'msg' => 'El motor impositivo devolvió una respuesta no JSON (HTTP ' . $response->status() . ').',
                    'data' => null,
                ];
            }

            return [
                'success' => (bool) ($json['success'] ?? $response->successful()),
                'msg' => $json['msg'] ?? ($response->successful() ? 'OK' : 'Error del motor impositivo.'),
                'data' => $json['data'] ?? $json['record_factura'] ?? $json,
            ];
        } catch (ConnectionException $e) {
            report($e);
            return [
                'success' => false,
                'msg' => 'No se pudo conectar con el motor impositivo.',
                'data' => null,
            ];
        } catch (\Throwable $e) {
            report($e);
            return [
                'success' => false,
                'msg' => 'Error inesperado al facturar: ' . $e->getMessage(),
                'data' => null,
            ];
        }
    }

    /**
     * Consulta el motor impositivo para verificar si una venta ya fue facturada.
     *
     * Endpoint: GET {base}/api/vntTxnSias?vntIdSias={idVenta}
     *
     * Retorna:
     *   success, title, msg, id_table, record_factura
     */
    private function revisarFacturaEnMotor(int $idVenta): array
    {
        $recordMsg = [
            'success' => false,
            'title' => 'ERROR',
            'msg' => 'Error desconocido',
            'id_table' => $idVenta,
            'record_factura' => []
        ];

        if ($idVenta <= 0) {
            $recordMsg['msg'] = 'ID de venta inválido para revisión de factura.';
            return $recordMsg;
        }

        $endpoint = rtrim((string) config('services.motor_impositivo.url_revision'), '/');
        $user = config('services.motor_impositivo.user');
        $pass = config('services.motor_impositivo.password');

        if ($endpoint === '' || empty($user) || empty($pass)) {
            $recordMsg['msg'] = 'Endpoint o credenciales de revisión del motor impositivo no configuradas.';


            Log::channel('bmsc')->error('Revisión de factura: configuración incompleta', [
                'id_venta' => $idVenta,
                'endpoint' => $endpoint,
            ]);
            return $recordMsg;
        }

        try {
            $response = Http::withBasicAuth($user, $pass)
                ->acceptJson()
                ->timeout(10) // consulta debe ser rápida
                ->retry(2, 500) // reintento seguro (GET idempotente)
                ->withOptions(['verify' => (bool) config('services.motor_impositivo.verify_tls', false)])
                ->get($endpoint, [
                    'vntIdSias' => $idVenta,
                ]);

            $json = $response->json();


            Log::channel('bmsc')->info('Revisión de factura en motor impositivo', [
                'id_venta' => $idVenta,
                'endpoint' => $endpoint,
                'status' => $response->status(),
            ]);

            if (!is_array($json)) {
                $recordMsg['msg'] = 'El motor impositivo devolvió una respuesta no JSON (HTTP ' . $response->status() . ').';

                return $recordMsg;
            }

            $msg = $json['msg'] ?? 'Error desconocido';
            $recordMsg['msg'] = $msg;

            $code = $json['code'] ?? null;
            $state = $json['state'] ?? null;

            if (
                (string) $code !== '0'
                || (string) $state !== 'success'
                || empty($json['resultado'])
            ) {
                // $recordMsg['success'] = true;
                return $recordMsg;
            }

            $dataResultado = $json['resultado'];

            if (!isset($dataResultado['iptFacturaTxn']) || !is_array($dataResultado['iptFacturaTxn'])) {
                return $recordMsg;
            }

            $iptFacturaTxn = $dataResultado['iptFacturaTxn'];
            if (empty($iptFacturaTxn[0])) {
                return $recordMsg;
            }

            $factura = $iptFacturaTxn[0];
            $nroAutorizacion = isset($factura['cuf']) ? trim((string) $factura['cuf']) : '';
            $ordNroFactura = isset($factura['facNumeroFactura']) ? trim((string) $factura['facNumeroFactura']) : '';

            if ($nroAutorizacion === '' || $ordNroFactura === '') {
                return $recordMsg;
            }

            $recordMsg['success'] = true;
            $recordMsg['title'] = 'OK';
            $recordMsg['msg'] = $msg;
            $recordMsg['record_factura'] = $dataResultado;

            return $recordMsg;

        } catch (ConnectionException $e) {
            report($e);
            $recordMsg['msg'] = 'No se pudo conectar con el motor impositivo para revisar la factura.';

            Log::channel('bmsc')->error('Revisión de factura: ConnectionException', [
                'id_venta' => $idVenta,
                'endpoint' => $endpoint,
                'error' => $e->getMessage(),
            ]);
            return $recordMsg;

        } catch (\Throwable $e) {
            report($e);
            $recordMsg['msg'] = 'Error inesperado al revisar factura: ' . $e->getMessage();

            Log::channel('bmsc')->error('Revisión de factura: Throwable', [
                'id_venta' => $idVenta,
                'endpoint' => $endpoint,
                'error' => $e->getMessage(),
            ]);
            return $recordMsg;
        }
    }
    /**
     * Normaliza el bloque "resultado" del motor impositivo (iptFacturaTxn / iptDetTxn)
     * a la estructura estándar de factura que usa setFacturaVenta.
     *
     * Si iptDetTxn viene vacío, usa $montoFallback como monto_total.
     */
    private function normalizarFacturaDesdeMotor(array $resultadoMotor, float $montoFallback = 0.0): array
    {
        $iptFacturaTxn = $resultadoMotor['iptFacturaTxn'][0] ?? [];
        $iptDetTxn = $resultadoMotor['iptDetTxn'] ?? [];

        $montoTotalMotor = 0.0;
        foreach ($iptDetTxn as $item) {
            $montoTotalMotor += (float) ($item['idfSubTotal'] ?? 0);
        }

        $montoTotal = $montoTotalMotor > 0
            ? round($montoTotalMotor, 2)
            : round($montoFallback, 2);

        return [
            'vntIdNovus' => $resultadoMotor['vntIdNovus'] ?? '',
            'vntIdSias' => $resultadoMotor['vntIdSias'] ?? 0,
            'vntEstado' => $resultadoMotor['vntEstado'] ?? '',
            'monto_total' => $montoTotal,
            'nit_cliente' => $iptFacturaTxn['ideNIT'] ?? '',
            'id_tabla' => $iptFacturaTxn['facId'] ?? '',
            'nro_factura' => $iptFacturaTxn['facNumeroFactura'] ?? '',
            'cuf' => $iptFacturaTxn['cuf'] ?? '',
            'cufd' => $iptFacturaTxn['cufd'] ?? '',
            'fecha_emision' => $iptFacturaTxn['facFechaEmision'] ?? '',
            'nit_emison' => $iptFacturaTxn['facNitEmisor'] ?? '',
            'leyenda' => $iptFacturaTxn['facLeyenda'] ?? '',
            'pv' => $iptFacturaTxn['pveId'] ?? 0,
            'razon_social' => $iptFacturaTxn['facNombreRazonSocial'] ?? '',
            'tc' => $iptFacturaTxn['facTipoCambio'] ?? 1,
            'municipio' => $iptFacturaTxn['facMunicipio'] ?? '',
            'monto_gif_card' => $iptFacturaTxn['facMontoGiftCard'] ?? 0,
            'descuento_adicional' => $iptFacturaTxn['facDescuentoAdicional'] ?? 0,
            'descuento_credito_debito' => $iptFacturaTxn['facMontoDescuentoCreditoDebito'] ?? 0,
            'monto_descuento' => $iptFacturaTxn['facMontoDescuento'] ?? 0,
            'codigo_sucursal' => $iptFacturaTxn['sucid'] ?? 0,
            'nombre_sucursal' => $iptFacturaTxn['sucNombre'] ?? '',
            'direccion_sucursal' => $iptFacturaTxn['sucDireccion'] ?? '',
            'telefono_sucursal' => $iptFacturaTxn['sucFono'] ?? '',
            'ipc_codigo' => $iptFacturaTxn['ipcCodigo'] ?? 1,
            'ipc_descripcion' => $iptFacturaTxn['ipcDescripcion'] ?? '',
            'razon_social_emisor' => $iptFacturaTxn['iderazonSocialEmisor'] ?? '',
            'leyenda_fuera_linea' => $iptFacturaTxn['ideLeyendaFueraDeLinea'] ?? '',
            'nombre_punto_venta' => $iptFacturaTxn['pveNombre'] ?? '',
            'qr_link' => $iptFacturaTxn['Qr'] ?? '',
            'estado_impuesto' => $iptFacturaTxn['facEstadoImpuesto'] ?? '',
            'nombre_cliente' => $iptFacturaTxn['facNombreEstudiante'] ?? '',
            'periodo_factura' => $iptFacturaTxn['facPeriodoFacturado'] ?? '',
            'data_factura' => $resultadoMotor,
        ];
    }
    private function persistirFacturaLocal(int $idVenta, array $facturaNormalizada): void
    {
        try {
            $cuf = (string) ($facturaNormalizada['cuf'] ?? '');
            $nroFactura = (string) ($facturaNormalizada['nro_factura'] ?? '');
            $cufd = (string) ($facturaNormalizada['cufd'] ?? '');
            $nit = (string) ($facturaNormalizada['nit_cliente'] ?? '');
            $razon = (string) ($facturaNormalizada['razon_social'] ?? '');

            if ($idVenta <= 0 || $cuf === '' || $nroFactura === '') {
                Log::channel('bmsc')->warning('persistirFacturaLocal: datos incompletos', [
                    'id_venta' => $idVenta,
                    'cuf' => $cuf,
                    'nro_fact' => $nroFactura,
                ]);
                return;
            }

            // Normalizar fecha (el motor puede devolver formatos variables)
            $fechaRaw = $facturaNormalizada['fecha_emision'] ?? null;
            try {
                $fecha = $fechaRaw
                    ? \Carbon\Carbon::parse($fechaRaw)->format('Y-m-d H:i:s')
                    : now()->format('Y-m-d H:i:s');
            } catch (\Throwable $e) {
                $fecha = now()->format('Y-m-d H:i:s');
            }

            // Leer contexto real de la venta (usuario/cliente/sucursal)
            /* $venta = DB::connection('pgsql')->selectOne("
             SELECT id_cliente, id_sucursal, id_usuario
             FROM sias_serv_venta
             WHERE id_venta = :id_venta
             LIMIT 1
         ", ['id_venta' => $idVenta]);

             if (!$venta) {
                 Log::channel('bmsc')->warning('persistirFacturaLocal: venta no existe', [
                     'id_venta' => $idVenta,
                 ]);
                 return;
             }*/

            DB::connection('pgsql')->transaction(function () use ($idVenta, $fecha, $nit, $razon, $cuf, $nroFactura, $cufd) {
                $resultado = DB::connection('pgsql')->select("
                SELECT * FROM sp_sias_serv_venta_crud(
                    'COMMIT_VENTA_FACTURA_COGNOS'
                    , pari_id_venta               := :id_venta
                    , pari_venta_fecha            := :fecha
                    , pari_id_usuario             := :id_usuario
                    , pari_id_cliente             := :id_cliente
                    , pari_id_sucursal            := :id_sucursal
                    , pari_venta_nit              := :venta_nit
                    , pari_venta_nit_razon_social := :razon_social
                    , pari_nro_autorizacion       := :nro_autorizacion
                    , pari_llave_dosificacion     := :llave_dosificacion
                    , pari_venta_numero_factura   := :nro_factura
                    , pari_venta_externo_codigo   := :externo_codigo
                    , pari_venta_origen_nombre    := :origen_nombre
                    , pari_venta_externo_nombre   := :externo_nombre
                    , pari_venta_cuf              := :cuf
                    , pari_venta_cufd             := :cufd
                    , pari_codigo_control         := :codigo_control
                    , pari_venta_origen_referencia:= :origen_referencia
                )
            ", [
                    'id_venta' => $idVenta,
                    'fecha' => $fecha,
                    'id_usuario' => 1,
                    'id_cliente' => 1,
                    'id_sucursal' => 1,
                    'venta_nit' => $nit,
                    'razon_social' => $razon,
                    'nro_autorizacion' => $cuf,
                    'llave_dosificacion' => '',
                    'nro_factura' => $nroFactura,
                    'externo_codigo' => '',
                    'origen_nombre' => '',
                    'externo_nombre' => '',
                    'cuf' => $cuf,
                    'cufd' => $cufd,
                    'codigo_control' => '',
                    'origen_referencia' => '',
                ]);

                $record = $resultado[0] ?? null;
                if ($record && ($record->success ?? '') === 'f') {
                    throw new \RuntimeException(
                        'SP COMMIT_VENTA_FACTURA_COGNOS falló: ' . ($record->msg ?? 'sin msg')
                    );
                }
            });

        } catch (\Throwable $e) {
            Log::channel('bmsc')->error('persistirFacturaLocal falló', [
                'id_venta' => $idVenta,
                'error' => $e->getMessage(),
            ]);
        }
    }
}