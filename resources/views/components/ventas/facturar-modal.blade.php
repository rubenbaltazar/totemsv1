{{-- ═══════════════════════════════════════════════════════════════ --}}
{{-- FACTURA TÉRMICA 80mm — modal de preview + impresión --}}
{{-- ═══════════════════════════════════════════════════════════════ --}}
@if($datosFactura)
    @php
        $f = $datosFactura;
        $det = $f['data_factura']['iptDetTxn'] ?? [];
        $total = (float) ($f['monto_total'] ?? 0);
        $fechaRaw = $f['fecha_emision'] ?? '';
        $fechaFmt = $fechaRaw ? \Illuminate\Support\Carbon::parse($fechaRaw)->format('d/m/Y H:i') : '-';
        $esReimpresion = (bool) ($f['ya_existia'] ?? false);
    @endphp

    {{-- Overlay del modal --}}
    <div id="factura-modal"
        class="fixed inset-0 z-[60] flex items-center justify-center bg-slate-900/90 backdrop-blur-sm p-4 sm:p-8"
        role="dialog" aria-modal="true" aria-labelledby="factura-modal-title">

        <div class="bg-white rounded-2xl shadow-2xl max-w-md w-full max-h-[90vh] flex flex-col overflow-hidden">

            {{-- Cabecera del modal --}}
            <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                <h3 id="factura-modal-title" class="text-lg font-black text-slate-800">
                    {{ $esReimpresion ? 'Reimpresión de factura' : 'Factura emitida' }}
                </h3>

                <button type="button" wire:click="cerrarModalFactura"
                    class="text-slate-400 hover:text-slate-700 transition-colors cursor-pointer" aria-label="Cerrar">
                    <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M6 18L18 6M6 6l12 12" />
                    </svg>
                </button>
            </div>

            {{-- Preview de la factura (scrollable) --}}
            <div class="flex-1 overflow-y-auto bg-slate-100 p-4 flex justify-center">
                <div id="factura-print" class="factura-termica">
                    {{-- Encabezado emisor --}}
                    <div class="center bold" style="font-size:13px;">
                        {{ $f['razon_social_emisor'] ?? 'EMISOR' }}
                    </div>
                    <div class="center">
                        {{ $f['nombre_sucursal'] ?? '' }}<br>
                        {{ $f['direccion_sucursal'] ?? '' }}<br>
                        Tel: {{ $f['telefono_sucursal'] ?? '' }}
                    </div>
                    <div class="line"></div>

                    {{-- Datos fiscales --}}
                    <div class="center bold" style="font-size:13px;">
                        FACTURA N° {{ $f['nro_factura'] ?? '' }}
                    </div>
                    @if($esReimpresion)
                        <div class="center bold" style="font-size:10px;">*** REIMPRESIÓN ***</div>
                    @endif
                    <div class="center" style="font-size:9px; word-break:break-all;">
                        CUF: {{ $f['cuf'] ?? '' }}
                    </div>
                    <div class="center">
                        Fecha: {{ $fechaFmt }}
                    </div>
                    <div class="center">
                        NIT Emisor: {{ $f['nit_emison'] ?? '' }}
                    </div>
                    <div class="line"></div>

                    {{-- Cliente --}}
                    <div><span class="bold">Cliente:</span> {{ $f['nombre_cliente'] ?? '' }}</div>
                    <div><span class="bold">NIT/CI:</span> {{ $f['nit_cliente'] ?? '' }}</div>
                    <div><span class="bold">Punto Venta:</span> {{ $f['nombre_punto_venta'] ?? '' }}</div>
                    <div class="line"></div>

                    {{-- Detalle --}}
                    <table>
                        <thead>
                            <tr>
                                <th style="text-align:left; width:12%;">Cant</th>
                                <th style="text-align:left; width:48%;">Descripción</th>
                                <th style="text-align:right; width:20%;">P.Unit</th>
                                <th style="text-align:right; width:20%;">Subtotal</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($det as $item)
                                <tr>
                                    <td>{{ $item['idfCantidad'] ?? 0 }}</td>
                                    <td>{{ $item['idfDescripcion'] ?? '' }}</td>
                                    <td class="right">
                                        {{ number_format((float) ($item['idfPrecioUnitario'] ?? 0), 2, ',', '.') }}
                                    </td>
                                    <td class="right">{{ number_format((float) ($item['idfSubTotal'] ?? 0), 2, ',', '.') }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                    <div class="line"></div>

                    {{-- Totales --}}
                    <div class="right bold" style="font-size:13px;">
                        TOTAL: Bs. {{ number_format($total, 2, ',', '.') }}
                    </div>
                    <div class="line"></div>

                    {{-- Leyenda --}}
                    <div class="center" style="font-size:9px;">
                        {{ $f['leyenda'] ?? '' }}
                    </div>

                    {{-- QR --}}
                    @if(!empty($f['qr_link']))
                        <div class="qr">
                            <img src="https://api.qrserver.com/v1/create-qr-code/?size=200x200&data={{ urlencode($f['qr_link']) }}"
                                alt="QR SIAT">
                        </div>
                    @endif

                    <div class="center" style="font-size:9px;">
                        {{ $f['leyenda_fuera_linea'] ?? '' }}
                    </div>

                    <div class="center bold" style="font-size:10px; margin-top:4px;">
                        {{ $f['estado_impuesto'] ?? '' }}
                    </div>
                </div>
            </div>

            {{-- Pie del modal: botones --}}
            <div class="px-6 py-4 border-t border-slate-200 flex gap-3">
                {{-- Botón con x-on:click (Alpine, incluido en Livewire 3) --}}
                <button type="button" x-on:click="window.imprimirFactura()"
                    class="flex-1 py-4 bg-[#1a3673] hover:bg-[#122650] text-white font-black text-lg rounded-xl shadow-lg transition-all cursor-pointer flex items-center justify-center gap-2">
                    <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5"
                            d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z" />
                    </svg>
                    Imprimir
                </button>
                <button type="button" wire:click="cerrarModalFactura"
                    class="flex-1 py-4 bg-slate-200 hover:bg-slate-300 text-slate-700 font-black text-lg rounded-xl transition-all cursor-pointer">
                    Cerrar
                </button>
            </div>

        </div>
    </div>

    {{-- Estilos SOLO para la vista previa en pantalla --}}
    <style>
        .factura-termica {
            width: 80mm;
            margin: 0 auto;
            font-family: 'Courier New', monospace;
            font-size: 11px;
            color: #000;
            background: #fff;
            padding: 4mm;
            box-shadow: 0 4px 20px rgba(0, 0, 0, 0.15);
        }
        .factura-termica .center { text-align: center; }
        .factura-termica .right { text-align: right; }
        .factura-termica .bold { font-weight: bold; }
        .factura-termica .line { border-top: 1px dashed #000; margin: 6px 0; }
        .factura-termica table { width: 100%; border-collapse: collapse; }
        .factura-termica th,
        .factura-termica td { padding: 1px 0; font-size: 11px; }
        .factura-termica .qr { text-align: center; margin-top: 8px; }
        .factura-termica .qr img { width: 45mm; height: 45mm; display: block; margin: 0 auto; }
    </style>

@endif

{{-- ═══════════════════════════════════════════════════════════════ --}}
{{-- SCRIPT DE IMPRESIÓN — Livewire 3 @script --}}
{{-- Se ejecuta cada vez que el componente se monta/re-renderiza --}}
{{-- ═══════════════════════════════════════════════════════════════ --}}
@script
<script>
    window.imprimirFactura = function () {
        const facturaOriginal = document.getElementById('factura-print');
        if (!facturaOriginal) {
            console.warn('No se encontró #factura-print');
            return;
        }

        const factura = facturaOriginal.cloneNode(true);

     const estilos = `
            <style>
                @page {
                    size: 80mm auto;
                    margin: 0;
                }
                @media print {
                    html, body {
                        margin: 0 !important;
                        padding: 0 !important;
                        width: 80mm;
                        height: auto !important;
                        background: #fff !important;
                        -webkit-print-color-adjust: exact !important;
                        print-color-adjust: exact !important;
                    }
                }
                * {
                    box-sizing: border-box;
                    color: #000 !important;
                    -webkit-font-smoothing: none !important;
                    text-rendering: geometricPrecision !important;
                }
                html, body {
                    margin: 0;
                    padding: 0;
                    width: 80mm;
                    background: #fff;
                    /* Arial / sans-serif tiene trazos más gruesos y sólidos que Courier New en térmicas */
                    font-family: Arial, Helvetica, sans-serif;
                    font-size: 12px;
                    font-weight: 600;
                    color: #000;
                    line-height: 1.3;
                }
                .center { text-align: center; }
                .right { text-align: right; }
                .bold { font-weight: 900; }
                .line { border-top: 1px dashed #000; margin: 5px 0; }
                table { width: 100%; border-collapse: collapse; }
                th, td {
                    padding: 2px 0;
                    font-size: 11px;
                    font-weight: 600;
                }
                .qr { text-align: center; margin: 6px 0 4px 0; }
                .qr img {
                    width: 40mm;
                    height: 40mm;
                    display: block;
                    margin: 0 auto;
                    image-rendering: pixelated;
                }
                .factura-termica {
                    width: 76mm;
                    margin: 0 auto;
                    padding: 0 2mm;
                    box-shadow: none;
                }
            </style>
        `;
        const iframe = document.createElement('iframe');
        iframe.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0;visibility:hidden;';
        document.body.appendChild(iframe);

        const doc = iframe.contentWindow.document;
        doc.open();
        doc.write(`<!DOCTYPE html>
            <html>
                <head>
                    <meta charset="utf-8">
                    <title>Factura</title>
                    ${estilos}
                </head>
                <body>${factura.outerHTML}</body>
            </html>`);
        doc.close();

        const img = doc.querySelector('img');
        let yaLanzado = false;

        const lanzarImpresion = () => {
            if (yaLanzado) return;
            yaLanzado = true;
            try {
                iframe.contentWindow.focus();
                iframe.contentWindow.print();
            } catch (e) {
                console.error('Error al imprimir:', e);
            }
            setTimeout(() => {
                if (document.body.contains(iframe)) {
                    document.body.removeChild(iframe);
                }
            }, 1500);
        };

        if (img && !img.complete) {
            img.onload = lanzarImpresion;
            img.onerror = lanzarImpresion;
            setTimeout(lanzarImpresion, 2000);
        } else {
            lanzarImpresion();
        }
    };
</script>
@endscript