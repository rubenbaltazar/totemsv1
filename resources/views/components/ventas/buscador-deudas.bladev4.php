<?php

use Livewire\Component;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

new class extends Component {
    // --- Propiedades de Búsqueda ---
    public string $tipo = 'codigo';
    public string $criterio = '';
    public array $resultados = [];
    public int $totalDeudas = 0;
    public float $total = 0;
    public bool $buscado = false;
    public ?string $mensaje = null;

    // --- Propiedades del Modal y Generación de QR ---
    public bool $modalQrAbierto = false;
    public ?array $ventaSeleccionada = null;
    public ?string $qrImagen = null;
    public ?string $qrId = null;
    public ?string $alias = null;
    public ?string $identificador = null;
    public ?string $qrMensaje = null;
    public ?float $qrMontoPagado = null;
    public ?string $errorQr = null;

    // --- Propiedades de Verificación de Pago ---
    public bool $esperandoPago = false;
    public bool $pagoConfirmado = false;
    public int $intentosVerificacion = 0;
    public int $maxIntentos = 5;
    public int $reanudaciones = 0;
    public int $maxReanudaciones = 10;

    // --- Propiedades de Facturación e Impresión ---
    public bool $facturando = false;
    public ?array $datosFactura = null;
    public ?string $errorFactura = null;
    public ?string $cliente = null;

    // --- Datos Fiscales Editables (modal de pago confirmado) ---
    public ?string $clienteNit = null;
    public ?string $clienteRazonSocial = null;
    public ?string $clienteNitComplemento = null;
    public bool $editandoDatosFiscales = false;

    private const ID_USUARIO_DEFAULT = 1;

    private function getApiUrl(string $endpoint): string
    {
        return rtrim(config('services.api.url'), '/') . '/' . ltrim($endpoint, '/');
    }

    private function getApiToken(): string
    {
        return config('services.api.token') ?? '';
    }

    public function buscarDeuda(): void
    {
        $this->criterio = trim($this->criterio);
        $this->validate(
            [
                'tipo' => 'required|in:codigo,ci,apellido',
                'criterio' => 'required|string|min:1',
            ],
            [
                'criterio.required' => 'Debe ingresar un valor para buscar.',
                'criterio.min' => 'Ingrese al menos 1 carácter.',
            ]
        );

        $this->buscado = true;
        $this->mensaje = null;
        $this->resultados = [];
        $this->totalDeudas = 0;
        $this->total = 0;

        try {
            $response = Http::withToken($this->getApiToken())
                ->acceptJson()
                ->timeout(15)
                ->get($this->getApiUrl('/ventas/deudas'), [
                    'tipo' => $this->tipo,
                    'criterio' => $this->criterio,
                ]);

            if ($response->failed()) {
                $this->mensaje = 'Error del servidor (HTTP ' . $response->status() . '): '
                    . ($response->json('msg') ?? $response->json('message') ?? 'No se pudo consultar.');
                return;
            }

            $this->resultados = $response->json('data') ?? [];

            $this->total = 0;
            $this->totalDeudas = 0;

            foreach ($this->resultados as $r) {
                $et = strtoupper((string) ($r['et'] ?? ''));

                // Solo contar/sumar si et es  R
                if (in_array($et, ['R'], true)) {
                    $this->totalDeudas++;
                    $this->total += (float) ($r['saldo_venta_pagar'] ?? 0);
                }
            }
            if (empty($this->resultados)) {
                $this->mensaje = "No se encontraron deudas pendientes para \"{$this->criterio}\".";
            }
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            $this->mensaje = 'No se pudo conectar con el servidor. Verifique su conexión.';
        } catch (\Throwable $e) {
            $this->mensaje = 'Error inesperado: ' . $e->getMessage();
        }
    }

    public function mostrarQrPago(int|string $idVenta, string $aliasqr = 'A'): void
    {
        $this->resetErrorQr();
        if ($this->criterio !== '') {
            $this->buscarDeuda();
        }

        $this->ventaSeleccionada = collect($this->resultados)
            ->firstWhere('id_venta', (int) $idVenta);

        if (!$this->ventaSeleccionada && $this->criterio !== '') {
            $this->buscarDeuda();
            $this->ventaSeleccionada = collect($this->resultados)
                ->firstWhere('id_venta', (int) $idVenta);
        }

        if (!$this->ventaSeleccionada) {
            $this->errorQr = 'No se encontró la información de la venta seleccionada.';
            $this->modalQrAbierto = true;
            return;
        }
        $this->cliente = $this->ventaSeleccionada['cliente_nombre_completo'];
        $this->cargarDatosFiscalesDesdeVenta();

        $et = $this->ventaSeleccionada['et'] ?? '';
        $saldoPagar = (float) ($this->ventaSeleccionada['saldo_venta_pagar'] ?? 0);

        // Si ya está pagada y sin saldo, facturar directo
        if ($et === 'P' && $saldoPagar <= 0) {
            $this->abrirFacturacionDirecta($idVenta);
            return;
        }

        // Si está facturada, no generar QR; redirigir a reimpresión
        if ($et === 'A') {
            $this->reimprimirFactura($idVenta);
            return;
        }

        // Si es anulada, rechazar
        if ($et === 'X') {
            $this->errorQr = 'Esta venta está anulada y no puede pagarse ni facturarse.';
            $this->modalQrAbierto = true;
            return;
        }
        $id_usuario = self::ID_USUARIO_DEFAULT;
        $id_venta = $this->ventaSeleccionada['id_venta'];

        try {
            $response = Http::withToken($this->getApiToken())
                ->acceptJson()
                ->timeout(20)
                ->get($this->getApiUrl('/ventas/qr/bmsc'), [
                    'id_usuario' => $id_usuario,
                    'id_venta' => $id_venta,
                    'monto' => $saldoPagar,
                ]);
            $resultadoJson = $response->json();

            Log::channel('bmsc')->info('Respuesta QR BMSC Blade', [
                'status' => $response->status(),
                'ok' => $response->successful(),
                'body' => $response->json(),
            ]);

            if ($response->failed()) {
                throw new \RuntimeException(
                    $response->json('msg') ?? 'Error al solicitar el QR (HTTP ' . $response->status() . ')'
                );
            }
            if (!is_array($response->json('data'))) {
                throw new \RuntimeException('El servicio bancario no devolvió una estructura válida en data.');
            }
            $qr_datos = $this->extraerDatosQr($resultadoJson);
            if (!$qr_datos['imagen_url']) {
                throw new \RuntimeException(
                    'QR (msg3): ' . ($qr_datos['msg'] ?? 'El servicio no devolvió una imagen QR válida.')
                );
            }

            $this->qrImagen = $qr_datos['imagen_url'];
            $this->qrId = $qr_datos['qrId'];
            $this->alias = $qr_datos['alias'];
            $this->identificador = $qr_datos['identificador'];

            $this->qrMensaje = $qr_datos['msg'];
            $this->qrMontoPagado = (float) ($qr_datos['monto'] ?? $saldoPagar);// monto del qr pagado en el momento.

            $this->esperandoPago = true;
            $this->intentosVerificacion = 0;
            $this->reanudaciones = 0;
            //pagoConfirmado

        } catch (\Throwable $e) {
            $this->errorQr = 'No se pudo generar el QR: ' . $e->getMessage();
        }

        $this->modalQrAbierto = true;
    }

    private function extraerDatosQr(array $respuesta): array
    {
        $data = $respuesta['data'] ?? $respuesta ?? [];

        if (isset($data['data']) && is_array($data['data'])) {
            $data = $data['data'];
        }

        $mensaje = ($respuesta['msg'] ?? null);
        $dominio = $data['dominio'] ?? null;
        $ruta = $data['qrImageFisicaUbicacion'] ?? null;
        $nombre = $data['qrImageFisica'] ?? null;
        $qrId = $data['qrId'] ?? null;
        $alias = $data['alias'] ?? null;
        $identificador = $data['identificador'] ?? null;
        $monto = $data['monto'] ?? null;

        $imagenUrl = null;
        if ($dominio && $ruta) {
            $base = preg_match('#^https?://#i', $dominio) ? $dominio : 'https://' . $dominio;
            $imagenUrl = rtrim($base, '/') . '/' . ltrim($ruta, '/');
        } elseif ($dominio && $nombre) {
            $base = preg_match('#^https?://#i', $dominio) ? $dominio : 'https://' . $dominio;
            $imagenUrl = rtrim($base, '/') . '/erp/qrbancos/bmsc/' . ltrim($nombre, '/');
        }

        return [
            'imagen_url' => $imagenUrl,
            'qrId' => $qrId ?: 0,
            'alias' => $alias ?: 0,
            'identificador' => $identificador ?: 0,
            'monto' => $monto,
            'msg' => $mensaje,
        ];
    }

    public function verificarPago(): void
    {
        if (!$this->esperandoPago || !$this->qrId) {
            return;
        }

        $this->intentosVerificacion++;

        if ($this->intentosVerificacion > $this->maxIntentos) {
            $this->esperandoPago = false;
            return;
        }

        try {
            // Parametros verificacion estado
            Log::channel('bmsc')->info('Parametros Verificacion Estado', [
                'qrId' => $this->qrId,
                'id_venta' => $this->identificador
            ]);

            $response = Http::withToken($this->getApiToken())
                ->acceptJson()
                ->timeout(10)
                ->get($this->getApiUrl('/ventas/qr/estadoerp'), [
                    'qrId' => $this->qrId,
                    'id_venta' => $this->identificador,
                ]);

            Log::channel('bmsc')->info('log verificarPago respuesta Servicio', [
                'response' => $response->json(),
            ]);

            if ($response->successful()) {
                $record_pagado = $response->json('data') ?? [];
                if (!is_array($record_pagado)) {
                    return;
                }
                $estadoReal = strtoupper(trim($record_pagado['venta_qr_estado'] ?? ''));

                if ($estadoReal === 'PAGADO') {
                    $this->esperandoPago = false;
                    $this->pagoConfirmado = true;
                    $this->dispatch('pago-confirmado', idVenta: $this->ventaSeleccionada['id_venta'] ?? null);
                }
            }
        } catch (\Throwable $e) {
            // Silencioso
        }
    }


    public function reanudarVerificacion(): void
    {
        if (!$this->qrId) {
            return;
        }
        if ($this->reanudaciones >= $this->maxReanudaciones) {
            $this->esperandoPago = false;
            $this->errorQr = 'El QR podría haber expirado tras varios intentos. Cierre este modal y genere un nuevo QR.';
            return;
        }

        $this->reanudaciones++;
        $this->errorQr = null;
        $this->esperandoPago = true;
        $this->intentosVerificacion = 0;

        Log::channel('bmsc')->info('log reanudacion', [
            'reanudaciones' => $this->reanudaciones,
            'esperandoPago' => $this->esperandoPago,
            'intentosVerificacion' => $this->intentosVerificacion,
        ]);

        $this->verificarPago();
    }

    public function facturarEImprimir(bool $esReimpresion = false): void
    {
        if (!$this->ventaSeleccionada || $this->facturando) {
            return;
        }

        if (!$this->pagoConfirmado) {
            $this->errorFactura = 'No se puede facturar: el pago aún no ha sido confirmado.';
            return;
        }

        if ($this->datosFactura) {
            $this->dispatch('imprimir-factura', factura: $this->datosFactura);
            return;
        }

        // Normaliza complemento antes de validar (por si el cliente escribió y no perdió foco)
        if ($this->clienteNitComplemento !== null) {
            $v = trim((string) $this->clienteNitComplemento);
            $this->clienteNitComplemento = $v === '' ? null : strtoupper($v);
        }

        // Validar datos fiscales SOLO cuando es una emisión nueva.
        // En reimpresión la factura ya existe y no se deben tocar los datos.
        if (!$esReimpresion) {
            $this->validate($this->rulesFiscales(), $this->messagesFiscales());
        }

        $this->facturando = true;
        $this->errorFactura = null;

        try {
            // Datos fiscales: en emisión nueva salen de las props del modal
            // (editables por el cliente). En reimpresión caen al dato original
            // de la venta para no romper si el NIT original no cumple la regex.
            if ($esReimpresion) {
                $nitParaFactura = (string) ($this->ventaSeleccionada['venta_nit'] ?? '0');
                $razonParaFactura = (string) ($this->ventaSeleccionada['venta_nit_razon_social'] ?? 'SIN NOMBRE');
                $complParaFactura = $this->ventaSeleccionada['venta_nit_complemento'] ?? null;
            } else {
                $nitParaFactura = (string) $this->clienteNit;
                $razonParaFactura = (string) $this->clienteRazonSocial;
                $complParaFactura = $this->clienteNitComplemento;
            }

            $payloadFactura = [
                'id_venta' => (int) $this->ventaSeleccionada['id_venta'],
                'cliente_nit' => $nitParaFactura !== '' ? $nitParaFactura : '0',
                'cliente_razon_social' => $razonParaFactura !== '' ? $razonParaFactura : 'SIN NOMBRE',
                'cliente_complemento' => $complParaFactura, //  VERIFICAR: nombre del key con tu backend (null si vacío)
                'id_usuario' => self::ID_USUARIO_DEFAULT,
            ];

            $response = Http::withToken($this->getApiToken())
                ->acceptJson()
                ->asJson()
                ->timeout(25)
                ->post($this->getApiUrl('/ventas/cognos/facturar'), $payloadFactura);

            if ($response->failed()) {
                throw new \RuntimeException(
                    $response->json('msg')
                    ?? $response->json('message')
                    ?? 'Error al emitir la factura (HTTP ' . $response->status() . ')'
                );
            }

            $json = $response->json();
            $success = (bool) ($json['success'] ?? false);
            $factura = $json['data'] ?? null;

            if (!$success) {
                throw new \RuntimeException(
                    $json['msg'] ?? 'El servicio de facturación reportó un error.'
                );
            }

            if (!is_array($factura)) {
                throw new \RuntimeException('El servicio de facturación no devolvió datos válidos.');
            }

            $origen = (string) ($factura['origen'] ?? '');
            $yaExistia = (bool) ($factura['ya_existia'] ?? false);

            if ($origen === 'error_motor_nuevo') {
                throw new \RuntimeException(
                    $json['msg'] ?? 'El motor impositivo reportó un error al emitir la factura.'
                );
            }

            $cuf = (string) ($factura['cuf'] ?? '');
            $nroFactura = (string) ($factura['nro_factura'] ?? '');
            if ($cuf === '' || $nroFactura === '') {
                throw new \RuntimeException('La factura no tiene CUF o número de factura válidos.');
            }

            $this->datosFactura = $factura;

            if ($yaExistia || $origen === 'motor') {
                $this->dispatch('notify', [
                    'type' => 'info',
                    'msg' => 'La venta ya estaba facturada. Se reimprimirá la factura existente.',
                ]);
            } elseif ($origen === 'motor_nuevo') {
                $this->dispatch('notify', [
                    'type' => 'success',
                    'msg' => 'Factura emitida correctamente.',
                ]);
            }

            $this->dispatch('imprimir-factura', factura: $this->datosFactura);

        } catch (\Illuminate\Validation\ValidationException $e) {
            // La validación fiscal falló: NO es un error de facturación,
            // es un error de formulario. Dejamos que Livewire lo muestre en los @error.
            throw $e;
        } catch (\Throwable $e) {
            $this->errorFactura = 'Pago recibido, pero hubo un problema al facturar: ' . $e->getMessage();
            Log::channel('bmsc')->error('facturarEImprimir falló', [
                'id_venta' => $this->ventaSeleccionada['id_venta'] ?? null,
                'error' => $e->getMessage(),
            ]);
        } finally {
            $this->facturando = false;
        }
    }

    public function abrirFacturacionDirecta(int|string $id_venta): void
    {
        $this->resetErrorQr();

        $this->ventaSeleccionada = collect($this->resultados)
            ->firstWhere('id_venta', (int) $id_venta);

        if (!$this->ventaSeleccionada) {
            $this->errorQr = 'No se encontró la información de la venta seleccionada.';
            $this->modalQrAbierto = true;
            return;
        }

        $et = $this->ventaSeleccionada['et'] ?? '';
        $saldoPagar = (float) ($this->ventaSeleccionada['saldo_venta_pagar'] ?? 0);

        // Solo se factura directo si ya está pagada (P) y sin saldo pendiente
        if ($et !== 'P') {
            $this->errorQr = "Esta venta no está marcada como pagada (estado: {$et}). No se puede facturar directamente.";
            $this->modalQrAbierto = true;
            return;
        }
        $this->qrMontoPagado = $this->ventaSeleccionada['total_pago_recibido'];// monto del qr pagado en el momento.


        $this->cliente = $this->ventaSeleccionada['cliente_nombre_completo'] ?? null;
        $this->cargarDatosFiscalesDesdeVenta();
        $this->datosFactura = null;
        $this->pagoConfirmado = true;
        $this->modalQrAbierto = true;
    }

    public function reimprimirFactura($idVenta): void
    {
        $idVenta = (int) $idVenta;
        if ($idVenta <= 0) {
            $this->dispatch('notify', ['type' => 'error', 'msg' => 'ID de venta inválido.']);
            return;
        }

        $venta = collect($this->resultados)->firstWhere('id_venta', $idVenta);
        if (!$venta) {
            $this->dispatch('notify', ['type' => 'error', 'msg' => 'No se encontró la venta en los resultados.']);
            return;
        }

        $this->resetErrorQr();
        $this->ventaSeleccionada = $venta;
        $this->cliente = $venta['cliente_nombre_completo'] ?? null;
        $this->cargarDatosFiscalesDesdeVenta();
        $this->pagoConfirmado = true;
        $this->qrMontoPagado = (float) ($venta['venta_total_parcial'] ?? 0);


        // Resetea datos de factura previos para evitar reimpresión cruzada
        $this->datosFactura = null;

        $this->facturarEImprimir(true);
    }

    #[On('cerrar-modal-factura')]
    public function cerrarModalFactura(): void
    {
        $this->datosFactura = null;
        $this->errorFactura = null;
        // cerramos el modal QR y volvemos a la pantalla inicial (tótem).
        if ($this->pagoConfirmado && $this->modalQrAbierto) {
            $this->volverAlInicio();
        }
    }
    private function volverAlInicio(): void
    {
        $this->modalQrAbierto = false;
        $this->ventaSeleccionada = null;
        $this->resetErrorQr();

        // Limpia búsqueda y resultados para el siguiente cliente
        $this->reset(['criterio', 'resultados', 'total', 'totalDeudas', 'buscado', 'mensaje']);
        $this->tipo = 'codigo';
    }

    // --- Datos Fiscales: hidratación, validación y acciones ---

    /**
     * Hidrata las props de datos fiscales desde la venta seleccionada.
     * Se llama en cada punto donde se abre el modal con una venta.
     */
    private function cargarDatosFiscalesDesdeVenta(): void
    {
        $v = $this->ventaSeleccionada ?? [];

        $this->clienteNit = (string) ($v['venta_nit'] ?? '');
        $this->clienteRazonSocial = (string) ($v['venta_nit_razon_social'] ?? '');
        $this->clienteNitComplemento = (string) ($v['venta_nit_complemento'] ?? '');

        $this->editandoDatosFiscales = false;
    }

    /**
     * Reglas de validación para los datos fiscales.
     * El complemento es opcional; si se ingresa, debe ser exactamente 3 alfanuméricos.
     */
    private function rulesFiscales(): array
    {
        return [
            'clienteNit' => ['required', 'string', 'regex:/^\d{5,15}$/'],
            'clienteRazonSocial' => ['required', 'string', 'max:150'],
            'clienteNitComplemento' => ['nullable', 'string', 'size:3', 'regex:/^[A-Za-z0-9]{3}$/'],
        ];
    }

    private function messagesFiscales(): array
    {
        return [
            'clienteNit.required' => 'El NIT es obligatorio para facturar.',
            'clienteNit.regex' => 'El NIT debe contener solo dígitos (5 a 15).',
            'clienteRazonSocial.required' => 'La razón social es obligatoria.',
            'clienteRazonSocial.max' => 'La razón social no puede superar los 150 caracteres.',
            'clienteNitComplemento.size' => 'El complemento debe tener exactamente 3 caracteres.',
            'clienteNitComplemento.regex' => 'El complemento solo admite letras y números.',
        ];
    }

    /**
     * Normaliza el complemento en cada cambio: mayúsculas y trim.
     * Si queda vacío, se guarda como null.
     */
    public function updatedClienteNitComplemento($value): void
    {
        $v = trim((string) $value);
        $this->clienteNitComplemento = $v === '' ? null : strtoupper($v);
    }

    /**
     * Toggle: muestra u oculta los inputs de edición fiscal.
     * No guarda nada; los datos se consumen directo en facturarEImprimir().
     */
    public function editarDatosFiscales(): void
    {
        $this->editandoDatosFiscales = !$this->editandoDatosFiscales;
        $this->resetValidation(['clienteNit', 'clienteRazonSocial', 'clienteNitComplemento']);
    }

    private function resetErrorQr(): void
    {
        $this->errorQr = null;
        $this->qrImagen = null;
        $this->qrId = null;
        $this->qrMensaje = null;
        $this->qrMontoPagado = null;
        $this->esperandoPago = false;
        $this->pagoConfirmado = false;
        $this->intentosVerificacion = 0;
        $this->reanudaciones = 0;
        $this->facturando = false;
        $this->datosFactura = null;
        $this->errorFactura = null;
        $this->cliente = null;
        $this->alias = null;
        $this->identificador = null;

        // Datos fiscales editables
        $this->clienteNit = null;
        $this->clienteRazonSocial = null;
        $this->clienteNitComplemento = null;
        $this->editandoDatosFiscales = false;
    }

    public function cerrarModalQr(): void
    {
        $debeRefrescar = $this->pagoConfirmado && $this->criterio !== '';

        $this->modalQrAbierto = false;
        $this->ventaSeleccionada = null;
        $this->resetErrorQr();

        if ($debeRefrescar) {
            $this->buscarDeuda();
        }
    }

    public function limpiar(): void
    {

        $this->reset(['criterio', 'resultados', 'total', 'totalDeudas', 'buscado', 'mensaje']);
        $this->cerrarModalQr();
        $this->tipo = 'codigo';
         $this->volverAlInicio();
    }
};
?>

