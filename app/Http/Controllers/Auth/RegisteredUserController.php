<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Domain\Billing\Support\PartnerDiscount;
use App\Domain\Identity\Actions\AcceptInvitation;
use App\Domain\Identity\Actions\CreateTenant;
use App\Domain\Identity\Actions\SendWelcomeMail;
use App\Domain\Identity\Models\User;
use App\Http\Controllers\Controller;
use App\Http\Controllers\InvitationController;
use App\Http\Controllers\PeaksiteInstallController;
use App\Http\Controllers\ShopifyInstallController;
use App\Support\Security\FormShield;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Kayıt — kullanıcı ve ilk kiracı birlikte doğar.
 *
 * Mimari Karar Dokümanı v2.2 · §13 · faz 1.1.
 *
 * KULLANICI VE KİRACI TEK TRANSACTION'DA:
 *   Kullanıcı yaratılıp kiracı yaratılamazsa ortada kiracısız bir hesap
 *   kalırdı; o hesap panele giremez ve kayıt da tekrarlanamaz (e-posta
 *   tekil). İkisi birlikte ya olur ya olmaz.
 *
 * Varsayılan depoyu `CreateTenant` garanti eder — "en az bir varsayılan
 * depo" kuralı DB kısıtıyla zorlanmaz, o action ile sağlanır (§5).
 *
 * BOT KALKANI (Kasım 2026): kayıt, yazılan adrese doğrulama postası
 * gönderir; botlar yabancıların adresiyle kayıt açıp postamızı onlara
 * göndertiyordu. Davetle ve Shopify'dan gelen kayıt da AYNI formdan geçer,
 * kalkan onları ayırmaz. Gerekçe ve katmanlar `FormShield`'da.
 */
final class RegisteredUserController extends Controller
{
    public function create(Request $request): InertiaResponse
    {
        $invitation = InvitationController::pending($request);

        return Inertia::render('Auth/Register', [
            'formStamp' => FormShield::stamp('register'),
            'shopifyInstall' => self::shopifyPrefill($request),
            'peaksiteInstall' => self::peaksitePrefill($request),
            // S7 · davetle gelen: e-posta sabit, firma SORULMAZ.
            'invitation' => $invitation === null ? null : [
                'email' => $invitation['email'],
                'tenant' => $invitation['tenant'],
            ],
        ]);
    }

    /**
     * Shopify'dan kuruluyorsa form mağaza bilgisiyle dolu gelir (satıcı
     * adres ya da şirket adı yazmaz). Anahtar ve sır GÖNDERİLMEZ.
     *
     * @return array{shop: string, name: ?string, email: ?string}|null
     */
    public static function shopifyPrefill(Request $request): ?array
    {
        $pending = ShopifyInstallController::pending($request);

        return $pending === null ? null : [
            'shop' => $pending['shop'],
            'name' => $pending['name'],
            'email' => $pending['email'],
        ];
    }

    /**
     * Peaksite'tan kuruluyorsa form mağaza bilgisiyle dolu gelir ve ortaklık
     * indirimi söylenir. Anahtar GÖNDERİLMEZ. E-posta Shopify'daki gibi
     * doğrulanmış SAYILMAZ: Peaksite mağaza iletişim adresini doğrulamaz.
     *
     * @return array{shop: string, name: ?string, email: ?string, discountPercent: int}|null
     */
    public static function peaksitePrefill(Request $request): ?array
    {
        $pending = PeaksiteInstallController::pending($request);

        return $pending === null ? null : [
            'shop' => $pending['shop'],
            'name' => $pending['name'],
            'email' => $pending['email'],
            'discountPercent' => PartnerDiscount::percentFor(PeaksiteInstallController::CHANNEL),
        ];
    }

    public function store(Request $request, AcceptInvitation $accept): RedirectResponse
    {
        // Kalkan DOĞRULAMADAN ÖNCE: tuzağı dolduran bota "e-posta zaten
        // kayıtlı" gibi bir hata dönseydi form kayıtlı adres sorgulama
        // aracına dönerdi. Bot hiçbir şey yaratmaz, posta gitmez; yanıt
        // gerçek kaydın ardından görülen "e-postanı kontrol et" durumudur.
        if (! FormShield::admit('register', $request)) {
            return redirect()->route('login')
                ->with('success', __('Hesabın oluşturuldu. Doğrulama bağlantısı için e-postanı kontrol et.'));
        }

        // S7 · DAVETLE KAYIT: oturumda geçerli davet varsa ve adres onunla
        // aynıysa yeni firma AÇILMAZ, kullanıcı davet eden ekibe katılır.
        // Firma açılsaydı her davetli boş bir "kendi firmasıyla" doğar ve
        // panel ona önce o boş firmayı gösterirdi.
        $invitation = InvitationController::pending($request);
        $joining = $invitation !== null
            && strcasecmp($invitation['email'], trim((string) $request->input('email'))) === 0;

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'confirmed', Password::defaults()],
            'company' => [$joining ? 'nullable' : 'required', 'string', 'max:255'],
        ]);

        // Doğrulama YARATMADAN ÖNCE biter: yarım kiracı bırakılmaz.
        $user = DB::transaction(function () use ($validated, $request, $joining, $invitation, $accept): User {
            $user = User::create([
                'name' => $validated['name'],
                'email' => $validated['email'],
                'password' => $validated['password'],   // model 'hashed' cast eder
            ]);

            if ($joining) {
                // Kabul adresi doğrulanmış sayar (davet o adrese gitti).
                $accept->run($invitation['token'], $user);
                $request->session()->forget(InvitationController::SESSION_KEY);
                $request->session()->forget('url.intended');
                $request->session()->put('tenant_id', $invitation['tenantId']);

                return $user;
            }

            (new CreateTenant)->run(
                name: $validated['company'],
                owner: $user,
            );

            // SHOPIFY'IN DOĞRULADIĞI ADRES: kurulum sırasında mağaza
            // sahibinin e-postasıyla kayıt olan kullanıcıya doğrulama
            // postası gönderilmez — Shopify o adresi zaten doğruladı.
            // Başka adresle kaydolan normal doğrulamadan geçer.
            $shopEmail = self::shopifyPrefill($request)['email'] ?? null;

            if ($shopEmail !== null && strcasecmp($shopEmail, $validated['email']) === 0) {
                $user->markEmailAsVerified();
            }

            return $user;
        });

        event(new Registered($user));

        // Shopify'ın doğruladığı adresle gelen sahip `Verified` olayı
        // görmez (markEmailAsVerified olay atmaz); hoş geldini burada alır.
        app(SendWelcomeMail::class)($user);

        Auth::login($user);

        $request->session()->regenerate();

        return redirect()->intended(route('dashboard'));
    }
}
