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
        .flz-boot { min-height: 100vh; min-height: 100dvh; display: flex; align-items: center; justify-content: center; padding: 24px; box-sizing: border-box; }
        .flz-boot__icon { width: 56px; height: 56px; margin: 0 auto; display: block; object-fit: contain; animation: flz-boot-pulse 1.2s ease-in-out infinite; }
        @keyframes flz-boot-pulse {
            0%, 100% { transform: scale(0.88); opacity: 0.65; }
            50% { transform: scale(1); opacity: 1; }
        }
        @media (prefers-reduced-motion: reduce) {
            .flz-boot__icon { animation: none; }
        }
    </style>

    <script src="/assets/js/analytics-widget.js" defer></script>
    {{-- Tag tambahan owner (tags_header) dirender RAW sengaja karena
         sumbernya setting owner di website_config (parity CI); komponen
         admin dikecualikan sehingga variabelnya kosong di area admin. --}}
    {!! $websiteTags['header'] ?? '' !!}
</head>

<body class="font-sans antialiased">
    {{-- Tag tambahan owner (tags_body) dirender RAW sengaja karena
         sumbernya setting owner di website_config (parity CI); komponen
         admin dikecualikan sehingga variabelnya kosong di area admin. --}}
    {!! $websiteTags['body'] ?? '' !!}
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
            <div class="flz-boot" role="status" aria-live="polite" aria-label="Memuat Flazpedia...">
                <img class="flz-boot__icon" src="/images/brand/22acf6c76c5e684688e5e7881fbee140.png" alt="" width="56" height="56">
            </div>
        </div>
    @else
        <div id="app" data-page="{{ json_encode($page) }}">
            <div class="flz-boot" role="status" aria-live="polite" aria-label="Memuat Flazpedia...">
                <img class="flz-boot__icon" src="/images/brand/22acf6c76c5e684688e5e7881fbee140.png" alt="" width="56" height="56">
            </div>
        </div>
    @endif
</body>

</html>
