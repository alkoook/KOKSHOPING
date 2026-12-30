<?php

namespace App\Http\Middleware;

use App\Services\StorefrontSettings;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

class SetApplicationLocale
{
    /** @var list<string> */
    private const SUPPORTED_LOCALES = ['ar', 'en'];

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (config('kokshoping.installation') === 'master') {
            App::setLocale('ar');

            return $next($request);
        }

        $settings = app(StorefrontSettings::class);
        $locale = null;

        foreach ([
            $request->user()?->locale,
            $request->session()->get('locale'),
            $settings->get('locale.default'),
            config('app.locale'),
        ] as $candidate) {
            if (is_string($candidate) && in_array($candidate, self::SUPPORTED_LOCALES, true)) {
                $locale = $candidate;
                break;
            }
        }

        if ($locale !== null) {
            App::setLocale($locale);
        }

        return $next($request);
    }
}
