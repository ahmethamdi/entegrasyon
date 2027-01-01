{{--
    /iletisim — form + e-posta ve WhatsApp (config/site.php). Adres burada
    YAZILMAZ (kullanıcı kararı, 1 Oca 2027); künyede durur.

    6 Kas 2026 · site sprint 1: FORM EKLENDİ. Gönderim `contact_messages`'a
    kaydedilir ve `site.contact_form_to`'ya (varsayılan info@34devs.com)
    düz metin posta gider (ContactMessageController). Bot kalkanı
    (FormShield: tuzak alan + imzalı zaman damgası) ve IP başına hız sınırı
    (`throttle:contact`). Takvim aracı YOK: "Görüşme planla" konu ön seçili
    bir mesajdır (`?konu=gorusme`), saat yazışarak belirlenir.
--}}
@extends('site.layout')

@php
    $t = \App\Support\Site\SiteText::picker($lang);
    $email = config('site.contact_email');
    $topic = old('topic', $presetTopic ?? 'gorusme');
    $service = old('service', $presetService);
    $sent = session('contact_sent', false);
    $err = fn (string $f) => $errors->has($f);
@endphp

@section('title', $t('İletişim ve görüşme', 'Contact us', 'Kontakt und Gespräch'))
@section('description', $t('34Pazar ile ilgili görüşme, hizmet teklifi ya da destek için formu doldur, e-posta at ya da WhatsApp\'tan yaz. Mesajın doğrudan 34Devs ekibine gelir.', 'Book a call, ask for a service quote or get support for 34Pazar: fill in the form, send an email or write on WhatsApp. Your message goes straight to the 34Devs team.', 'Gespräch vereinbaren, Angebot anfragen oder Support zu 34Pazar: per Formular, E-Mail oder WhatsApp. Ihre Nachricht geht direkt an das Team von 34Devs.'))

@push('jsonld')
    @include('site.partials.seo.breadcrumb', ['items' => [
        ['name' => $t('Ana sayfa', 'Home', 'Startseite'), 'url' => $u('home')],
        ['name' => $t('İletişim', 'Contact', 'Kontakt'), 'url' => $u('contact')],
    ]])
@endpush

