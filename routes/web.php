<?php

declare(strict_types=1);

use App\Http\Controllers\Admin\AdminAuditController;
use App\Http\Controllers\Admin\AdminAuthController;
use App\Http\Controllers\Admin\AdminChannelController;
use App\Http\Controllers\Admin\AdminController;
use App\Http\Controllers\Admin\AdminOrderController;
use App\Http\Controllers\Admin\AdminPaymentController;
use App\Http\Controllers\AiSuggestionController;
use App\Http\Controllers\AmazonOAuthController;
use App\Http\Controllers\ApprovalController;
use App\Http\Controllers\Auth\EmailVerificationController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Auth\RegisteredUserController;
use App\Http\Controllers\Auth\SessionController;
use App\Http\Controllers\BillingController;
use App\Http\Controllers\BulkEditController;
use App\Http\Controllers\BundleController;
use App\Http\Controllers\CarrierShipmentController;
use App\Http\Controllers\CategoryMappingController;
use App\Http\Controllers\ChannelConnectionController;
use App\Http\Controllers\ChannelPricingController;
use App\Http\Controllers\ChannelSettingsController;
use App\Http\Controllers\ChargeRuleController;
use App\Http\Controllers\ContactMessageController;
use App\Http\Controllers\ContributionReportController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DemoLoginController;
use App\Http\Controllers\EbayOAuthController;
use App\Http\Controllers\EtsyOAuthController;
use App\Http\Controllers\FulfillmentController;
use App\Http\Controllers\HelpController;
use App\Http\Controllers\IdeasoftOAuthController;
use App\Http\Controllers\InventoryController;
use App\Http\Controllers\InvitationController;
use App\Http\Controllers\InvoiceLinkController;
use App\Http\Controllers\InvoiceSettingsController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\MetricsController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\OttoOAuthController;
use App\Http\Controllers\OversellReportController;
use App\Http\Controllers\PeaksiteInstallController;
use App\Http\Controllers\PriceCampaignController;
use App\Http\Controllers\PricingReportController;
use App\Http\Controllers\ProductChannelController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProductImportController;
use App\Http\Controllers\ProductInlineController;
use App\Http\Controllers\ProfitReportController;
use App\Http\Controllers\QuestionController;
use App\Http\Controllers\ReconciliationController;
use App\Http\Controllers\ReturnController;
use App\Http\Controllers\ShippingSettingsController;
use App\Http\Controllers\ShopifyInstallController;
use App\Http\Controllers\ShopifyOAuthController;
use App\Http\Controllers\SiteController;
use App\Http\Controllers\SmsSettingsController;
use App\Http\Controllers\StockForecastController;
use App\Http\Controllers\SupplierSourceController;
use App\Http\Controllers\SyncFailureController;
use App\Http\Controllers\TeamController;
use App\Http\Controllers\TenantSwitchController;
use App\Http\Controllers\VariantCostController;
use App\Http\Controllers\WooAuthController;
use App\Http\Middleware\EnsureCarrierShippingEnabled;
use App\Http\Middleware\EnsureSmsEnabled;
use App\Http\Middleware\RedirectIndexPhp;
use App\Http\Middleware\SetLocale;
use App\Support\Site\SiteText;
use App\Support\Site\SiteUrl;
use Illuminate\Support\Facades\Route;

/*
| Panel rotaları.
|
| Mimari Karar Dokümanı v2.2 · §13 · faz 1.1.
|
| KİRACI BAĞLAMI AYRI ARA KATMANDA (`tenant`):
|   Giriş ve kayıt rotaları kiracısızdır; bağlam kurmaya çalışmak onları
|   kendi üzerlerine yönlendirirdi. Bağlam yalnızca panel rotalarında kurulur
|   ve istek bitince bırakılır.
*/

// ─────────────────────────────────────────────────────────── fatura bağlantısı

// S6 · Pazaryerinin alıcıya gösterdiği kalıcı fatura adresi — OTURUMSUZ.
// PDF bizde durmaz; taze Paraşüt adresine yönlendirir. Token biçimi
// denetleyicide sınanır (yanlış biçim de aynı açıklayıcı 404'ü alsın).
Route::get('/f/{token}.pdf', [InvoiceLinkController::class, 'show'])
    ->where('token', '[A-Za-z0-9]{1,128}')
    ->middleware('throttle:invoice-link')
    ->name('invoices.public');

// ─────────────────────────────────────────────────────────── misafir

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [SessionController::class, 'create'])->name('login');
    Route::post('/login', [SessionController::class, 'store']);

    Route::get('/register', [RegisteredUserController::class, 'create'])->name('register');
    Route::post('/register', [RegisteredUserController::class, 'store'])->middleware('throttle:register');

    // Parola sıfırlama (B4). Yanıt e-postanın kayıtlı olup olmadığını
    // SÖYLEMEZ — gerekçe denetleyicide.
    Route::get('/forgot-password', [PasswordResetController::class, 'request'])->name('password.request');
    Route::post('/forgot-password', [PasswordResetController::class, 'email'])
        ->middleware('throttle:password-reset')
        ->name('password.email');
    Route::get('/reset-password/{token}', [PasswordResetController::class, 'edit'])->name('password.reset');
    Route::post('/reset-password', [PasswordResetController::class, 'update'])
        ->middleware('throttle:password-reset')
        ->name('password.update');
});

