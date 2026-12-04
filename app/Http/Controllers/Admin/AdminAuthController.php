<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Identity\Models\AdminAuditLog;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Support\AdminTwoFactor;
use App\Domain\Identity\Support\SuperAdmin;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Yönetim girişi: `/yonetim/giris` → (ilk seferde kurulum) → kod → panel.
 *
 * Satıcı girişinden AYRI bir kapıdır: yalnız süper admin listesindeki,
 * e-postası doğrulanmış hesap girer ve iki adımlı doğrulama ZORUNLUDUR.
 * Listede olmayan biri doğru parolayla gelse de oturum açılmaz ve aynı
 * genel hata gösterilir (hangi adresin yönetici olduğu sızmasın).
 */
final class AdminAuthController extends Controller
{
    private const MAX_ATTEMPTS = 5;

    private const DECAY_SECONDS = 900;

    public function showLogin(Request $request): InertiaResponse|RedirectResponse
    {
        $user = $request->user();

        if ($user instanceof User && SuperAdmin::is($user)) {
            return redirect()->route(AdminTwoFactor::isEnabled($user) ? 'yonetim.challenge' : 'yonetim.setup');
        }

        return Inertia::render('Admin/Auth/Login');
    }

    public function login(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ]);

        $key = 'yonetim-login:'.$request->ip();

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            throw ValidationException::withMessages([
                'email' => __('Çok fazla deneme. :seconds saniye sonra tekrar dene.', ['seconds' => RateLimiter::availableIn($key)]),
            ]);
        }

        if (! Auth::validate($validated)) {
            RateLimiter::hit($key, self::DECAY_SECONDS);
            AdminAuditLog::record(AdminAuditLog::LOGIN_FAILED, $request, email: $validated['email']);

            throw ValidationException::withMessages(['email' => __('Bu bilgilerle giriş yapılamadı.')]);
        }

        /** @var User $user */
        $user = User::query()->where('email', $validated['email'])->firstOrFail();

        if (! SuperAdmin::is($user)) {
            RateLimiter::hit($key, self::DECAY_SECONDS);
            AdminAuditLog::record(AdminAuditLog::LOGIN_REJECTED, $request, $user);

            throw ValidationException::withMessages(['email' => __('Bu bilgilerle giriş yapılamadı.')]);
        }

        RateLimiter::clear($key);
        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->route(AdminTwoFactor::isEnabled($user) ? 'yonetim.challenge' : 'yonetim.setup');
    }

    public function showSetup(Request $request): InertiaResponse|RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (AdminTwoFactor::isEnabled($user)) {
            return redirect()->route('yonetim.challenge');
        }

        $secret = AdminTwoFactor::pendingSecret($request);

        return Inertia::render('Admin/Auth/Setup', [
            'qrSvg' => AdminTwoFactor::qrSvg($secret, $user->email),
            // Kamerası olmayan için elle yazılacak sır, dörderli gruplar.
            'secret' => trim(chunk_split($secret, 4, ' ')),
            'email' => $user->email,
        ]);
    }

    public function confirmSetup(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (AdminTwoFactor::isEnabled($user)) {
            return redirect()->route('yonetim.challenge');
        }

        $request->validate(['code' => ['required', 'string']]);

        $codes = AdminTwoFactor::confirm($request, $user, (string) $request->input('code'));

        if ($codes === null) {
            throw ValidationException::withMessages(['code' => __('Kod doğru değil. Uygulamadaki güncel kodu yaz.')]);
        }

        AdminAuditLog::record(AdminAuditLog::TWO_FACTOR_ENABLED, $request, $user);
        AdminTwoFactor::markPassed($request, $user);

        return redirect()->route('yonetim.recovery-codes')->with('recoveryCodes', $codes);
    }

    /** Kurtarma kodları YALNIZ kurulumdan hemen sonra, bir kez gösterilir. */
    public function recoveryCodes(Request $request): InertiaResponse|RedirectResponse
    {
        $codes = $request->session()->get('recoveryCodes');

        if (! is_array($codes)) {
            return redirect()->route('admin.dashboard');
        }

        return Inertia::render('Admin/Auth/RecoveryCodes', ['codes' => $codes]);
    }

    public function showChallenge(Request $request): InertiaResponse|RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (! AdminTwoFactor::isEnabled($user)) {
            return redirect()->route('yonetim.setup');
        }

        if (AdminTwoFactor::passed($request, $user)) {
            return redirect()->intended(route('admin.dashboard'));
        }

        return Inertia::render('Admin/Auth/Challenge', [
            'email' => $user->email,
            'recoveryLeft' => AdminTwoFactor::remainingRecoveryCodes($user),
        ]);
    }

    public function challenge(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $request->validate([
            'code' => ['nullable', 'string', 'max:20'],
            'recovery_code' => ['nullable', 'string', 'max:20'],
        ]);

        $key = 'yonetim-2fa:'.$user->id;

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            throw ValidationException::withMessages([
                'code' => __('Çok fazla deneme. :seconds saniye sonra tekrar dene.', ['seconds' => RateLimiter::availableIn($key)]),
            ]);
        }

        $recovery = trim((string) $request->input('recovery_code', ''));
        $ok = $recovery !== ''
            ? AdminTwoFactor::useRecoveryCode($user, $recovery)
            : AdminTwoFactor::verifyCode($user, (string) $request->input('code', ''));

        if (! $ok) {
            RateLimiter::hit($key, self::DECAY_SECONDS);
            AdminAuditLog::record(AdminAuditLog::TWO_FACTOR_FAILED, $request, $user, meta: ['recovery' => $recovery !== '']);

            throw ValidationException::withMessages([
                $recovery !== '' ? 'recovery_code' : 'code' => __('Kod doğru değil.'),
            ]);
        }

        RateLimiter::clear($key);
        AdminAuditLog::record(
            $recovery !== '' ? AdminAuditLog::RECOVERY_CODE_USED : AdminAuditLog::TWO_FACTOR_PASSED,
            $request,
            $user,
            meta: $recovery !== '' ? ['left' => AdminTwoFactor::remainingRecoveryCodes($user)] : [],
        );
        AdminTwoFactor::markPassed($request, $user);

        return redirect()->intended(route('admin.dashboard'));
    }

    public function logout(Request $request): RedirectResponse
    {
        $user = $request->user();

        if ($user instanceof User) {
            AdminAuditLog::record(AdminAuditLog::LOGOUT, $request, $user);
        }

        AdminTwoFactor::forget($request);
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('yonetim.login');
    }
}
