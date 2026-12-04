<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Identity\Models\User;
use App\Domain\Identity\Support\AdminTwoFactor;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Yönetim ekranlarının kapısı — `can:superAdmin`'den SONRA çalışır.
 *
 * İki adımlı doğrulama kurulmamışsa kurulum ekranına, kurulmuş ama bu
 * oturumda (ya da süresi içinde) kod girilmemişse kod ekranına yönlendirir.
 * Yönetim için iki adımlı doğrulama İSTEĞE BAĞLI DEĞİLDİR.
 */
final class EnsureAdminTwoFactor
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return redirect()->route('yonetim.login');
        }

        if (! AdminTwoFactor::isEnabled($user)) {
            return redirect()->route('yonetim.setup');
        }

        if (! AdminTwoFactor::passed($request, $user)) {
            if ($request->isMethod('GET')) {
                $request->session()->put('url.intended', $request->fullUrl());
            }

            return redirect()->route('yonetim.challenge');
        }

        return $next($request);
    }
}