// ─────────────────────────────────────────────────────────── e-posta doğrulama
//
// Giriş yapmış ama doğrulamamış kullanıcı YALNIZ bu rotaları görür (B4).
Route::middleware('auth')->group(function (): void {
    Route::get('/email/verify', [EmailVerificationController::class, 'notice'])->name('verification.notice');
    Route::get('/email/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])
        ->middleware(['signed', 'throttle:6,1'])
        ->name('verification.verify');
    Route::post('/email/verification-notification', [EmailVerificationController::class, 'resend'])
        ->middleware('throttle:6,1')
        ->name('verification.send');
});

// ─────────────────────────────────────────────────────────── tanıtım sitesi

// Herkese açık: reklamdan gelen satıcı önce ürünü görür, sonra kayıt olur.
// Giriş yapmış kullanıcı da görebilir (sayfada "Panele git" düğmesi var).
//
// BLADE İLE SUNUCUDA ÜRETİLİR, Inertia DEĞİL: arama motoru ve sosyal
// önizleme botu sayfayı JavaScript çalıştırmadan okur. Panel Inertia
// kalır; giriş arkasındaki ekranın dizine girmesi zaten istenmez.
// Panel dili (TR/EN) — giriş öncesi de seçilebilir (giriş/kayıt ekranları).
Route::post('/locale', LocaleController::class)->name('locale.update');

// Tanıtım sitesi Türkçe yazıldı; tarayıcı diline göre dil değiştirilseydi
// Türkçe metnin içinde İngilizce tarih/ay adı basılırdı (blog).
//
// Üç dil (1 Oca 2027): sayfaların adresi ve adı `SiteUrl::PAGES`'ten; dil
// rotanın varsayılan parametresidir. Tarayıcı diline ya da IP'ye göre
// yönlendirme YOK, ziyaretçi dili seçiciden değiştirir.
Route::controller(SiteController::class)->middleware(RedirectIndexPhp::class)->withoutMiddleware(SetLocale::class)->group(function (): void {
    foreach (SiteUrl::PAGES as $key => $page) {
        foreach (array_intersect_key($page, array_flip(SiteText::LANGS)) as $lang => $path) {
            $route = Route::get($path, $page['action'])->name(SiteUrl::routeName($key, $lang))
                ->where(['channel' => '[a-z0-9-]+', 'slug' => '[a-z0-9-]+'])
                ->defaults('lang', $lang);

            if ($page['action'] === 'guide') {
                $route->defaults('guide', $key);
            }
        }
    }

    // Yalnız Türkçe: blog, yardım kılavuzu ve yasal metinler.
    Route::get('/blog', 'blogIndex')->name('site.blog');
    Route::get('/blog/{slug}', 'blogShow')->where('slug', '[a-z0-9-]+')->name('site.blog.show');
    Route::get('/yasal/{page}', 'legal')->where('page', '[a-z0-9-]+')->name('site.legal');
    Route::get('/yardim', 'helpIndex')->name('site.help');
    Route::get('/yardim/{channel}', 'helpChannel')->where('channel', '[a-z0-9-]+')->name('site.help.channel');
    Route::get('/sitemap.xml', 'sitemap')->name('site.sitemap');
});

// İletişim formu (site sprint 1). Dil ara katmanı yok: hata mesajları
// formun sayfasının dilinde, rotanın `lang` varsayılanından. Bot kalkanı
// denetleyicide (FormShield).
foreach (SiteText::LANGS as $lang) {
    Route::post(SiteUrl::PAGES['contact'][$lang], [ContactMessageController::class, 'store'])
        ->withoutMiddleware(SetLocale::class)
        ->middleware('throttle:contact')
        ->defaults('lang', $lang)
        ->name(SiteUrl::routeName('contact', $lang).'.store');
}

// ─────────────────────────────────────────────────────────── Shopify kurulumu
//
// Shopify'dan BAŞLAYAN kurulum (App URL). Oturum/kiracı İSTEMEZ: satıcının
// henüz hesabı olmayabilir. Gerekçe ve sıra `ShopifyInstallController`'da.
// Uygulama ayarlarında: App URL = https://APP_DOMAIN/shopify, izinli
// yönlendirmeler = /channels/shopify/callback VE /shopify/auth/callback.
Route::get('/shopify', [ShopifyInstallController::class, 'launch'])->name('shopify.install.launch');
Route::get('/shopify/auth/callback', [ShopifyInstallController::class, 'callback'])->name('shopify.install.callback');

// ─────────────────────────────────────────────────────────── Peaksite kurulumu
//
// Peaksite'tan BAŞLAYAN kurulum ("Peaksite Pazaryeri" uygulaması). Oturum/
// kiracı İSTEMEZ. Peaksite Partners'ta: App URL = https://APP_DOMAIN/peaksite,
// yönlendirme = /peaksite/auth/callback. Gerekçe `PeaksiteInstallController`'da.
Route::get('/peaksite', [PeaksiteInstallController::class, 'launch'])->name('peaksite.install.launch');
Route::get('/peaksite/auth/callback', [PeaksiteInstallController::class, 'callback'])->name('peaksite.install.callback');

// ─────────────────────────────────────────────────────────── panel

// `verified`: doğrulanmamış hesap panele giremez (B4) — gerekçe
// EmailVerificationController'da.
// S7 · ekip daveti bağlantısı. Kiracı grubunun DIŞINDA: davet edilen henüz
// üye değil, çoğu zaman hesabı bile yok. İmzalı + süreli; içindeki belirteç
// ayrıca veritabanındaki özetle doğrulanır (`AcceptInvitation`).
Route::get('/invitations/{token}', [InvitationController::class, 'show'])
    ->middleware(['signed:relative', 'throttle:30,1'])
    ->name('invitations.show');

// SÜPER ADMIN — platformu işleten. `tenant` ara katmanı YOK (yönetici tüm
// kiracıların üstünde); yetki `can:superAdmin` (sunucu ayarındaki e-posta
// listesi, `SuperAdmin`). Yetkisiz kullanıcı 403 alır.
// S12 · salt okunur demo paneli — tek tık (DemoAccount).
Route::get('/demo', DemoLoginController::class)
    ->middleware('throttle:20,1')
    ->name('demo');

// YÖNETİM GİRİŞİ — satıcı girişinden ayrı kapı, iki adımlı doğrulama zorunlu
// (AdminAuthController). Giriş formu misafire açık; kurulum ve kod adımı
// yalnız süper admin oturumuna.
Route::prefix('yonetim')->group(function (): void {
    Route::get('/giris', [AdminAuthController::class, 'showLogin'])->name('yonetim.login');
    Route::post('/giris', [AdminAuthController::class, 'login'])->middleware('throttle:20,1');

    Route::middleware(['auth', 'can:superAdmin'])->group(function (): void {
        Route::get('/kurulum', [AdminAuthController::class, 'showSetup'])->name('yonetim.setup');
        Route::post('/kurulum', [AdminAuthController::class, 'confirmSetup'])->middleware('throttle:20,1');
        Route::get('/dogrula', [AdminAuthController::class, 'showChallenge'])->name('yonetim.challenge');
        Route::post('/dogrula', [AdminAuthController::class, 'challenge'])->middleware('throttle:20,1');
        Route::get('/kurtarma-kodlari', [AdminAuthController::class, 'recoveryCodes'])->middleware('admin.mfa')->name('yonetim.recovery-codes');
        Route::post('/cikis', [AdminAuthController::class, 'logout'])->name('yonetim.logout');
    });
});

Route::middleware(['auth', 'can:superAdmin', 'admin.mfa'])->prefix('yonetim')->group(function (): void {
    Route::get('/', [AdminController::class, 'dashboard'])->name('admin.dashboard');
    Route::get('/sistem', [AdminController::class, 'health'])->name('admin.health');
    Route::get('/users', [AdminController::class, 'users'])->name('admin.users');
    Route::post('/users/{user}/verification', [AdminController::class, 'resendVerification'])->middleware('throttle:20,1')->name('admin.users.verification');
    Route::get('/siparisler', [AdminOrderController::class, 'index'])->name('admin.orders');
    Route::get('/odemeler', [AdminPaymentController::class, 'index'])->name('admin.payments');
    Route::get('/denetim', [AdminAuditController::class, 'index'])->name('admin.audit');
    Route::get('/kanallar', [AdminChannelController::class, 'index'])->name('admin.channels');
    Route::get('/kanallar/{connection}', [AdminChannelController::class, 'show'])->name('admin.channels.show');
    Route::get('/tenants', [AdminController::class, 'tenants'])->name('admin.tenants');
    Route::get('/tenants/{tenant}', [AdminController::class, 'showTenant'])->name('admin.tenants.show');
    Route::post('/tenants/{tenant}/plan', [AdminController::class, 'assignPlan'])->name('admin.tenants.plan');
    Route::post('/tenants/{tenant}/refund-guarantee', [AdminController::class, 'refundGuarantee'])->name('admin.tenants.refund');
    Route::get('/plans', [AdminController::class, 'plans'])->name('admin.plans');
    Route::get('/certification', [AdminController::class, 'certification'])->name('admin.certification');
    Route::get('/contact-messages', [AdminController::class, 'contactMessages'])->name('admin.contact-messages');
    Route::post('/plans', [AdminController::class, 'storePlan'])->name('admin.plans.store');
});

// Eski `/admin` adresleri (yer imleri) yeni yere gider.
Route::get('/admin/{path?}', fn (?string $path = null) => redirect('/yonetim'.($path === null ? '' : '/'.$path), 301))
    ->where('path', '.*');

// S7 · `tenant.can` — her rota `RoutePermissions` tablosundaki yetkiyi
// ister; tabloda olmayan rota 403 (varsayılan kapalı).
Route::middleware(['auth', 'verified', 'tenant', 'tenant.can'])->group(function (): void {
    // Panel `/panel`'de; `/` herkese açık tanıtım sitesidir (SiteController).
    Route::get('/panel', DashboardController::class)->name('dashboard');

    // Kanal bağlama akışı (§13 · faz 1.4). Sağlık kontrolü POST'tur:
    // yan etkisi var (durum yazar) ve GET olsaydı tarayıcı ön yüklemesi
    // kanala habersiz istek atardı.
    Route::get('/channels', [ChannelConnectionController::class, 'index'])->name('channels.index');
    Route::get('/channels/create', [ChannelConnectionController::class, 'create'])->name('channels.create');
    Route::post('/channels', [ChannelConnectionController::class, 'store'])->name('channels.store');
    Route::post('/channels/{connection}/health', [ChannelConnectionController::class, 'health'])
        ->name('channels.health');
    // ADR-010 · yazma izni (ürün yayını / fiyat / stok) — açık eylem.
    Route::put('/channels/{connection}/outbound', [ChannelConnectionController::class, 'outbound'])
        ->name('channels.outbound');

    // Bağlantı SONRASI kanal ayarları (Etsy beyanları, kargo profili). GET
    // ekranı kanaldan seçenek okur — yan etkisi yoktur, yalnızca okur.
    Route::get('/channels/{connection}/settings', [ChannelSettingsController::class, 'edit'])
        ->name('channels.settings.edit');
    Route::put('/channels/{connection}/settings', [ChannelSettingsController::class, 'update'])
        ->name('channels.settings.update');
    Route::get('/campaigns', [PriceCampaignController::class, 'index'])->name('campaigns.index');
    Route::get('/campaigns/create', [PriceCampaignController::class, 'create'])->name('campaigns.create');
    Route::get('/campaigns/products', [PriceCampaignController::class, 'products'])->name('campaigns.products');
    Route::post('/campaigns', [PriceCampaignController::class, 'store'])->name('campaigns.store');
    Route::post('/campaigns/{campaign}/cancel', [PriceCampaignController::class, 'cancel'])->name('campaigns.cancel');
    Route::get('/channels/{connection}/pricing', [ChannelPricingController::class, 'edit'])
        ->name('channels.pricing.edit');
    Route::put('/channels/{connection}/pricing', [ChannelPricingController::class, 'update'])
        ->name('channels.pricing.update');

    // ETSY OAUTH 2 + PKCE (V3.0 · §11.2 · §19 · P0-10) — projede İLK
    // OAuth akışı ve BİLİNÇLİ olarak `web` grubundadır: webhook
    // rotalarının aksine OTURUM ZORUNLUDUR, çünkü `state` ve
    // `code_verifier` oradan okunur ve kullanıcı kimliği bilinmelidir.
    //
    // Yönlendirme POST'tur: yan etkisi vardır (oturuma tek kullanımlık
    // sır yazar) ve GET olsaydı tarayıcı ön yüklemesi el sıkışmayı
    // habersiz başlatır, satıcının gerçek denemesindeki `state`'i
    // EZERDİ — sağlık kontrolünün POST olma gerekçesinin aynısı.
    // S5 · WooCommerce "uygulamayla bağlan" (resmî /wc-auth/v1/authorize).
    // Başlatma POST (oturum + CSRF); anahtarlar mağaza sunucusundan
    // `webhooks.woocommerce.auth`'a gelir; dönüş GET yalnız bilgi verir.
    Route::post('/channels/woocommerce/authorize', [WooAuthController::class, 'authorize'])
        ->name('channels.woocommerce.authorize');
    Route::get('/channels/woocommerce/return', [WooAuthController::class, 'return'])
        ->name('channels.woocommerce.return');

    Route::post('/channels/{connection}/etsy/authorize', [EtsyOAuthController::class, 'redirect'])
        ->name('channels.etsy.authorize');

    // Callback GET'tir çünkü Etsy satıcının TARAYICISINI buraya yollar;
    // biçimi kanal belirler, biz değil. `state` doğrulaması CSRF'in
    // yerini tutar (P0-10).
    Route::get('/channels/etsy/callback', [EtsyOAuthController::class, 'callback'])
        ->name('channels.etsy.callback');

    // eBay OAUTH 2 (V3.0 · §13.3 · §24 · P0-10) — projedeki İKİNCİ OAuth
    // akışı. İskelet Etsy ile aynıdır ve AYNI gerekçelerle `web`
    // grubundadır; içerik ise dört noktada ayrılır (PKCE YOK · istemci
    // kimliği Basic BAŞLIKTA · gövde form-encoded · `client_id` kasada).
    //
    // ⚠️ CALLBACK ADRESİ eBay'E BU HÂLİYLE VERİLMEZ: kanal `redirect_uri`
    // yerine "RuName" bekler (§13.3) ve gerçek adres eBay panelinde onun
    // altında saklanır. Yani bu rota eBay'in ÇÖZDÜĞÜ hedeftir, gönderdiğimiz
    // değer değildir.
    Route::post('/channels/{connection}/ebay/authorize', [EbayOAuthController::class, 'redirect'])
        ->name('channels.ebay.authorize');

    Route::get('/channels/ebay/callback', [EbayOAuthController::class, 'callback'])
        ->name('channels.ebay.callback');

    // IdeaSoft — mağazanın kendi API kaydı (OAuth 2, authorization code).
    // Dönüş adresi satıcının IdeaSoft panelindeki "Redirect URL" alanıdır.
    Route::post('/channels/{connection}/ideasoft/authorize', [IdeasoftOAuthController::class, 'redirect'])
        ->name('channels.ideasoft.authorize');

    Route::get('/channels/ideasoft/callback', [IdeasoftOAuthController::class, 'callback'])
        ->name('channels.ideasoft.callback');

    // Amazon SP-API — website authorization workflow. Dönüş adresi
    // uygulamada kayıtlı OAuth yönlendirme adresi olmalı:
    // https://APP_DOMAIN/channels/amazon/callback
    Route::post('/channels/{connection}/amazon/authorize', [AmazonOAuthController::class, 'redirect'])
        ->name('channels.amazon.authorize');

    Route::get('/channels/amazon/callback', [AmazonOAuthController::class, 'callback'])
        ->name('channels.amazon.callback');

    // OTTO Market — 34Pazar Service Partner uygulaması. Satıcı uygulamayı
    // OTTO'da kurar; bu akış yalnız kurulum kimliğini (installationId) bulur.
    // Dönüş adresi uygulamada İZİNLİ yönlendirme olarak kayıtlı olmalı:
    // https://APP_DOMAIN/channels/otto/callback
    Route::post('/channels/{connection}/otto/authorize', [OttoOAuthController::class, 'redirect'])
        ->name('channels.otto.authorize');

    Route::get('/channels/otto/callback', [OttoOAuthController::class, 'callback'])
        ->name('channels.otto.callback');

    // Shopify — 34Pazar uygulaması (OAuth, authorization code grant).
    // Etsy ile aynı iskelet ve aynı gerekçeler (POST başlatma, GET dönüş,
    // `state` CSRF'in yerine). Dönüş adresi Shopify uygulamasında İZİNLİ
    // yönlendirme olarak kayıtlı olmalı: https://APP_DOMAIN/channels/shopify/callback
    Route::post('/channels/{connection}/shopify/authorize', [ShopifyOAuthController::class, 'redirect'])
        ->name('channels.shopify.authorize');

    Route::get('/channels/shopify/callback', [ShopifyOAuthController::class, 'callback'])
        ->name('channels.shopify.callback');

    // Shopify'dan başlayan kurulumun son adımı: kiracı bağlamında bağlantı.
    Route::get('/shopify/finish', [ShopifyInstallController::class, 'finish'])->name('shopify.install.finish');

    // Peaksite'tan başlayan kurulumun son adımı (bağlantı + ortaklık indirimi).
    Route::get('/peaksite/finish', [PeaksiteInstallController::class, 'finish'])->name('peaksite.install.finish');

    // Birden fazla depolu mağazada stok konumu seçimi.
    Route::post('/channels/{connection}/shopify/location', [ShopifyOAuthController::class, 'chooseLocation'])
        ->name('channels.shopify.location');

    // Ürün yönetimi (§13 · faz 1.2 · "panelde ürün oluşturma, düzenleme").
    // Açılış stoğu ledger üzerinden girer; içerik düzenlemesi stoğa dokunmaz.
    Route::get('/products', [ProductController::class, 'index'])->name('products.index');
    Route::get('/products/create', [ProductController::class, 'create'])->name('products.create');
    Route::get('/products/bundles/create', [BundleController::class, 'create'])->name('products.bundles.create');
    Route::get('/products/bundles/variants', [BundleController::class, 'variants'])->name('products.bundles.variants');
    Route::post('/products/bundles', [BundleController::class, 'store'])->name('products.bundles.store');
    Route::put('/products/{product}/bundle', [BundleController::class, 'update'])->name('products.bundles.update');
    Route::post('/products', [ProductController::class, 'store'])->name('products.store');

    // S5 · Tedarikçi XML kaynakları (ADR-012). Örnek okuma POST'tur (dışarı
    // istek atar); önizleme/uygulama turu KUYRUĞA koyar, istekte indirmez.
    Route::get('/suppliers', [SupplierSourceController::class, 'index'])->name('suppliers.index');
    Route::get('/suppliers/create', [SupplierSourceController::class, 'create'])->name('suppliers.create');
    Route::post('/suppliers', [SupplierSourceController::class, 'store'])->name('suppliers.store');
    Route::get('/suppliers/{source}', [SupplierSourceController::class, 'edit'])->name('suppliers.edit');
    Route::put('/suppliers/{source}', [SupplierSourceController::class, 'update'])->name('suppliers.update');
    Route::delete('/suppliers/{source}', [SupplierSourceController::class, 'destroy'])->name('suppliers.destroy');
    Route::post('/suppliers/{source}/sample', [SupplierSourceController::class, 'sample'])->name('suppliers.sample');
    Route::post('/suppliers/{source}/preview', [SupplierSourceController::class, 'preview'])->name('suppliers.preview');
    Route::post('/suppliers/{source}/apply', [SupplierSourceController::class, 'apply'])->name('suppliers.apply');
    Route::put('/suppliers/{source}/active', [SupplierSourceController::class, 'activate'])->name('suppliers.activate');
    Route::get('/suppliers/{source}/runs/{run}', [SupplierSourceController::class, 'run'])->name('suppliers.runs.show');

    // Toplu içe aktarma (§13 · Faz 3). Yükleme dosyayı KAYDEDER ve
    // `listing:bulk` kuyruğuna iş atar — istekte işlenseydi 500 satırlık
    // dosya zaman aşımına uğrar, kullanıcı yeniler ve dosya İKİ KEZ
    // işlenirdi.
    //
    // BU ROTA `/products/{product}/edit`'TEN ÖNCE GELİR: sonra gelseydi
    // Laravel `import` kelimesini bir ürün kimliği sanar ve ekran 404
    // verirdi.
    // Toplu maliyet girişi (kâr paneli "Maliyet gir"). `/products/{product}`
    // rotalarından ÖNCE: yoksa `costs` ürün kimliği sanılır.
    Route::get('/products/costs', [VariantCostController::class, 'index'])->name('products.costs.index');
    Route::post('/products/costs', [VariantCostController::class, 'store'])->name('products.costs.store');

    Route::get('/products/import', [ProductImportController::class, 'index'])
        ->name('products.import.index');
    Route::post('/products/import', [ProductImportController::class, 'store'])
        ->name('products.import.store');
    // Kanaldan ürün çekme (§13 · Faz 3 · madde 5). Aynı ekranın ikinci
    // kaynağı; AYNI durum satırını ve raporu kullanır.
    Route::post('/products/import/channel', [ProductImportController::class, 'storeFromChannel'])
        ->name('products.import.channel');
    // S5 · Excel toplu fiyat/stok: yükleme yalnız ÖNİZLER, uygulama ayrı
    // ve tek seferlik. `/products/{product}/edit`'ten ÖNCE (bkz. yukarı).
    Route::get('/products/bulk-edit', [BulkEditController::class, 'index'])->name('products.bulk-edit.index');
    Route::get('/products/bulk-edit/export', [BulkEditController::class, 'export'])->name('products.bulk-edit.export');
    Route::post('/products/bulk-edit', [BulkEditController::class, 'store'])->name('products.bulk-edit.store');
    Route::get('/products/bulk-edit/{import}', [BulkEditController::class, 'show'])->name('products.bulk-edit.show');
    Route::post('/products/bulk-edit/{import}/apply', [BulkEditController::class, 'apply'])->name('products.bulk-edit.apply');
    Route::get('/products/{product}/edit', [ProductController::class, 'edit'])->name('products.edit');
    Route::put('/products/{product}', [ProductController::class, 'update'])->name('products.update');
    Route::put('/products/{product}/variants/{variant}/cost', [ProductController::class, 'updateCost'])
        ->name('products.variants.cost');

    // Kanala gönderme akışı (§13 · faz 1.5). Gönderme POST'tur: yan etkisi
    // var (listing satırı ve senkron operasyonu yaratır) ve GET olsaydı
    // tarayıcı ön yüklemesi ürünü habersiz kanala gönderirdi.
    Route::get('/products/{product}/channels', [ProductChannelController::class, 'index'])
        ->name('products.channels.index');
    Route::put('/products/{product}/listings/{listing}/price', [ProductChannelController::class, 'updatePrice'])
        ->name('products.listings.price');
    Route::post('/products/{product}/channels', [ProductChannelController::class, 'store'])
        ->name('products.channels.store');
    // S3 · kanal kategorisinin betimleyici öznitelik değeri (ürün düzeyi).
    Route::post('/products/{product}/channel-attributes', [ProductChannelController::class, 'storeAttribute'])
        ->name('products.channel-attributes.store');
    Route::post('/products/{product}/images/{image}/channels', [ProductChannelController::class, 'updateImageChannel'])
        ->name('products.images.channels');
    // S8 · AI ile listeleme — öneri iste / onayla / vazgeç. Anahtar yoksa 404.
    Route::post('/products/{product}/ai-suggestions', [AiSuggestionController::class, 'store'])
        ->name('products.ai.store');
    Route::post('/products/{product}/ai-suggestions/{suggestion}/apply', [AiSuggestionController::class, 'apply'])
        ->name('products.ai.apply');
    Route::post('/products/{product}/ai-suggestions/{suggestion}/dismiss', [AiSuggestionController::class, 'dismiss'])
        ->name('products.ai.dismiss');

    // Kategori ve öznitelik eşleştirme (§13 · Faz 2). Katalog aktarımının
    // ön koşulu: §14'ün `PrerequisiteGate`'i buradaki kararları okur.
    // Kaydetme POST'tur — yan etkisi var ve GET olsaydı tarayıcı ön
    // yüklemesi satıcı adına eşleştirme kaydederdi.
    Route::get('/mappings', [CategoryMappingController::class, 'index'])->name('mappings.index');
    Route::post('/mappings/category', [CategoryMappingController::class, 'storeCategory'])
        ->name('mappings.category.store');
    Route::post('/mappings/attribute', [CategoryMappingController::class, 'storeAttribute'])
        ->name('mappings.attribute.store');
    Route::post('/mappings/attribute-value', [CategoryMappingController::class, 'storeAttributeValue'])
        ->name('mappings.attribute-value.store');

    // Ürün/stok listesi (§13 · faz 1.2 · panel). Düzeltme POST'tur ve
    // ledger'a yazar: fazla satışın "düzeltme yolu" (§17 · P0).
    Route::get('/inventory', [InventoryController::class, 'index'])->name('inventory.index');
    Route::post('/inventory/adjust', [InventoryController::class, 'adjust'])->name('inventory.adjust');
    // ERP liste görünümü: satır içi fiyat / alış / sayım — mevcut action'larla.
    Route::post('/products/inline', [ProductInlineController::class, 'store'])
        ->middleware('throttle:30,1')
        ->name('products.inline');

    // Sipariş listesi (§13 · faz 1.6 · "panelde sipariş listesi ve fazla
    // satış uyarısı"). Salt okunur: sipariş kanaldan gelir ve panelden
    // yaratılmaz. Ayrıntı rotası model bağlamasını kiracı scope'u altında
    // çözer; başka kiracının siparişi 404 verir.
    Route::get('/orders', [OrderController::class, 'index'])->name('orders.index');
    Route::get('/orders/{order}', [OrderController::class, 'show'])->name('orders.show');

    // S1 · Katkı raporu (KDV dahil) — beklenen ve gerçekleşen, sipariş
    // başına izlenebilir. Salt okunur.
    Route::get('/reports/contribution', [ContributionReportController::class, 'index'])->name('reports.contribution');
    Route::get('/reports/contribution/{order}', [ContributionReportController::class, 'show'])->name('reports.contribution.show');

    // Kâr paneli — dönem hunisi ve kanal/kategori/marka kırılımı (KDV dahil
    // katkı, katkı raporuyla aynı hesap). Salt okunur.
    Route::get('/reports/profit', [ProfitReportController::class, 'index'])->name('reports.profit');
    // Fiyat ve kâr — canlı ilanlarda adet başı katkı, zararsız ve önerilen
    // fiyat. Salt okunur; kanala hiçbir şey gönderilmez.
    Route::get('/reports/pricing', [PricingReportController::class, 'index'])->name('reports.pricing');

    // S11 · "Fazla satış yok" kanıt ekranı — son 30 günün ölçülmüş rakamları.
    Route::get('/reports/oversell', [OversellReportController::class, 'index'])->name('reports.oversell');

    // Stok bitiş tahmini — satış hızından kalan gün ve sipariş önerisi.
    // Salt okunur; ?format=csv sipariş listesini indirir.
    Route::get('/reports/stock-forecast', [StockForecastController::class, 'index'])->name('reports.stock-forecast');

    // Kargo bildirimi — satıcı takip numarasını TEK yerden girer, sipariş
    // geldiği kanala gönderilir (Shopify, Woo). Siparişin kendisi yine
    // salt okunurdur; bu yalnız kargo satırı yazar.
    Route::post('/orders/{order}/shipments', [OrderController::class, 'ship'])->name('orders.ship');
    Route::post('/orders/{order}/shipments/{fulfillment}/retry', [OrderController::class, 'retryShipment'])
        ->name('orders.ship.retry');

    // S4 · İade talepleri ve müşteri soruları. Ekranlar kanala istek atmaz;
    // karar ve cevap yalnız durum yazar, kanala yazma kuyrukta ve yazma
    // izninin (ADR-010) arkasında. Model bağlaması kiracı scope'u altında:
    // başka kiracının talebi/sorusu 404.
    Route::get('/returns', [ReturnController::class, 'index'])->name('returns.index');
    Route::post('/returns/{return}/approve', [ReturnController::class, 'approve'])->name('returns.approve');
    Route::post('/returns/{return}/reject', [ReturnController::class, 'reject'])->name('returns.reject');
    Route::get('/questions', [QuestionController::class, 'index'])->name('questions.index');
    Route::post('/questions/{question}/answer', [QuestionController::class, 'answer'])->name('questions.answer');

    // S2 · Depo akışı — seçilen siparişlere toplu etiket / fatura belgesi /
    // toplama listesi. Ağ işi kuyrukta; sonuç kalem başına izlenir.
    Route::post('/orders/bulk', [FulfillmentController::class, 'store'])->name('fulfillment.batches.store');
    Route::get('/fulfillment/batches/{batch}', [FulfillmentController::class, 'show'])->name('fulfillment.batches.show');
    Route::get('/fulfillment/batches/{batch}/picking', [FulfillmentController::class, 'picking'])->name('fulfillment.batches.picking');
    Route::get('/fulfillment/batches/{batch}/labels.zpl', [FulfillmentController::class, 'labelsZpl'])->name('fulfillment.batches.labels');

    // e-fatura — alıcı kanaldan ANLIK okunur, Paraşüt'e gider; bizde
    // saklanmaz. PDF bağlantısı her tıklamada taze istenir (süreli).
    Route::post('/orders/{order}/invoice', [OrderController::class, 'invoice'])->name('orders.invoice');
    Route::post('/orders/{order}/invoice/retry', [OrderController::class, 'retryInvoice'])->name('orders.invoice.retry');
    Route::get('/orders/{order}/invoice/pdf', [OrderController::class, 'invoicePdf'])->name('orders.invoice.pdf');
    // Kesilen faturanın PDF'i kanala (Trendyol) otomatik yüklenir; bu
    // yalnız BAŞARISIZ yüklemeyi yeniden dener, kesimi değil.
    Route::post('/orders/{order}/invoice/upload/retry', [OrderController::class, 'retryInvoiceUpload'])
        ->name('orders.invoice.upload.retry');
    // S6 · Düzeltme: iptal edilen siparişin faturasını iptal et, kabul
    // edilen iadeyi muhasebeye kaydet. Kanala gitmez; yalnız Paraşüt.
    Route::post('/orders/{order}/invoice/cancel', [OrderController::class, 'cancelInvoice'])->name('orders.invoice.cancel');
    Route::post('/orders/{order}/invoice/returns/{returnRequest}', [OrderController::class, 'recordInvoiceReturn'])
        ->name('orders.invoice.return');
    Route::post('/orders/{order}/invoice/corrections/{correction}/retry', [OrderController::class, 'retryInvoiceCorrection'])
        ->name('orders.invoice.correction.retry');

    // e-fatura ayarları + Paraşüt OAuth (Etsy iskeleti: yönlendirme POST,
    // callback GET, `state` doğrulaması CSRF'in yerini tutar).
    Route::get('/settings/invoicing', [InvoiceSettingsController::class, 'index'])->name('settings.invoicing');
    Route::put('/settings/invoicing', [InvoiceSettingsController::class, 'update'])->name('settings.invoicing.update');
    Route::delete('/settings/invoicing', [InvoiceSettingsController::class, 'destroy'])->name('settings.invoicing.destroy');
    Route::post('/settings/invoicing/nilvera', [InvoiceSettingsController::class, 'connectNilvera'])
        ->middleware('throttle:10,1')
        ->name('settings.invoicing.nilvera.connect');
    Route::post('/settings/invoicing/uyumsoft', [InvoiceSettingsController::class, 'connectUyumsoft'])
        ->middleware('throttle:10,1')
        ->name('settings.invoicing.uyumsoft.connect');
    // Satıcının şirket içi ERP'si (Logo) — kimlik kaydetmeden önce ERP'de denenir.
    Route::post('/settings/invoicing/erp/{provider}', [InvoiceSettingsController::class, 'connectErp'])
        ->middleware('throttle:10,1')
        ->name('settings.invoicing.erp.connect');
    Route::post('/settings/invoicing/parasut/authorize', [InvoiceSettingsController::class, 'redirect'])
        ->name('settings.invoicing.parasut.authorize');
    Route::get('/settings/invoicing/parasut/callback', [InvoiceSettingsController::class, 'callback'])
        ->name('settings.invoicing.parasut.callback');

    // SMS bildirimleri — satıcının kendi Netgsm hesabı. Acil kapatma:
    // SMS_ENABLED=false → hepsi 404 (zamanlanmış tarama da durur).
    Route::middleware(EnsureSmsEnabled::class)->group(function (): void {
        Route::get('/settings/sms', [SmsSettingsController::class, 'index'])->name('settings.sms');
        Route::post('/settings/sms', [SmsSettingsController::class, 'connect'])
            ->middleware('throttle:10,1')
            ->name('settings.sms.connect');
        Route::put('/settings/sms', [SmsSettingsController::class, 'update'])->name('settings.sms.update');
        Route::post('/settings/sms/test', [SmsSettingsController::class, 'test'])
            ->middleware('throttle:5,1')
            ->name('settings.sms.test');
        Route::delete('/settings/sms', [SmsSettingsController::class, 'destroy'])->name('settings.sms.destroy');
    });

    // Kâr paneli B — kanal kesinti varsayılanları (komisyon/kargo/paketleme).
    Route::get('/settings/charge-rules', [ChargeRuleController::class, 'index'])->name('settings.charge-rules');
    Route::post('/settings/charge-rules', [ChargeRuleController::class, 'store'])->name('settings.charge-rules.store');

    // S6 · Kargo II (BETA) — satıcının kendi Yurtiçi/Aras sözleşmesi. Alıcı
    // kanaldan ANLIK okunur; kargoya verilen gönderinin takip numarası
    // mevcut kargo bildirimi yoluyla kanala gider.
    // Acil kapatma: `CARRIER_SHIPPING_ENABLED=false` → hepsi 404.
    Route::middleware(EnsureCarrierShippingEnabled::class)->group(function (): void {
        Route::get('/settings/shipping', [ShippingSettingsController::class, 'index'])->name('settings.shipping');
        Route::post('/settings/shipping', [ShippingSettingsController::class, 'store'])->name('settings.shipping.store');
        Route::delete('/settings/shipping/{provider}', [ShippingSettingsController::class, 'destroy'])->name('settings.shipping.destroy');
        Route::post('/orders/{order}/carrier-shipment', [CarrierShipmentController::class, 'store'])->name('orders.carrier.store');
        Route::post('/orders/{order}/carrier-shipment/cancel', [CarrierShipmentController::class, 'cancel'])->name('orders.carrier.cancel');
        Route::post('/orders/{order}/carrier-shipment/hand-over', [CarrierShipmentController::class, 'handOver'])->name('orders.carrier.handover');
        Route::get('/orders/{order}/carrier-shipment/label.{format}', [CarrierShipmentController::class, 'label'])->name('orders.carrier.label');
    });

    // Onay durumu ekranı (§13 · Faz 4, §14 · onay süreci). SALT OKUNUR:
    // onay kararını KANAL verir ve biz yalnızca okuruz (`approval:track`,
    // saatlik). Panelden "onayla" düğmesi koymak, kanalın kararını bizim
    // verebileceğimiz izlenimi yaratırdı.
    //
    // Ürün-kanal ekranının KOPYASI DEĞİLDİR: orası TEK ÜRÜN için "hangi
    // kanallarda ne durumda" der, burası TERSİNİ sorar — "kaç ürünüm onay
    // bekliyor, hangileri reddedildi". Yüz ürün gönderen satıcı reddedilen
    // üçünü bulmak için yüz kanal sekmesi açamaz.
    Route::get('/approvals', [ApprovalController::class, 'index'])
        ->name('approvals.index');

    // Mutabakat ekranı (§13 · Faz 4 · panel, §10). SALT OKUNUR: sürüklenme
    // tespiti ve onarımı zamanlanmış turların işidir ve panelden
    // tetiklenmez. Ekranın işi GÖRÜNÜRLÜK — §17'ye göre destek yükünü
    // belirleyen tek ekran budur.
    Route::get('/reconciliation', [ReconciliationController::class, 'index'])
        ->name('reconciliation.index');

    // §9 · FİYAT ÇAKIŞMASI KARARI — ekranın TEK yazma yolu.
    //
    // "SALT OKUNUR" KURALININ BİLİNÇLİ İSTİSNASI ve kural aslında
    // çiğnenmiyor: o kural sürüklenme TESPİTİ ve ONARIMI içindir (ikisi de
    // zamanlanmış turların işi). Burada tetiklenen şey bir tarama değil,
    // §9'un AÇIKÇA kullanıcıya bıraktığı karardır — "üzerine yazma,
    // KULLANICI SEÇER". Panelden gelmeyen bir karar hiçbir yerden gelemez.
    //
    // POST'tur: yan etkisi var (`price_overrides` satırı yazar veya outbox
    // olayı üretir). GET olsaydı tarayıcı ön yüklemesi kullanıcı adına
    // fiyat kararı verirdi.
    //
    // ROTA MODEL BAĞLAMASI KULLANILMAZ — `SubstituteBindings` `tenant` ara
    // katmanından ÖNCE çalışır ve sorgu bağlamsız atılırdı.
    Route::post('/reconciliation/price-conflict', [ReconciliationController::class, 'resolvePriceConflict'])
        ->name('reconciliation.price-conflict');

    // Ölü mektup ekranı (§12 · adım 4 ve 5, §13 · Faz 3 · madde 3+4).
    // İlk üç adım (operasyon `dead`, sync state `error_*`, `failed_jobs`)
    // zaten çalışıyordu; eksik olan panel ve butondu. Onlar olmadan ölü
    // satır SONSUZA KADAR ölü kalır: `error_permanent` mutabakatta asla
    // aday değildir ve o satıra başka hiçbir mekanizma dokunmaz.
    //
    // Yeniden deneme POST'tur: yan etkisi var (outbox olayı ve yeni
    // operasyon üretir) ve GET olsaydı tarayıcı ön yüklemesi kullanıcı
    // adına tüm başarısız işlemleri yeniden kuyruğa alırdı.
    //
    // ROTA MODEL BAĞLAMASI KULLANILMAZ: `SubstituteBindings` `tenant` ara
    // katmanından ÖNCE çalışır ve sorgu bağlamsız atılırdı. Kimlik gövdede
    // `string` taşınır ve kontrolcüde kiracı scope'u altında aranır.
    // Metrik ekranı (§11, §13 · Faz 3 · madde 2). SALT OKUNUR: ölçüm
    // saatlik `metrics:capture` turunun işidir ve panelden tetiklenmez.
    // §17 bu maddeyi P0'a koyuyor — ölçülmeyen güvenilirlik iddia
    // edilemez ve ölçülüp gösterilmeyen de aynı kapıya çıkar.
    Route::get('/metrics', [MetricsController::class, 'index'])->name('metrics.index');

    // Abonelik ve ödeme (§13 · Faz 4). Ödeme başlatma POST'tur: yan
    // etkisi var (Stripe'ta oturum açar) ve GET olsaydı tarayıcı ön
    // yüklemesi kullanıcı adına ödeme sayfası açardı.
    //
    // ABONELİK BURADA YAZILMAZ — webhook yazar (`/webhooks/stripe`).
    Route::get('/billing', [BillingController::class, 'index'])->name('billing.index');
    // Shopify abonelik onayından dönüş — durum Shopify'dan okunur.
    Route::get('/billing/shopify/return', [BillingController::class, 'shopifyReturn'])->name('billing.shopify.return');
    Route::post('/billing/checkout', [BillingController::class, 'checkout'])
        ->name('billing.checkout');

    Route::get('/failures', [SyncFailureController::class, 'index'])
        ->name('failures.index');
    Route::post('/failures/retry', [SyncFailureController::class, 'retry'])
        ->name('failures.retry');

    // S7 · Ekip (yalnız sahip) ve firma değiştirme (birden çok firmanın
    // üyesi olan kullanıcı). Yetkiler `RoutePermissions`'ta.
    Route::get('/settings/team', [TeamController::class, 'index'])->name('team.index');
    Route::post('/settings/team/invitations', [TeamController::class, 'invite'])->name('team.invite');
    Route::post('/settings/team/invitations/{invitation}/resend', [TeamController::class, 'resend'])->name('team.invitations.resend');
    Route::delete('/settings/team/invitations/{invitation}', [TeamController::class, 'cancel'])->name('team.invitations.cancel');
    Route::put('/settings/team/members/{user}/role', [TeamController::class, 'updateRole'])->name('team.members.role');
    Route::delete('/settings/team/members/{user}', [TeamController::class, 'remove'])->name('team.members.remove');
    Route::post('/tenants/switch', TenantSwitchController::class)->name('tenants.switch');

    // Yardım (§13 · Faz 4). Kiracı verisi OKUMAZ ama panelin parçasıdır
    // ve gezinme şeridiyle birlikte görünmesi için grubun içindedir.
    Route::get('/help', HelpController::class)->name('help');
});

Route::post('/logout', [SessionController::class, 'destroy'])
    ->middleware('auth')
    ->name('logout');
