<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ config('app.name', 'OrtoTraceability') }}</title>
    <link rel="icon" type="image/svg+xml" href="{{ asset('images/brand/icon.svg') }}">
    <!-- Tailwind CSS -->
    <script src="https://cdn.tailwindcss.com"></script>
    <!-- Inter Font -->
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    colors: {
                        primary: '#2563EB',
                        'primary-light': '#DBEAFE',
                        surface: '#F8FAFC',
                        border: '#E2E8F0',
                        success: '#16A34A',
                        warning: '#F59E0B',
                        danger: '#DC2626',
                        'text-primary': '#0F172A',
                        'text-secondary': '#475569',
                    },
                    fontFamily: {
                        sans: ['Inter', 'sans-serif'],
                    },
                    borderRadius: {
                        '2xl': '1rem',
                    }
                }
            }
        }
    </script>
    <style>
        body { font-family: 'Inter', sans-serif; background-color: #F8FAFC; color: #0F172A; }
    </style>
</head>
<body class="antialiased">
    <div class="min-h-screen flex flex-col sm:justify-center items-center pt-6 sm:pt-0">
        <div class="mb-5 flex flex-col items-center gap-1">
            <div class="relative w-48 h-48 flex items-center justify-center">
                <img id="login-logo-fallback"
                     src="{{ asset('images/brand/icon.svg') }}"
                     alt="OrtoTraceability"
                     class="w-36 h-36 pointer-events-none select-none">
                <canvas id="login-particle-logo"
                        class="absolute inset-0 w-full h-full cursor-pointer"
                        role="img"
                        title="Clique para repetir a animação"
                        aria-label="Símbolo interativo do OrtoTraceability em partículas"></canvas>
            </div>
            <div class="text-3xl tracking-tight text-text-primary select-none -mt-2">
                <span class="font-normal">Orto</span><span class="font-bold">Traceability</span>
            </div>
        </div>

        <div class="w-full sm:max-w-md px-10 py-12 bg-white border border-border shadow-2xl rounded-2xl">
            {{ $slot }}
        </div>
        
        <p class="mt-8 text-xs text-text-secondary uppercase tracking-widest font-bold opacity-50">Hospital Geral • Qualidade & Rastreabilidade</p>
    </div>

    <script src="{{ asset('js/particle-logo.js') }}"></script>
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            if (typeof window.initOrtoParticleLogo === 'function') {
                window.initOrtoParticleLogo('login-particle-logo', 'login-logo-fallback', { density: 2 });
            }
        });
    </script>
</body>
</html>
