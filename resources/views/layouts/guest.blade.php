<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ config('app.name', 'OrtoTraceability') }}</title>
    <link rel="icon" type="image/svg+xml" href="{{ asset('images/brand/icon.svg') }}">
    <script>
        (function () {
            try {
                if (localStorage.getItem('orto_theme') === 'dark') {
                    document.documentElement.classList.add('dark');
                }
            } catch (e) {}
        })();
    </script>
    <!-- Tailwind CSS -->
    <script src="https://cdn.tailwindcss.com"></script>
    <!-- Inter Font -->
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <script>
        tailwind.config = {
            darkMode: 'class',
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
        body { font-family: 'Inter', sans-serif; background-color: #F8FAFC; color: #0F172A; transition: background-color 0.25s, color 0.25s; }
        html.dark body { background-color: #0B1323; color: #F1F5F9; }
        html.dark .bg-white { background-color: #111D30 !important; }
        html.dark .border-border { border-color: #20324B !important; }
        html.dark .text-text-primary { color: #F1F5F9 !important; }
        html.dark .text-text-secondary { color: #94A3B8 !important; }
        html.dark label { color: #CBD5E1 !important; }
        html.dark input { background-color: #0B1323 !important; color: #F1F5F9 !important; border-color: #263B58 !important; }
    </style>
</head>
<body class="antialiased">
    <div class="fixed top-4 right-4 z-10 flex items-center gap-2">
        <button type="button" id="guest-theme-toggle"
                class="flex items-center gap-1.5 px-3 py-1.5 rounded-xl border border-border bg-white text-xs font-semibold text-text-secondary hover:text-text-primary shadow-sm transition">
            <span aria-hidden="true">◐</span>
            <span id="guest-theme-label">{{ __('Dark mode') }}</span>
        </button>
        <form method="POST" action="{{ route('preferences.locale') }}">
            @csrf
            <input type="hidden" name="locale" value="{{ app()->getLocale() === 'en' ? 'pt_BR' : 'en' }}">
            <button type="submit"
                    class="px-3 py-1.5 rounded-xl border border-border bg-white text-xs font-bold text-text-primary shadow-sm hover:border-primary transition">
                {{ app()->getLocale() === 'en' ? 'PT' : 'EN' }}
            </button>
        </form>
    </div>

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

        <p class="mt-8 text-xs text-text-secondary uppercase tracking-widest font-bold opacity-60">
            {{ __('General Hospital • Quality & Traceability') }}
        </p>
    </div>

    <script src="{{ asset('js/particle-logo.js') }}"></script>
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const isDarkInitially = document.documentElement.classList.contains('dark');
            let particleInstance = null;
            if (typeof window.initOrtoParticleLogo === 'function') {
                particleInstance = window.initOrtoParticleLogo('login-particle-logo', 'login-logo-fallback', {
                    density: 2,
                    dark: isDarkInitially
                });
            }

            const btn = document.getElementById('guest-theme-toggle');
            const label = document.getElementById('guest-theme-label');
            const darkLabel = @json(__('Dark mode'));
            const lightLabel = @json(__('Light mode'));

            function syncGuestTheme() {
                const isDark = document.documentElement.classList.contains('dark');
                if (label) label.textContent = isDark ? lightLabel : darkLabel;
                if (particleInstance && typeof particleInstance.setTheme === 'function') {
                    particleInstance.setTheme(isDark);
                }
            }
            syncGuestTheme();

            if (btn) {
                btn.addEventListener('click', function () {
                    const isDark = document.documentElement.classList.toggle('dark');
                    try { localStorage.setItem('orto_theme', isDark ? 'dark' : 'light'); } catch (e) {}
                    syncGuestTheme();
                });
            }
        });
    </script>
</body>
</html>
