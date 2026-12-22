<?php

use Livewire\Component;
use Illuminate\Support\Facades\Http;

new class extends Component {
    // --- Propiedades de Búsqueda ---
    public string $tipo = 'codigo';
    public string $criterio = '';
    public array $resultados = [];
    public float $total = 0;
    public bool $buscado = false;
    public ?string $mensaje = null;

    // --- Propiedades del Modal y Generación de QR ---
    public bool $modalQrAbierto = false;
    public ?array $ventaSeleccionada = null;
    public ?string $qrImagen = null;
    public ?string $qrReferencia = null;
    public ?string $qrMensaje = null;
    public ?string $qrMonto = null;
    public ?string $errorQr = null;

    // --- Propiedades de Verificación de Pago ---
    public bool $esperandoPago = false;
    public bool $pagoConfirmado = false;
    public int $intentosVerificacion = 0;
    public int $maxIntentos = 30; // 30 × 5s = 2.5 minutos

    // Helpers para la API
    private function getApiUrl(string $endpoint): string
    {
        $base = config('services.api.url') ?: 'https://erptotems.ddev.site/api';
        return rtrim($base, '/') . '/' . ltrim($endpoint, '/');
    }

    private function getApiToken(): string
    {
        return config('services.api.token') ?: env('API_TOKEN', '');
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
        $this->total = 0;

        try {
            $url = $this->getApiUrl('/ventas/deudas');
            $token = $this->getApiToken();

            $response = Http::withToken($token)
                ->acceptJson()
                ->timeout(15)
                ->get($url, [
                    'tipo' => $this->tipo,
                    'criterio' => $this->criterio,
                ]);

            if ($response->failed()) {
                $this->mensaje = 'Error del servidor (HTTP ' . $response->status() . '): ' . ($response->json('message') ?? $response->body());
                return;
            }

            $this->resultados = $response->json('data') ?? [];

            $this->total = collect($this->resultados)
                ->sum(fn($r) => (float) ($r['venta_total_parcial'] ?? 0));

            if (empty($this->resultados)) {
                $this->mensaje = "No se encontraron deudas pendientes para \"{$this->criterio}\".";
            }
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            $this->mensaje = 'No se pudo conectar con el servidor. Verifique su conexión.';
        } catch (\Throwable $e) {
            $this->mensaje = 'Error inesperado: ' . $e->getMessage();
        }
    }

    public function mostrarQrPago(int|string $idVenta): void
    {
        $this->resetErrorQr();

        $this->ventaSeleccionada = collect($this->resultados)
            ->firstWhere('id_venta', $idVenta);

        if (!$this->ventaSeleccionada) {
            $this->errorQr = 'No se encontró la información de la venta seleccionada.';
            $this->modalQrAbierto = true;
            return;
        }

        try {
            $response = Http::withToken($this->getApiToken())
                ->acceptJson()
                ->timeout(20)
                ->get($this->getApiUrl('/ventas/qr/bmsc'), [
                    'id_venta' => $idVenta,
                ]);

            if ($response->failed()) {
                throw new \RuntimeException($response->json('message') ?? 'Error al solicitar el QR (HTTP ' . $response->status() . ')');
            }

            $respuesta = $response->json('data');
            $qr = $this->extraerDatosQr($respuesta);

            if (!$qr['imagen_url']) {
                throw new \RuntimeException(
                    $qr['mensajeServicio'] ?? 'El servicio no devolvió una imagen QR válida.'
                );
            }

            $this->qrImagen = $qr['imagen_url'];
            $this->qrReferencia = $qr['referencia'];
            $this->qrMensaje = $qr['mensajeServicio'];
            $this->qrMonto = $qr['monto'] ?? $this->ventaSeleccionada['venta_total_parcial'];

            $this->esperandoPago = true;
            $this->intentosVerificacion = 0;

        } catch (\Throwable $e) {
            $this->errorQr = 'No se pudo generar el QR: ' . $e->getMessage();
        }

        $this->modalQrAbierto = true;
    }

    public function verificarPago(): void
    {
        if (!$this->esperandoPago || !$this->qrReferencia) {
            return;
        }

        $this->intentosVerificacion++;

        if ($this->intentosVerificacion > $this->maxIntentos) {
            $this->esperandoPago = false;
            return;
        }

        try {
            $response = Http::withToken($this->getApiToken())
                ->acceptJson()
                ->timeout(10)
                ->get($this->getApiUrl('/ventas/qr/estadoerp'), [
                    'qrId' => $this->qrReferencia,
                ]);

            if ($response->successful()) {
                $estado = $response->json('data') ?? [];

                if (($estado['pagado'] ?? false) === true || ($estado['venta_qr_estado'] ?? '') === 'Pagado') {
                    $this->esperandoPago = false;
                    $this->pagoConfirmado = true;
                    $this->dispatch('pago-confirmado', idVenta: $this->ventaSeleccionada['id_venta'] ?? null);
                }
            }
        } catch (\Throwable $e) {
            // Silencioso
        }
    }

    private function extraerDatosQr(array $respuesta): array
    {
        $data = $respuesta['data'] ?? $respuesta ?? [];

        if (isset($data['data']) && is_array($data['data'])) {
            $data = $data['data'];
        }

        $mensaje = $data['msg'] ?? ($respuesta['msg'] ?? null);
        $dominio = $data['dominio'] ?? null;
        $ruta = $data['qrImageFisicaUbicacion'] ?? null;
        $nombre = $data['qrImageFisica'] ?? null;
        $qrId = $data['qrId'] ?? null;
        $alias = $data['alias'] ?? null;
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
            'referencia' => $qrId ?: $alias,
            'monto' => $monto,
            'mensajeServicio' => $mensaje,
        ];
    }

    private function resetErrorQr(): void
    {
        $this->errorQr = null;
        $this->qrImagen = null;
        $this->qrReferencia = null;
        $this->qrMensaje = null;
        $this->qrMonto = null;
        $this->esperandoPago = false;
        $this->pagoConfirmado = false;
        $this->intentosVerificacion = 0;
    }

    public function cerrarModalQr(): void
    {
        $this->modalQrAbierto = false;
        $this->ventaSeleccionada = null;
        $this->resetErrorQr();
    }

    public function limpiar(): void
    {
        $this->reset(['criterio', 'resultados', 'total', 'buscado', 'mensaje']);
        $this->cerrarModalQr();
        $this->tipo = 'codigo';
    }
};
?>

