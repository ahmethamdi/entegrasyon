<?php

declare(strict_types=1);

/*
 * Tanıtım sitesinin şirket bilgileri — künye, yasal metinler, footer ve
 * JSON-LD buradan okur. Tek yerde durur: adres değişince yasal metinlerin
 * biri eski adreste kalmasın.
 *
 * `contact_email` 34Devs'in ortak adresi (kullanıcı kararı, 5 Ekim 2026);
 * 34pazar.com posta kutusu açılınca SITE_CONTACT_EMAIL ile değişir.
 */
return [
    'brand' => '34Pazar',
    'operator' => '34Devs — Ahmet Hamdi Kilic',
    'owner' => 'Ahmet Hamdi Kilic',
    'street' => 'Hedwigstraße 27',
    'postal_code' => '41352',
    'city' => 'Korschenbroich',
    'country' => 'Almanya',
    // Faturadakiyle aynı (entegrasyon.stripe.invoice_footer).
    'vat_id' => 'DE450498414',
    'contact_email' => env('SITE_CONTACT_EMAIL', 'info@34devs.com'),

    // İletişim formunun alıcısı (6 Kas 2026 · site sprint 1). AYRI ve AÇIK
    // anahtar, bilerek: ALERT_ADMIN_EMAIL ve BETA_* canlıda bilinçli boş;
    // form onlara bağlansaydı mesajlar sessizce hiçbir yere gitmezdi.
    'contact_form_to' => env('CONTACT_FORM_TO', 'info@34devs.com'),

    // Destek e-posta ve iletişim formuyladır, hafta sonu dahil her gün,
    // Türkiye saatiyle. TELEFON VE WHATSAPP NUMARASI YOK: sitede, postada ve
    // yasal metinlerde hiç geçmez (kullanıcı kararı, 1 Oca 2027).
    'support_hours' => '09:00–18:00',

    // Ücretli paketlerde ilk ödemeden itibaren tam iade süresi (gün).
    'refund_days' => 14,
    'parent_url' => 'https://34devs.com',

    // Blog yazılarının Markdown dizini. Ayar olarak durur ki testler
    // gerçek içeriğe dokunmadan fikstür dizinine çevirebilsin.
    'blog_path' => resource_path('content/blog'),

    // Yardım yazıları (/yardim/{slug}): "nasıl yapılır" soruları. Blog ile
    // aynı biçim ve ayrıştırıcı; ayrı dizin, çünkü adresleri /yardim altında
    // ve blog listesine karışmazlar.
    'help_path' => resource_path('content/help'),
];
