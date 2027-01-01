<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `/index.php/fiyatlar` → `/fiyatlar` (301).
 *
 * Sunucu iki adresi de aynı uygulamaya verir; yönlendirilmezse tanıtım
 * sayfasının kendi kendini gösteren ikinci bir kopyası dizine girebilir
 * (canlıda ölçüldü: 200 ve canonical'ı da index.php'li).
 */
final class RedirectIndexPhp
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethodSafe() && str_ends_with($request->getBaseUrl(), '/index.php')) {
            $query = $request->getQueryString();

            return redirect()->away($request->getSchemeAndHttpHost().$request->getPathInfo().($query === null ? '' : '?'.$query), 301);
        }

        return $next($request);
    }
}
