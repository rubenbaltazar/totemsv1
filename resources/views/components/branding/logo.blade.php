@props([
    'class' => 'h-16 w-auto object-contain',
    'showText' => false,
])

<img src="{{ asset(config('branding.logo.path')) }}"
     alt="{{ config('branding.logo.alt') }}"
     {{ $attributes->merge(['class' => $class]) }}>

@if($showText)
    <div class="h-10 w-px bg-slate-300"></div>
    <div>
        <h1 class="text-3xl font-black text-[#1a3673] tracking-tight uppercase">
            {{ config('branding.nombre') }}
        </h1>
        <p class="text-lg text-slate-500 font-medium">
            {{ config('branding.subtitulo') }}
        </p>
    </div>
@endif