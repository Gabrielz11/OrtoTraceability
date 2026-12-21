<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

class SetLocale
{
    public const SUPPORTED_LOCALES = ['pt_BR', 'en'];

    public function handle(Request $request, Closure $next): Response
    {
        $locale = $request->session()->get('locale', 'pt_BR');
        if (!in_array($locale, self::SUPPORTED_LOCALES, true)) {
            $locale = 'pt_BR';
        }

        App::setLocale($locale);

        return $next($request);
    }
}
