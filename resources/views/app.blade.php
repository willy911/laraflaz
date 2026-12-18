<!DOCTYPE html>
<html class="scroll-smooth" lang="{{ str_replace('_', '-', app()->getLocale()) }}">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <link rel="icon" href="/images/brand/22acf6c76c5e684688e5e7881fbee140.png">
    <title inertia>Flazpedia</title>

    {{-- Font brand: Outfit via bunny fonts (pola wuzzuser). --}}
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=outfit:400,500,600" rel="stylesheet" />

    <style>
        html {
            background-color: oklch(1 0 0);
        }

        html.dark {
            background-color: oklch(0.22 0 0);
        }
    </style>

    @routes
    @viteReactRefresh
    @vite(['resources/js/app.jsx', "resources/js/pages/{$page['component']}.jsx", 'resources/css/app.css'])
    @inertiaHead

    {{-- Placeholder loading sebelum React me-render (digantikan createRoot).
         Murni inline/head style, tanpa dependensi CSS eksternal. --}}
    <style>
        .flz-boot { text-align: center; padding-top: 18vh; font-family: system-ui, -apple-system, "Segoe UI", sans-serif; color: #334155; }
        .flz-boot__spinner { width: 42px; height: 42px; margin: 0 auto 16px; border: 4px solid #e2e8f0; border-top-color: #2f0997; border-radius: 50%; animation: flz-boot-spin 0.8s linear infinite; }
        .flz-boot__text { font-size: 16px; }
        @keyframes flz-boot-spin { to { transform: rotate(360deg); } }
    </style>
</head>

<body class="font-sans antialiased">
    {{-- Ekuivalen persis output directive @inertia (Inertia Directive::compile),
         dengan placeholder sebagai CHILD di dalam elemen root #app (id="app" dan
         atribut data-page dipertahankan). Cabang SSR & script-element dipertahankan;
         placeholder tidak perlu pada cabang SSR karena body SSR sudah berisi konten.
         React createRoot menggantikan seluruh isi #app saat render pertama. --}}
    @php
        if (!isset($__inertiaSsrDispatched)) {
            $__inertiaSsrDispatched = true;
            $__inertiaSsrResponse = app(\Inertia\Ssr\Gateway::class)->dispatch($page);
        }
    @endphp

    @if($__inertiaSsrResponse)
        {!! $__inertiaSsrResponse->body !!}
    @elseif(config('inertia.use_script_element_for_initial_page'))
        <script data-page="app" type="application/json">{!! json_encode($page, JSON_HEX_TAG) !!}</script>
        <div id="app">
            <div class="flz-boot" style="text-align:center;padding-top:18vh;" role="status" aria-live="polite">
                <div class="flz-boot__spinner" aria-hidden="true"></div>
                <div class="flz-boot__text">Memuat Flazpedia...</div>
            </div>
        </div>
    @else
        <div id="app" data-page="{{ json_encode($page) }}">
            <div class="flz-boot" style="text-align:center;padding-top:18vh;" role="status" aria-live="polite">
                <div class="flz-boot__spinner" aria-hidden="true"></div>
                <div class="flz-boot__text">Memuat Flazpedia...</div>
            </div>
        </div>
    @endif
</body>

</html>
