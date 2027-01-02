<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // 34Pazar Shopify uygulaması (34Devs Partner hesabı) — OAuth istemcisi.
    // Satıcı başına DEĞİL, tek uygulama: tüm mağazalar bununla bağlanır.
    // Boşsa Shopify bağlantısı açılmaz (ShopifyAuth::configured()).
    'shopify' => [
        'client_id' => env('SHOPIFY_CLIENT_ID'),
        'client_secret' => env('SHOPIFY_CLIENT_SECRET'),
        'scopes' => env('SHOPIFY_SCOPES'),
        // true: bütün mağazalarda TEST aboneliği (canlı öncesi deneme).
        // Geliştirme mağazası her durumda testtir (ShopifyBilling).
        'billing_test' => (bool) env('SHOPIFY_BILLING_TEST', false),
        // Panelde "Shopify'dan kur" düğmesinin adresi — App Store sayfası.
        // Mağaza adresi panelde SORULAMAZ (App Store kuralı 2.3.1).
        'install_url' => env('SHOPIFY_INSTALL_URL', 'https://apps.shopify.com/34pazar'),
        // App Store sayfası yayında mı (onay sonrası true). Kapalıyken site
        // rehberi App Store bağlantısı vermez — 24 Eki'de sayfa 404'tü.
        'listing_public' => (bool) env('SHOPIFY_LISTING_PUBLIC', false),
    ],

    // Peaksite (peaksite.io) — "Peaksite Pazaryeri" uygulaması, Peaksite
    // Partners'ta kayıtlı TEK uygulama. Satıcı uygulamayı Peaksite panelinde
    // açınca imzalı adresle /peaksite'a gelir (PeaksiteInstallController).
    // Boşsa Peaksite kurulumu açılmaz (PeaksiteAuth::configured()).
    'peaksite' => [
        'client_id' => env('PEAKSITE_CLIENT_ID'),
        'client_secret' => env('PEAKSITE_CLIENT_SECRET'),
        // Webhook'lar İSTEMCİ SIRRIYLA DEĞİL, uygulamanın ayrı webhook
        // sırrıyla imzalanır (Partners › Kimlik bilgileri).
        'webhook_secret' => env('PEAKSITE_WEBHOOK_SECRET'),
        'scopes' => env('PEAKSITE_SCOPES'),
        // Mağaza alan adları ({slug}.peaksite.io). Yerelde peaksite.test eklenir.
        'domains' => array_values(array_filter(explode(',', (string) env('PEAKSITE_DOMAINS', 'peaksite.io')))),
        // Yerelde Peaksite http + port ile çalışır; canlıda daima https.
        'scheme' => env('PEAKSITE_SCHEME', 'https'),
        // Panelde "Peaksite'tan kur" düğmesi — App Store sayfası.
        'install_url' => env('PEAKSITE_INSTALL_URL', 'https://apps.peaksite.io/pazaryeri'),
        // Peaksite'tan kurulan hesaba bütün ücretli planlarda yüzde indirim
        // (ortaklık, 4 Ara 2026 kararı). 0 = kapalı. `PartnerDiscount`.
        'discount_percent' => (int) env('PEAKSITE_DISCOUNT_PERCENT', 20),
    ],

    // 34Pazar Etsy uygulaması (developers.etsy.com → Your Apps) — tek
    // uygulama, bütün satıcılar OAuth ile bununla bağlanır. Etsy 9 Şub
    // 2026'dan beri her istekte `x-api-key: keystring:shared_secret` ister.
    // Boşsa Etsy bağlantısı açılmaz (EtsyApp::configured()).
    'etsy' => [
        'keystring' => env('ETSY_KEYSTRING'),
        'shared_secret' => env('ETSY_SHARED_SECRET'),
    ],

    // 34Pazar OTTO Market uygulaması (Service Partner, OTTO Partner Connect).
    // Satıcı uygulamayı kurar; biz kurulum kimliğiyle (installationId) 30
    // dakikalık erişim anahtarı üretiriz. Satıcının şifresi bize gelmez.
    // 34Pazar Amazon SP-API uygulaması (Solution Provider Portal). LWA istemci
    // kimliği + gizli anahtar; satıcı Seller Central'dan yetki verir.
    'amazon' => [
        'client_id' => env('AMAZON_LWA_CLIENT_ID'),
        'client_secret' => env('AMAZON_LWA_CLIENT_SECRET'),
        'application_id' => env('AMAZON_APPLICATION_ID'),
        // Taslak (Draft) uygulamada yetki adresine `version=beta` eklenir.
        'draft' => (bool) env('AMAZON_APP_DRAFT', true),
    ],

    'otto' => [
        'client_id' => env('OTTO_CLIENT_ID'),
        'client_secret' => env('OTTO_CLIENT_SECRET'),
        'app_id' => env('OTTO_APP_ID'),
        'sandbox' => (bool) env('OTTO_SANDBOX', false),
    ],

    // 34Pazar Paraşüt uygulaması (e-fatura) — Paraşüt destekten istenir;
    // satıcılar OAuth ile bununla bağlanır, şifreleri bize gelmez.
    // Redirect: https://34pazar.com/settings/invoicing/parasut/callback
    // Test ortamı için PARASUT_BASE_URL. Boşsa e-fatura ekranı "henüz
    // açık değil" der (ParasutApp::configured()).
    'parasut' => [
        'client_id' => env('PARASUT_CLIENT_ID'),
        'client_secret' => env('PARASUT_CLIENT_SECRET'),
        'base_url' => env('PARASUT_BASE_URL'),
    ],

    /*
    | Trendyol yurt dışı satış — ikisi de KAPALI doğar, gerçek hesapta
    | denenmedi (docs/TRENDYOL-YURTDISI-NOTLARI.md).
    | export_orders: mikro ihracat / aracılık siparişini tanır ve yurt içi
    |   faturasını DURDURUR. storefronts: bağlanma formunda ülke mağazası.
    */
    'trendyol' => [
        'export_orders' => (bool) env('TRENDYOL_EXPORT_ORDERS', false),
        'storefronts' => (bool) env('TRENDYOL_STOREFRONTS', false),
    ],

    /*
    | Logo Objects REST Servis — 34Pazar'ın Logo ÇÖZÜM ORTAĞI kimliği
    | (Logo üretir, satıcının değil). Tanımlı değilse Logo sunulmaz.
    */
    'logo' => [
        'client_id' => env('LOGO_CLIENT_ID'),
        'client_secret' => env('LOGO_CLIENT_SECRET'),
    ],

    /*
    | Satıcının şirket içi ERP'si (Logo, Mikro) ve Uyumsoft. Gerçek hesapta
    | DOĞRULANMAMIŞ ERP'ler (InvoiceAccount::UNVERIFIED) varsayılan gizlidir;
    | pilot için ERP_UNVERIFIED_ENABLED=logo,mikro,uyumsoft. "Beta" rozeti yok (24 Eki).
    */
    'erp' => [
        'timeout' => (int) env('ERP_TIMEOUT', 30),
        'unverified_enabled' => array_values(array_filter(array_map('trim', explode(',', (string) env('ERP_UNVERIFIED_ENABLED', ''))))),
    ],

];