<div class="min-h-screen bg-slate-100 flex flex-col font-sans">

    {{-- CABECERA CORPORATIVA CBA --}}
    <header class="bg-white shadow-sm border-b-4 border-[#1a3673] py-4 px-8 flex items-center gap-6">
        <img src="/ruta/a/tu/logo-cba.png" alt="Logo CBA Santa Cruz" class="h-16 w-auto object-contain">
        <div class="h-10 w-px bg-slate-300"></div>
        <div>
            <h1 class="text-3xl font-black text-[#1a3673] tracking-tight uppercase">Caja Web</h1>
            <p class="text-lg text-slate-500 font-medium">Tótem de Autoservicio</p>
        </div>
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
                        <option value="codigo">Código / Venta</option>
                        <option value="ci">Cédula / NIT</option>
                        <option value="apellido">Apellido</option>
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

        {{-- Mensaje vacío o de error --}}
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
                        Se encontraron <strong class="text-white text-4xl">{{ count($resultados) }}</strong> deuda(s)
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
                    <div wire:key="deuda-card-{{ $row['id_venta'] }}"
                        class="bg-white border-2 border-slate-200 rounded-3xl shadow-sm hover:shadow-xl transition-all duration-200 flex flex-col justify-between overflow-hidden">

                        <div>
                            {{-- Cabecera --}}
                            <div class="px-8 py-5 bg-slate-50 border-b-2 border-slate-200 flex justify-between items-center">
                                <span
                                    class="inline-flex items-center px-5 py-2 rounded-xl text-xl font-black bg-blue-100 text-[#1a3673] font-mono tracking-wider">
                                    VENTA #{{ $row['id_venta'] }}
                                </span>
                                <div class="flex items-center gap-2 text-lg font-bold text-slate-500">
                                    <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6" fill="none" viewBox="0 0 24 24"
                                        stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5"
                                            d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z" />
                                    </svg>
                                    <span>{{ isset($row['venta_fecha']) ? \Illuminate\Support\Carbon::parse($row['venta_fecha'])->format('d/m/Y') : '-' }}</span>
                                </div>
                            </div>

                            {{-- Cuerpo --}}
                            <div class="p-8 space-y-6">
                                <div>
                                    <span class="text-sm font-bold uppercase tracking-wider text-slate-400 block">Cliente</span>
                                    <h3 class="text-2xl font-black text-slate-900 mt-1">
                                        {{ $row['cliente_nombre_completo'] ?? 'Sin nombre registrado' }}
                                    </h3>
                                    <p class="text-lg text-slate-600 mt-1 font-medium">
                                        CI / NIT: <span
                                            class="font-mono font-bold text-slate-800">{{ $row['cliente_nit'] ?? '-' }}</span>
                                    </p>
                                </div>

                                <div class="bg-blue-50 border border-blue-100 border-l-8 border-l-[#1a3673] rounded-2xl p-5">
                                    <span class="text-sm font-bold uppercase tracking-wider text-[#1a3673] block mb-1">Concepto
                                        de Venta</span>
                                    <p class="text-xl font-bold text-slate-800 leading-snug">
                                        {{ $row['venta_descripcion'] ?? 'Sin descripción' }}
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
                                        <span class="text-lg font-black uppercase tracking-wider text-slate-700">Total a
                                            Pagar</span>
                                        <span class="text-4xl font-black text-[#cc2027]">
                                            Bs. {{ number_format((float) ($row['venta_total_parcial'] ?? 0), 2, ',', '.') }}
                                        </span>
                                    </div>
                                </div>
                            </div>
                        </div>

                        {{-- Botón de Pago QR (Azul CBA) --}}
                        <div class="px-8 py-6 bg-slate-50 border-t border-slate-200">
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
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </main>

    {{-- 3. MODAL QR CORPORATIVO (PANTALLA COMPLETA) --}}
    @if($modalQrAbierto)
        <div wire:key="qr-modal-{{ $ventaSeleccionada['id_venta'] ?? 'none' }}" @if($esperandoPago)
        wire:poll.5s="verificarPago" @endif
            class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/95 backdrop-blur-sm p-4 sm:p-8"
            role="dialog" aria-modal="true" aria-labelledby="qr-modal-title">

            <button type="button" wire:click="cerrarModalQr" title="Cerrar" aria-label="Cerrar modal"
                class="absolute top-8 right-8 bg-[#cc2027] hover:bg-red-800 text-white rounded-full p-5 shadow-2xl transition-all cursor-pointer z-50">
                <svg class="w-10 h-10" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="3" d="M6 18L18 6M6 6l12 12"></path>
                </svg>
            </button>

            <div
                class="bg-white rounded-[2rem] shadow-2xl max-w-6xl w-full overflow-hidden flex flex-col md:flex-row relative border-t-8 border-[#1a3673]">

                {{-- Panel Izquierdo: Info y Monto --}}
                <div
                    class="bg-slate-50 md:w-1/3 p-10 border-b md:border-b-0 md:border-r border-slate-200 flex flex-col justify-center items-center text-center">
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
                        {{ $pagoConfirmado
            ? 'El banco confirmó su pago. Puede imprimir su factura.'
            : 'Abra su aplicación bancaria y escanee el código para completar el pago.' }}
                    </p>

                    @if($ventaSeleccionada)
                        <div class="mt-10 pt-10 border-t-2 border-slate-300 w-full">
                            <span class="text-sm text-slate-400 uppercase tracking-widest font-bold">Monto a Pagar</span>
                            <div class="text-5xl font-black text-[#cc2027] mt-2">
                                Bs.
                                {{ number_format((float) ($qrMonto ?? $ventaSeleccionada['venta_total_parcial'] ?? 0), 2, ',', '.') }}
                            </div>
                        </div>
                    @endif
                </div>

                {{-- Panel Derecho: El QR / Éxito --}}
                <div class="md:w-2/3 p-10 flex flex-col items-center justify-center relative bg-white">

                    {{-- ERROR --}}
                    @if($errorQr)
                        <div
                            class="bg-red-50 border-2 border-red-200 text-[#cc2027] rounded-2xl p-8 text-2xl text-center font-bold w-full max-w-lg">
                            <svg class="w-16 h-16 mx-auto mb-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                    d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                            </svg>
                            {{ $errorQr }}
                        </div>

                        {{-- PAGO CONFIRMADO --}}
                    @elseif($pagoConfirmado)
                        <div class="text-center w-full max-w-lg">
                            <div class="text-8xl mb-6">🎉</div>
                            <h3 class="text-4xl font-black text-green-600 mb-4">¡Pago Recibido!</h3>
                            <p class="text-xl text-slate-600 mb-8">
                                La transacción ha sido verificada correctamente.
                            </p>

                            <div class="bg-slate-50 rounded-2xl p-6 mb-8 text-left space-y-3">
                                <div class="flex justify-between text-lg">
                                    <span class="font-bold text-slate-500">Identificador:</span>
                                    <span class="font-black text-slate-800">#{{ $ventaSeleccionada['id_venta'] ?? '-' }}</span>
                                </div>
                                <div class="flex justify-between text-lg">
                                    <span class="font-bold text-slate-500">Monto Pagado:</span>
                                    <span class="font-black text-[#cc2027]">Bs.
                                        {{ number_format((float) ($qrMonto ?? 0), 2, ',', '.') }}</span>
                                </div>
                                <div class="flex justify-between text-lg">
                                    <span class="font-bold text-slate-500">Estado:</span>
                                    <span class="font-black text-green-600">✅ COMPLETADO</span>
                                </div>
                            </div>

                            <div class="flex flex-col sm:flex-row gap-4">
                                <button type="button" wire:click="cerrarModalQr"
                                    class="flex-1 py-5 bg-[#1a3673] hover:bg-[#122650] text-white font-black text-2xl rounded-2xl shadow-xl transition-all cursor-pointer">
                                    🖨️ Imprimir Factura
                                </button>
                                <button type="button" wire:click="cerrarModalQr"
                                    class="flex-1 py-5 bg-slate-200 hover:bg-slate-300 text-slate-700 font-black text-2xl rounded-2xl transition-all cursor-pointer">
                                    Salir
                                </button>
                            </div>
                        </div>

                        {{-- QR NORMAL --}}
                    @elseif($ventaSeleccionada && $qrImagen)

                        @if($qrMensaje)
                            <div
                                class="absolute top-6 right-6 bg-amber-100 text-amber-800 px-6 py-3 rounded-full text-lg font-bold border-2 border-amber-300 shadow-sm flex items-center gap-2">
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
                            @if($qrReferencia)
                                <p class="text-base text-slate-400">
                                    Ref: <span
                                        class="font-mono bg-slate-100 px-3 py-1.5 rounded-lg text-slate-600 border border-slate-200">{{ $qrReferencia }}</span>
                                </p>
                            @endif
                        </div>

                        {{-- Indicador de espera / timeout --}}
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
                                    ⏱️ Tiempo de espera agotado. Presione "Verificar Pago" o cierre y genere el QR nuevamente.
                                </span>
                            </div>
                            <button type="button" wire:click="mostrarQrPago('{{ $ventaSeleccionada['id_venta'] }}')"
                                wire:loading.attr="disabled" wire:target="mostrarQrPago('{{ $ventaSeleccionada['id_venta'] }}')"
                                class="mt-4 w-full py-4 bg-green-600 hover:bg-green-700 text-white font-black text-2xl rounded-2xl shadow-xl transition-all cursor-pointer disabled:opacity-60">
                                🔄 Verificar Pago / Regenerar QR
                            </button>
                        @endif
                    @endif
                </div>
            </div>
        </div>
    @endif
</div>