@section('content')
    <div class="zemin zemin-mavi">
        <div class="wrap grid gap-10 pt-12 pb-16 lg:grid-cols-12 lg:gap-16 lg:pt-16 lg:pb-24">
            <div class="lg:col-span-5">
                <h1 id="iletisim-h1" class="oz-baslik">{{ $t('Bize ulaş', 'Talk to us', 'Sprechen Sie mit uns') }}</h1>
                <p class="lead mt-5">{{ $t('Görüşme planla, bir hizmet için teklif al ya da kanal bağlarken takıldığın yeri yaz. Mesajın doğrudan 34Devs ekibine gelir.', 'Book a call, ask for a quote or tell us where you got stuck connecting a channel. Your message goes straight to the 34Devs team.', 'Vereinbaren Sie ein Gespräch, fragen Sie ein Angebot an oder schreiben Sie, wo Sie beim Verbinden eines Kanals nicht weiterkommen. Ihre Nachricht geht direkt an das Team von 34Devs.') }}</p>

                {{-- ═══════════════════════════════ DOĞRUDAN İLETİŞİM --}}
                <section class="mt-10" aria-labelledby="dogrudan-h2">
                    <h2 id="dogrudan-h2" class="sr-only">{{ $t('E-posta ve WhatsApp', 'Email and WhatsApp', 'E-Mail und WhatsApp') }}</h2>
                    <dl class="grid gap-6">
                        <div class="border-t-2 pt-4" style="border-color: var(--color-trust, #17457a)">
                            <dt class="font-semibold text-ink">{{ $t('E-posta', 'Email', 'E-Mail') }}</dt>
                            <dd class="mt-1 text-xl"><a href="mailto:{{ $email }}" class="mavi-bag [overflow-wrap:anywhere]">{{ $email }}</a></dd>
                        </div>
                        {{-- Fiyat sayfasının destek sözüyle aynı: WhatsApp + e-posta, her gün (24 Eki kararı). --}}
                        <div class="border-t-2 pt-4" style="border-color: var(--color-trust, #17457a)">
                            <dt class="font-semibold text-ink">WhatsApp</dt>
                            <dd class="mt-1 text-xl"><a href="https://wa.me/{{ config('site.whatsapp') }}" class="mavi-bag">{{ config('site.whatsapp_display') }}</a></dd>
                            <dd class="mt-1 text-sm">{{ $t('Her gün', 'Every day', 'Täglich') }} {{ config('site.support_hours') }} {{ $t('(Türkiye saati).', '(Türkiye time).', 'Uhr (türkische Zeit).') }}</dd>
                        </div>
                    </dl>
                </section>

                <div class="kutu-mavi mt-10 p-6 lg:p-8">
                    <p class="heading-3">{{ $t('Cevabın hazır olabilir', 'Your answer may already be here', 'Vielleicht steht die Antwort schon hier') }}</p>
                    <ul class="mt-4 grid gap-3">
                        <li><a href="{{ $u('faq') }}" class="mavi-bag">{{ $t('Sık sorulanlar', 'Frequently asked questions', 'Häufige Fragen') }}</a></li>
                        <li><a href="{{ $lang === 'tr' ? route('site.help') : $u('docs') }}" class="mavi-bag">{{ $t('Kanal bağlama rehberleri', 'Documentation', 'Dokumentation') }}</a></li>
                        <li><a href="{{ $u('security') }}" class="mavi-bag">{{ $t('Güvenlik ve KVKK', 'Security and privacy', 'Sicherheit und Datenschutz') }}</a></li>
                    </ul>
                </div>
            </div>

            {{-- ═══════════════════════════════ FORM --}}
            <section id="form" class="oz-form self-start lg:col-span-7" aria-labelledby="form-h2">
                <h2 id="form-h2" class="heading-2">{{ $t('Mesaj gönder', 'Send a message', 'Nachricht senden') }}</h2>

            @if ($sent)
                <div class="notice notice--ok mt-6" role="status">
                    <p class="font-semibold text-ink">{{ $t('Mesajın bize ulaştı.', 'We have your message.', 'Ihre Nachricht ist angekommen.') }}</p>
                    <p class="mt-1 muted">{{ $t('Her gün '.config('site.support_hours').' (Türkiye saati) arasında, yazdığın e-posta adresinden dönüyoruz. Acil bir durum varsa WhatsApp\'tan da yazabilirsin.', 'We reply to your email address every day between '.config('site.support_hours').' (Türkiye time). If it is urgent, you can also write on WhatsApp.', 'Wir antworten an Ihre E-Mail-Adresse, täglich '.config('site.support_hours').' Uhr (türkische Zeit). In dringenden Fällen erreichen Sie uns auch über WhatsApp.') }}</p>
                </div>
            @endif

            @if ($errors->any())
                <div class="notice mt-6" role="alert">
                    <p class="font-semibold text-ink">{{ $t('Form gönderilemedi.', 'The form could not be sent.', 'Das Formular konnte nicht gesendet werden.') }}</p>
                    <ul class="mt-1 list-disc pl-5 text-sm">
                        @foreach ($errors->all() as $message)
                            <li>{{ $message }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <form method="POST" action="{{ route(\App\Support\Site\SiteUrl::routeName('contact', $lang).'.store') }}" class="mt-6 grid gap-5" novalidate>
                @csrf
                <input type="hidden" name="ft" value="{{ $formStamp }}">
                {{-- BOT KALKANI (FormShield): ekranda ve ekran okuyucuda olmayan tuzak alan. --}}
                <div aria-hidden="true" style="position:absolute;left:-10000px;width:1px;height:1px;overflow:hidden">
                    <label for="c-website">{{ $t('Web sitesi', 'Website', 'Website') }}</label>
                    <input id="c-website" type="text" name="website" tabindex="-1" autocomplete="off" value="">
                </div>

                <div class="field">
                    <label for="c-topic">{{ $t('Konu', 'Topic', 'Thema') }}</label>
                    <select id="c-topic" name="topic" required @if ($err('topic')) aria-invalid="true" @endif>
                        @foreach ($topics as $key => $label)
                            <option value="{{ $key }}" @selected($topic === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>

                <div class="field">
                    <label for="c-service">{{ $t('Hizmet', 'Service', 'Leistung') }} <span class="font-normal muted">{{ $t('(teklif için, isteğe bağlı)', '(for a quote, optional)', '(für ein Angebot, optional)') }}</span></label>
                    <select id="c-service" name="service" @if ($err('service')) aria-invalid="true" @endif>
                        <option value="">{{ $t('Seçilmedi', 'Not selected', 'Keine Auswahl') }}</option>
                        @foreach ($services as $slug => $s)
                            <option value="{{ $slug }}" @selected($service === $slug)>{{ $s['title'] }}</option>
                        @endforeach
                    </select>
                </div>

                <div class="grid gap-5 sm:grid-cols-2">
                    <div class="field">
                        <label for="c-name">{{ $t('Adın', 'Your name', 'Ihr Name') }}</label>
                        <input id="c-name" type="text" name="name" value="{{ old('name') }}" required maxlength="120" autocomplete="name" @if ($err('name')) aria-invalid="true" aria-describedby="c-name-err" @endif>
                        @error('name')<p id="c-name-err" class="field-error">{{ $message }}</p>@enderror
                    </div>
                    <div class="field">
                        <label for="c-email">{{ $t('E-posta', 'Email', 'E-Mail') }}</label>
                        <input id="c-email" type="email" name="email" value="{{ old('email') }}" required maxlength="190" autocomplete="email" @if ($err('email')) aria-invalid="true" aria-describedby="c-email-err" @endif>
                        @error('email')<p id="c-email-err" class="field-error">{{ $message }}</p>@enderror
                    </div>
                </div>

                <div class="field">
                    <label for="c-phone">{{ $t('Telefon', 'Phone', 'Telefon') }} <span class="font-normal muted">{{ $t('(isteğe bağlı)', '(optional)', '(optional)') }}</span></label>
                    <input id="c-phone" type="tel" name="phone" value="{{ old('phone') }}" maxlength="40" autocomplete="tel" @if ($err('phone')) aria-invalid="true" aria-describedby="c-phone-err" @endif>
                    @error('phone')<p id="c-phone-err" class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="c-message">{{ $t('Mesajın', 'Your message', 'Ihre Nachricht') }}</label>
                    <textarea id="c-message" name="message" required minlength="10" maxlength="5000" @if ($err('message')) aria-invalid="true" aria-describedby="c-message-err" @endif>{{ old('message') }}</textarea>
                    @error('message')<p id="c-message-err" class="field-error">{{ $message }}</p>@enderror
                </div>

                <p class="text-sm muted">
                    {{ $t('Formdaki bilgileri yalnız sana dönmek için kullanırız. Ayrıntılar:', 'We use these details only to reply to you. Read more:', 'Wir verwenden Ihre Angaben nur, um Ihnen zu antworten. Näheres:') }} <a href="{{ route('site.legal', $lang === 'tr' ? 'gizlilik' : 'privacy') }}" class="plain-link">{{ $t('gizlilik ve KVKK aydınlatma metni', 'Privacy Policy', 'Datenschutzhinweise (Englisch)') }}</a>.
                </p>

                <div>
                    <button type="submit" class="btn btn-primary btn-lg">{{ $t('Mesajı gönder', 'Send message', 'Nachricht senden') }}</button>
                </div>
            </form>
            </section>
        </div>
    </div>
@endsection