<div class="min-h-screen bg-slate-100 flex flex-col font-sans">

    {{-- CABECERA CORPORATIVA CBA --}}
    <header class="bg-white shadow-sm border-b-4 border-[#1a3673] py-4 px-8 flex items-center gap-6">
        <x-branding.logo :show-text="true" />
    </header>

    <main class="flex-1 max-w-7xl mx-auto w-full px-4 sm:px-6 lg:px-8 py-8">

        {{-- 1. BUSCADOR TÓTEM --}}
        <div class="bg-white rounded-3xl shadow-xl border border-slate-200 p-8 sm:p-10 mb-8">
            <div class="mb-8">
                <h2 class="text-4xl font-extrabold text-slate-900 tracking-tight">Consulta y Pago de Deudas</h2>
                <p class="text-xl text-slate-500 mt-2">Ingrese su código, CI/NIT o apellido para ver sus pagos
                    pendientes.</p>
            </div>

            <form wire:submit="buscarDeuda" class="grid grid-cols-1 md:grid-cols-12 gap-4">
                <div class="md:col-span-3">
                    <select wire:model="tipo"
                        class="w-full h-20 border-2 border-slate-300 rounded-2xl px-5 text-xl font-bold text-slate-700 bg-slate-50 focus:border-[#1a3673] focus:ring-4 focus:ring-blue-100 transition-all cursor-pointer">
                        <option value="codigo">Código Cliente</option>
                        <option value="ci">CI</option>
                        <option value="apellido">Apellido Paterno</option>
                    </select>
                </div>

                <div class="md:col-span-6">
                    <input type="text" wire:model="criterio" placeholder="Ej: 144920" autofocus
                        class="w-full h-20 border-2 border-slate-300 rounded-2xl px-6 text-2xl font-black text-slate-800 placeholder-slate-400 focus:border-[#1a3673] focus:ring-4 focus:ring-blue-100 transition-all">
                    @error('criterio')
                        <p class="text-base text-[#cc2027] mt-2 font-bold ml-2">{{ $message }}</p>
                    @enderror
                </div>

                <div class="md:col-span-3 flex gap-3">
                    <button type="submit"
                        class="flex-1 h-20 bg-[#1a3673] hover:bg-[#122650] text-white text-2xl font-black rounded-2xl transition-all shadow-lg shadow-blue-900/30 disabled:opacity-60 cursor-pointer flex items-center justify-center gap-3"
                        wire:loading.attr="disabled" wire:target="buscarDeuda">
                        <svg wire:loading.remove wire:target="buscarDeuda" class="w-8 h-8" fill="none"
                            stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="3"
                                d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path>
                        </svg>
                        <svg wire:loading wire:target="buscarDeuda" class="animate-spin w-8 h-8" fill="none"
                            viewBox="0 0 24 24">
                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4">
                            </circle>
                            <path class="opacity-75" fill="currentColor"
                                d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z">
                            </path>
                        </svg>
                        <span wire:loading.remove wire:target="buscarDeuda">Buscar</span>
                        <span wire:loading wire:target="buscarDeuda">...</span>
                    </button>

                    <button type="button" wire:click="limpiar" title="Limpiar" wire:loading.attr="disabled"
                        wire:target="buscarDeuda,limpiar"
                        class="bg-slate-200 hover:bg-slate-300 text-slate-600 h-20 w-20 rounded-2xl transition-all cursor-pointer flex items-center justify-center disabled:opacity-60">
                        <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5"
                                d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16">
                            </path>
                        </svg>
                    </button>
                </div>
            </form>
        </div>

        {{-- cuando existe mensaje se activa--}}
        @if($mensaje)
            <div class="bg-white rounded-3xl shadow-lg border border-slate-200 p-12 text-center">
                <p class="text-2xl text-slate-500 font-bold">{{ $mensaje }}</p>
            </div>
        @endif

        {{-- 2. RESULTADOS --}}
        @if($buscado && count($resultados) > 0)

            {{-- Banner Resumen Superior --}}
            <div
                class="bg-[#1a3673] text-white rounded-3xl p-6 sm:px-10 mb-8 shadow-xl flex flex-col sm:flex-row sm:justify-between sm:items-center gap-6">
                <div>
                    <span class="text-sm uppercase tracking-widest text-blue-200 font-bold block">Resumen de deudas</span>
                    <span class="text-2xl font-medium text-white mt-1 block">
                        Se encontraron <strong class="text-white text-4xl">{{ $totalDeudas  }}</strong> deuda(s)
                    </span>
                </div>
                <div class="sm:text-right bg-white p-5 rounded-2xl shadow-inner">
                    <span class="text-sm uppercase tracking-widest text-slate-500 font-bold block">Total a Pagar</span>
                    <span class="text-5xl font-black text-[#cc2027] mt-1">
                        Bs. {{ number_format($total, 2, ',', '.') }}
                    </span>
                </div>
            </div>

            {{-- Grid de Tarjetas --}}
            <div class="grid grid-cols-1 xl:grid-cols-2 gap-8">
                @foreach($resultados as $row)
                    @php                        
                                                                                                                                                                                                                        $venta_total_parcial = (float) ($row['venta_total_parcial'] ?? 0);
                        $et = $row['et'] ?? '';
                        $estado = match (true) {
                            $et === 'X' => 'anulado',
                            $et === 'A' => 'facturado',
                            $et === 'P' => 'pagado',
                            $et === 'R' => 'deuda',
                            default => 'pendiente',
                        };
                        $esPagado = $estado === 'pagado';
                        $esFacturado = $estado === 'facturado';
                        $esAnulado = $estado === 'anulado';
                        $esDeuda = $estado === 'deuda';


                    @endphp

                    <div wire:key="deuda-card-{{ $row['id_venta'] }}"
                        class="bg-white border-2 border-slate-200 rounded-3xl shadow-sm hover:shadow-xl transition-all duration-200 flex flex-col justify-between overflow-hidden">

                        <div>
                            {{-- Cabecera --}}
                            <div
                                class="px-8 py-5 border-b-2 flex justify-between items-center
                                                                                                                                                                                                    @if($esAnulado) bg-slate-200 border-slate-300
                                                                                                                                                                                                    @elseif($esFacturado) bg-emerald-100 border-emerald-300
                                                                                                                                                                                                    @elseif($esPagado) bg-orange-100 border-orange-300
                                                                                                                                                                                                    @else bg-slate-50 border-slate-200
                                                                                                                                                                                                    @endif">

                                <span
                                    class="inline-flex items-center px-5 py-2 rounded-xl text-xl font-black font-mono tracking-wider
                                                                                                                                                                                                        @if($esAnulado) bg-slate-300 text-slate-600 line-through
                                                                                                                                                                                                        @elseif($esFacturado) bg-emerald-200 text-emerald-800
                                                                                                                                                                                                        @elseif($esPagado) bg-orange-200 text-orange-800
                                                                                                                                                                                                        @else bg-blue-100 text-[#1a3673]
                                                                                                                                                                                                        @endif">
                                    VENTA ID:{{ $row['id_venta'] }} — {{ strtoupper($estado) }}
                                </span>

                                <div
                                    class="flex items-center gap-2 text-lg font-bold
                                                                                                                                                                                                        @if($esAnulado) text-slate-500
                                                                                                                                                                                                        @elseif($esFacturado) text-emerald-700
                                                                                                                                                                                                        @elseif($esPagado) text-orange-700
                                                                                                                                                                                                        @else text-slate-500
                                                                                                                                                                                                        @endif">
                                    <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6" fill="none" viewBox="0 0 24 24"
                                        stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5"
                                            d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z" />
                                    </svg>
                                    <span>
                                        @if($esAnulado)
                                            ANULADO
                                        @elseif($esFacturado)
                                            FACTURADO
                                        @elseif($esPagado)
                                            PAGADO — PENDIENTE FACTURA
                                        @else
                                            {{ isset($row['venta_fecha']) ? \Illuminate\Support\Carbon::parse($row['venta_fecha'])->format('d/m/Y') : '-' }}
                                        @endif
                                    </span>
                                </div>
                            </div>

                            {{-- Cuerpo --}}
                            <div class="p-8 space-y-6">
                                <div>
                                    <span class="text-xs font-bold uppercase tracking-wider text-slate-400 block">
                                        Cliente
                                    </span>
                                    <h3 class="text-xl font-black text-slate-900 mt-1">
                                        {{ $row['cliente_nombre_completo'] ?: 'Sin nombre registrado' }}
                                    </h3>
                                    <div class="text-sm text-slate-600 mt-1 font-medium space-y-0.5">
                                        <p>
                                            CI / NIT:
                                            <span class="font-mono font-bold text-slate-800">
                                                {{ $row['venta_nit'] ?: '-' }}{{ !empty($row['venta_nit_complemento']) ? '-' . $row['venta_nit_complemento'] : '' }}
                                            </span>
                                        </p>
                                        <p>
                                            Razón Social:
                                            <span class="font-bold text-slate-800">
                                                {{ $row['venta_nit_razon_social'] ?: '-' }}
                                            </span>
                                        </p>
                                    </div>
                                </div>

                                <div class="bg-blue-50 border border-blue-100 border-l-8 border-l-[#1a3673] rounded-2xl p-5">
                                    <span class="text-sm font-bold uppercase tracking-wider text-[#1a3673] block mb-1">Concepto
                                        de Venta</span>
                                    <p class="text-sm font-bold text-slate-800 leading-snug">
                                        {{ trim(($row['venta_descripcion'] ?? '') . ' ' . ($row['articulos_venta'] ?? '')) ?: 'Sin descripción' }}
                                    </p>
                                </div>

                                <div class="pt-2 space-y-4 text-xl">
                                    <div class="flex justify-between items-center text-slate-600">
                                        <span class="font-medium">Precio parcial:</span>
                                        <span class="font-bold text-slate-800">Bs.
                                            {{ number_format((float) ($row['venta_detalle_precio_parcial'] ?? 0), 2, ',', '.') }}</span>
                                    </div>
                                    <div class="flex justify-between items-center text-slate-500">
                                        <span class="font-medium">Descuento:</span>
                                        <span class="font-bold">- Bs.
                                            {{ number_format((float) ($row['venta_detalle_descuento_parcial'] ?? 0), 2, ',', '.') }}</span>
                                    </div>

                                    <div
                                        class="pt-5 mt-2 border-t-2 border-dashed border-slate-300 flex justify-between items-baseline">
                                        <span class="text-lg font-black uppercase tracking-wider text-slate-700">Total Venta
                                        </span>
                                        <span
                                            class="text-4xl font-black
                                                                                                                                                                                                                @if($esAnulado) text-slate-400 line-through
                                                                                                                                                                                                                @elseif($esFacturado) text-emerald-600
                                                                                                                                                                                                                @elseif($esPagado) text-emerald-600
                                                                                                                                                                                                                @else text-[#cc2027]
                                                                                                                                                                                                                @endif">
                                            Bs. {{ number_format($venta_total_parcial, 2, ',', '.') }}
                                        </span>
                                    </div>
                                </div>
                            </div>
                        </div>

                        {{-- Pie de tarjeta --}}
                        <div class="px-8 py-6 bg-slate-50 border-t border-slate-200">
                            @if($esAnulado)
                                <div
                                    class="w-full py-6 px-8 bg-slate-100 border-2 border-slate-300 text-slate-500 font-black text-2xl rounded-2xl flex items-center justify-center gap-3 cursor-default">
                                    <svg xmlns="http://www.w3.org/2000/svg" class="h-8 w-8" fill="none" viewBox="0 0 24 24"
                                        stroke="currentColor" stroke-width="2.5">
                                        <path stroke-linecap="round" stroke-linejoin="round"
                                            d="M18.364 18.364A9 9 0 005.636 5.636m12.728 12.728A9 9 0 015.636 5.636m12.728 12.728L5.636 5.636" />
                                    </svg>
                                    <span>Venta anulada</span>
                                </div>

                            @elseif($esFacturado)
                                <button type="button" wire:click="reimprimirFactura('{{ $row['id_venta'] }}')"
                                    wire:loading.attr="disabled" wire:target="reimprimirFactura('{{ $row['id_venta'] }}')"
                                    class="w-full py-6 px-8 bg-emerald-600 hover:bg-emerald-700 active:bg-emerald-800 text-white font-black text-3xl rounded-2xl shadow-xl shadow-emerald-900/20 transition-all flex items-center justify-center gap-4 disabled:opacity-60 cursor-pointer">
                                    <svg wire:loading.remove wire:target="reimprimirFactura('{{ $row['id_venta'] }}')"
                                        xmlns="http://www.w3.org/2000/svg" class="h-10 w-10" fill="none" viewBox="0 0 24 24"
                                        stroke="currentColor" stroke-width="2.5">
                                        <path stroke-linecap="round" stroke-linejoin="round"
                                            d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z" />
                                    </svg>
                                    <svg wire:loading wire:target="reimprimirFactura('{{ $row['id_venta'] }}')"
                                        class="animate-spin h-10 w-10 text-white" xmlns="http://www.w3.org/2000/svg" fill="none"
                                        viewBox="0 0 24 24">
                                        <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4">
                                        </circle>
                                        <path class="opacity-75" fill="currentColor"
                                            d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z">
                                        </path>
                                    </svg>
                                    <span wire:loading.remove wire:target="reimprimirFactura('{{ $row['id_venta'] }}')">Reimprimir
                                        factura</span>
                                    <span wire:loading wire:target="reimprimirFactura('{{ $row['id_venta'] }}')">Generando...</span>
                                </button>

                            @elseif($esPagado)
                                <button type="button" wire:click="abrirFacturacionDirecta('{{ $row['id_venta'] }}')"
                                    wire:loading.attr="disabled" wire:target="abrirFacturacionDirecta('{{ $row['id_venta'] }}')"
                                    class="w-full py-6 px-8 bg-emerald-600 hover:bg-emerald-700 active:bg-emerald-800 text-white font-black text-3xl rounded-2xl shadow-xl shadow-emerald-900/20 transition-all flex items-center justify-center gap-4 disabled:opacity-60 cursor-pointer">
                                    <svg wire:loading.remove wire:target="abrirFacturacionDirecta('{{ $row['id_venta'] }}')"
                                        xmlns="http://www.w3.org/2000/svg" class="h-10 w-10" fill="none" viewBox="0 0 24 24"
                                        stroke="currentColor" stroke-width="2.5">
                                        <path stroke-linecap="round" stroke-linejoin="round"
                                            d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                                    </svg>
                                    <svg wire:loading wire:target="abrirFacturacionDirecta('{{ $row['id_venta'] }}')"
                                        class="animate-spin h-10 w-10 text-white" xmlns="http://www.w3.org/2000/svg" fill="none"
                                        viewBox="0 0 24 24">
                                        <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4">
                                        </circle>
                                        <path class="opacity-75" fill="currentColor"
                                            d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z">
                                        </path>
                                    </svg>
                                    <span wire:loading.remove
                                        wire:target="abrirFacturacionDirecta('{{ $row['id_venta'] }}')">Facturar_</span>
                                    <span wire:loading
                                        wire:target="abrirFacturacionDirecta('{{ $row['id_venta'] }}')">Abriendo...</span>
                                </button>

                            @else
                                <button type="button" wire:click="mostrarQrPago('{{ $row['id_venta'] }}')"
                                    wire:loading.attr="disabled" wire:target="mostrarQrPago('{{ $row['id_venta'] }}')"
                                    class="w-full py-6 px-8 bg-[#1a3673] hover:bg-[#122650] active:bg-[#0d1b3a] text-white font-black text-3xl rounded-2xl shadow-xl shadow-blue-900/20 transition-all flex items-center justify-center gap-4 disabled:opacity-60 cursor-pointer">
                                    <svg wire:loading.remove wire:target="mostrarQrPago('{{ $row['id_venta'] }}')"
                                        xmlns="http://www.w3.org/2000/svg" class="h-10 w-10" fill="none" viewBox="0 0 24 24"
                                        stroke="currentColor" stroke-width="2.5">
                                        <path stroke-linecap="round" stroke-linejoin="round"
                                            d="M12 4v1m6 11h2m-6 0h-2v4m0-11v3m0 0h.01M12 12h4.01M16 20h4M4 12h4m12 0h.01M5 8h2a1 1 0 001-1V5a1 1 0 00-1-1H5a1 1 0 00-1 1v2a1 1 0 001 1zm12 0h2a1 1 0 001-1V5a1 1 0 00-1-1h-2a1 1 0 00-1 1v2a1 1 0 001 1zM5 20h2a1 1 0 001-1v-2a1 1 0 00-1-1H5a1 1 0 00-1 1v2a1 1 0 001 1z" />
                                    </svg>
                                    <svg wire:loading wire:target="mostrarQrPago('{{ $row['id_venta'] }}')"
                                        class="animate-spin h-10 w-10 text-white" xmlns="http://www.w3.org/2000/svg" fill="none"
                                        viewBox="0 0 24 24">
                                        <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4">
                                        </circle>
                                        <path class="opacity-75" fill="currentColor"
                                            d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z">
                                        </path>
                                    </svg>
                                    <span wire:loading.remove wire:target="mostrarQrPago('{{ $row['id_venta'] }}')">Pagar con
                                        QR</span>
                                    <span wire:loading wire:target="mostrarQrPago('{{ $row['id_venta'] }}')">Generando QR...</span>
                                </button>
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </main>

    {{-- 3. MODAL LUEGO DE SER PAGADO --}}
    @if($modalQrAbierto)
        @if($esperandoPago && $qrId && !$pagoConfirmado && !$errorQr)
            <div wire:poll.5s="verificarPago" class="hidden" aria-hidden="true"></div>
        @endif

        <div wire:key="qr-modal-{{ $ventaSeleccionada['id_venta'] ?? 'none' }}-{{ $pagoConfirmado ? 'ok' : 'wait' }}"
            class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/95 backdrop-blur-sm p-4 sm:p-8"
            role="dialog" aria-modal="true" aria-labelledby="qr-modal-title">

            <button type="button" wire:click="cerrarModalQr" title="Cerrar" aria-label="Cerrar modal"
                class="absolute top-8 right-8 bg-[#cc2027] hover:bg-red-800 text-white rounded-full p-5 shadow-2xl transition-all cursor-pointer z-50">
                <svg class="w-10 h-10" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="3" d="M6 18L18 6M6 6l12 12"></path>
                </svg>
            </button>

            <div
                class="bg-white rounded-[2rem] shadow-2xl max-w-6xl w-full overflow-hidden flex flex-col md:flex-row relative border-t-8 border-[#1a3673] max-h-[90vh] overflow-y-auto md:overflow-hidden">

                {{-- Panel Izquierdo --}}
                <div
                    class="bg-slate-50 md:w-1/3 p-10 border-b md:border-b-0 md:border-r border-slate-200 flex flex-col justify-center items-center text-center">
                    <div class="mb-4 rounded-full bg-blue-50 px-4 py-1 text-sm font-semibold text-[#1a3673]">
                        {{ $cliente }}
                    </div>
                    <div class="bg-blue-100 p-6 rounded-full mb-6 text-[#1a3673]">
                        @if($pagoConfirmado)
                            <svg class="w-20 h-20 text-green-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                    d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                            </svg>
                        @else
                            <svg class="w-20 h-20" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5"
                                    d="M12 4v1m6 11h2m-6 0h-2v4m0-11v3m0 0h.01M12 12h4.01M16 20h4M4 12h4m12 0h.01M5 8h2a1 1 0 001-1V5a1 1 0 00-1-1H5a1 1 0 00-1 1v2a1 1 0 001 1zm12 0h2a1 1 0 001-1V5a1 1 0 00-1-1h-2a1 1 0 00-1 1v2a1 1 0 001 1zM5 20h2a1 1 0 001-1v-2a1 1 0 00-1-1H5a1 1 0 00-1 1v2a1 1 0 001 1z">
                                </path>
                            </svg>
                        @endif
                    </div>
                    <h3 id="qr-modal-title" class="text-3xl font-black text-[#1a3673] mb-3">
                        {{ $pagoConfirmado ? '¡Pago Confirmado!' : 'Escanee el QR' }}
                    </h3>
                    <p class="text-xl text-slate-500 leading-relaxed font-medium">
                        {{ $pagoConfirmado ? 'Puede imprimir su factura.' : 'Abra su aplicación bancaria y escanee el código para completar el pago.' }}
                    </p>

                    @if($ventaSeleccionada)
                        <div class="mt-10 pt-10 border-t-2 border-slate-300 w-full">
                            <span class="text-sm text-slate-400 uppercase tracking-widest font-bold">
                                {{ $pagoConfirmado ? 'Monto Pagado' : 'Monto A Pagar.' }}</span>
                            <div class="text-5xl font-black text-[#cc2027] mt-2">
                                Bs. {{ number_format($qrMontoPagado ?? 0, 2, ',', '.') }}
                            </div>
                        </div>
                    @endif
                </div>

                {{-- Panel Derecho --}}
                <div class="md:w-2/3 p-10 flex flex-col items-center justify-center relative bg-white">

                    @if($errorQr)
                        <div
                            class="bg-red-50 border-2 border-red-200 text-[#cc2027] rounded-2xl p-8 text-2xl text-center font-bold w-full max-w-lg">
                            <svg class="w-16 h-16 mx-auto mb-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                    d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                            </svg>
                            {{ $errorQr }}
                        </div>
                        @if($ventaSeleccionada)
                            <button type="button" wire:click="mostrarQrPago('{{ $ventaSeleccionada['id_venta'] }}','B')"
                                wire:loading.attr="disabled" wire:target="mostrarQrPago('{{ $ventaSeleccionada['id_venta'] }}','B')"
                                wire:confirm="¿Generar un nuevo QR? El anterior quedará inválido."
                                class="mt-4 w-full max-w-lg py-3 bg-slate-200 hover:bg-slate-300 text-slate-700 font-black text-xl rounded-xl transition-all cursor-pointer disabled:opacity-60">
                                ♻️ Generar Nuevo QR
                            </button>
                        @endif
                    @elseif($pagoConfirmado)
                        <div class="text-center w-full max-w-xl">
                            <div class="text-6xl mb-4">🎉</div>
                            <h3 class="text-3xl font-black text-green-600 mb-2">¡Pago Recibido!</h3>
                            <p class="text-lg text-slate-600 mb-6">
                                La transacción ha sido verificada correctamente.
                            </p>

                            {{-- Resumen compacto en una sola tarjeta --}}
                            <div class="bg-slate-50 rounded-2xl p-5 mb-5 text-left space-y-2">
                                <div class="flex justify-between text-base">
                                    <span class="font-bold text-slate-500">Identificador:</span>
                                    <span class="font-black text-slate-800">#{{ $ventaSeleccionada['id_venta'] ?? '-' }}</span>
                                </div>
                                <div class="flex justify-between text-base">
                                    <span class="font-bold text-slate-500">Monto Pagado:</span>
                                    <span class="font-black text-[#cc2027]">Bs.
                                        {{ number_format($qrMontoPagado ?? 0, 2, ',', '.') }}</span>
                                </div>
                                <div class="flex justify-between text-base">
                                    <span class="font-bold text-slate-500">Estado:</span>
                                    <span class="font-black text-green-600">✅ COMPLETADO</span>
                                </div>
                                @if($datosFactura)
                                    <div class="flex justify-between text-base pt-2 border-t border-slate-200">
                                        <span class="font-bold text-slate-500">Nro. Factura:</span>
                                        <span
                                            class="font-black text-[#1a3673]">{{ $datosFactura['nro_factura'] ?? 'Emitida' }}</span>
                                    </div>
                                @endif
                            </div>

                            {{-- Datos fiscales: texto por defecto, inputs inline al pulsar "Cambiar" --}}
                            <div class="bg-white border-2 border-slate-200 rounded-2xl p-5 mb-5 text-left">
                                <div class="flex items-center justify-between mb-3">
                                    <h4 class="text-base font-black text-[#1a3673] uppercase tracking-wider">
                                        Datos de facturación
                                    </h4>
                                    @if(!$datosFactura)
                                        <button type="button" wire:click="editarDatosFiscales"
                                            class="text-sm font-bold text-[#1a3673] hover:underline cursor-pointer">
                                            {{ $editandoDatosFiscales ? 'Ocultar' : '✏️ Cambiar' }}
                                        </button>
                                    @endif
                                </div>

                                @if($editandoDatosFiscales)
                                    <div class="space-y-3">
                                        <div>
                                            <label class="block text-xs font-bold text-slate-500 uppercase mb-1">NIT</label>
                                            <input type="text" wire:model="clienteNit" inputmode="numeric"
                                                class="w-full h-11 border-2 border-slate-300 rounded-lg px-3 text-base font-bold text-slate-800 focus:border-[#1a3673] focus:ring-4 focus:ring-blue-100">
                                            @error('clienteNit')
                                                <p class="text-xs text-[#cc2027] font-bold mt-1">{{ $message }}</p>
                                            @enderror
                                        </div>

                                        <div>
                                            <label class="block text-xs font-bold text-slate-500 uppercase mb-1">Razón
                                                social</label>
                                            <input type="text" wire:model="clienteRazonSocial"
                                                class="w-full h-11 border-2 border-slate-300 rounded-lg px-3 text-base font-bold text-slate-800 focus:border-[#1a3673] focus:ring-4 focus:ring-blue-100">
                                            @error('clienteRazonSocial')
                                                <p class="text-xs text-[#cc2027] font-bold mt-1">{{ $message }}</p>
                                            @enderror
                                        </div>

                                        <div class="flex gap-3 items-end">
                                            <div>
                                                <label class="block text-xs font-bold text-slate-500 uppercase mb-1">
                                                    Complemento <span class="text-slate-400 font-normal normal-case">(3,
                                                        opcional)</span>
                                                </label>
                                                <input type="text" wire:model="clienteNitComplemento" maxlength="3"
                                                    placeholder="1A2"
                                                    class="w-24 h-11 border-2 border-slate-300 rounded-lg px-3 text-base font-black text-slate-800 text-center uppercase tracking-widest focus:border-[#1a3673] focus:ring-4 focus:ring-blue-100">
                                            </div>
                                            @error('clienteNitComplemento')
                                                <p class="text-xs text-[#cc2027] font-bold mb-3">{{ $message }}</p>
                                            @enderror
                                        </div>
                                    </div>
                                @else
                                    <div class="space-y-1.5 text-base">
                                        <div class="flex justify-between gap-4">
                                            <span class="font-bold text-slate-500 shrink-0">NIT:</span>
                                            <span class="font-black text-slate-800 font-mono text-right">
                                                {{ $clienteNit !== '' && $clienteNit !== null ? $clienteNit : '—' }}{{ $clienteNitComplemento ? '-' . $clienteNitComplemento : '' }}
                                            </span>
                                        </div>
                                        <div class="flex justify-between gap-4">
                                            <span class="font-bold text-slate-500 shrink-0">Razón social:</span>
                                            <span class="font-black text-slate-800 text-right">
                                                {{ $clienteRazonSocial ?: '—' }}
                                            </span>
                                        </div>
                                    </div>
                                @endif
                            </div>

                            @if($errorFactura)
                                <div
                                    class="bg-amber-50 border-2 border-amber-300 text-amber-900 rounded-xl p-3 mb-4 text-base font-bold">
                                    {{ $errorFactura }}
                                </div>
                            @endif

                            {{-- CTA único: Imprimir factura (factura + persiste en backend) --}}
                            <div class="flex flex-col sm:flex-row gap-3">
                                <button type="button" wire:click="facturarEImprimir" wire:loading.attr="disabled"
                                    wire:target="facturarEImprimir"
                                    class="flex-1 py-4 bg-[#1a3673] hover:bg-[#122650] text-white font-black text-xl rounded-2xl shadow-xl transition-all cursor-pointer disabled:opacity-60">
                                    <span wire:loading.remove wire:target="facturarEImprimir">
                                        🖨️ {{ $datosFactura ? 'Reimprimir Factura' : 'Imprimir Factura' }}
                                    </span>
                                    <span wire:loading wire:target="facturarEImprimir">
                                        Generando Factura...
                                    </span>
                                </button>
                                <button type="button" wire:click="cerrarModalQr"
                                    class="sm:w-auto px-6 py-4 bg-slate-200 hover:bg-slate-300 text-slate-700 font-black text-xl rounded-2xl transition-all cursor-pointer">
                                    Salir
                                </button>
                            </div>
                        </div>

                    @elseif($ventaSeleccionada && $qrImagen)
                        @if($qrMensaje)
                            <div
                                class="absolute top-6 right-6 bg-amber-100 text-amber-800 px-6 py-2 rounded-full text-lg font-bold border-2 border-amber-300 shadow-sm flex items-center gap-2">
                                <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                        d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z">
                                    </path>
                                </svg>
                                {{ $qrMensaje }}
                            </div>
                        @endif

                        <div class="bg-white p-8 rounded-3xl border-4 border-slate-100 shadow-2xl">
                            <img src="{{ $qrImagen }}" alt="Código QR de Pago" class="w-80 h-80 sm:w-96 sm:h-96 object-contain">
                        </div>

                        <div class="mt-8 text-center space-y-3">
                            <p class="text-slate-500 text-xl font-bold">Venta <span
                                    class="font-black text-[#1a3673]">#{{ $ventaSeleccionada['id_venta'] }}</span></p>
                            @if($qrId)
                                <p class="text-base text-slate-400">
                                    Ref: <span
                                        class="font-mono bg-slate-100 px-3 py-1.5 rounded-lg text-slate-600 border border-slate-200">{{ $qrId }}</span>
                                </p>
                            @endif
                        </div>

                        @if($esperandoPago)
                            <div class="mt-8 flex items-center gap-3 bg-blue-50 border-2 border-blue-200 rounded-2xl px-6 py-4">
                                <svg class="animate-spin h-6 w-6 text-[#1a3673]" fill="none" viewBox="0 0 24 24">
                                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" />
                                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z" />
                                </svg>
                                <span class="text-lg font-bold text-[#1a3673]">Esperando confirmación del banco...</span>
                            </div>
                        @else
                            <div class="mt-8 flex items-center gap-3 bg-amber-50 border-2 border-amber-200 rounded-2xl px-6 py-4">
                                <span class="text-lg font-bold text-amber-800">
                                    ⏱️ Tiempo de espera agotado. El QR sigue válido. Presione "Reanudar Verificación" para seguir
                                    esperando el pago.
                                </span>
                            </div>

                            <div class="mt-4 flex flex-col sm:flex-row gap-3">
                                <button type="button" wire:click="reanudarVerificacion" wire:loading.attr="disabled"
                                    wire:target="reanudarVerificacion"
                                    class="flex-1 py-4 bg-green-600 hover:bg-green-700 text-white font-black text-2xl rounded-2xl shadow-xl transition-all cursor-pointer disabled:opacity-60">
                                    <span wire:loading.remove wire:target="reanudarVerificacion">🔄 Reanudar Verificación</span>
                                    <span wire:loading wire:target="reanudarVerificacion">Verificando...</span>
                                </button>
                            </div>
                        @endif
                    @endif
                </div>
            </div>
        </div>
    @endif

    {{-- 4. FACTURA TÉRMICA (modal de preview + impresión) --}}
    @include('components.ventas.facturar-modal')

    @script
    <script>
        Livewire.on('pago-confirmado', (event) => {
            const idVenta = event.idVenta ?? event[0]?.idVenta ?? null;
            console.log('Pago confirmado para venta:', idVenta);
        });


    </script>
    @endscript
</div>