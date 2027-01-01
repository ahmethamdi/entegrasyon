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
    $email = config('site.contact_email');
    $topic = old('topic', $presetTopic ?? 'gorusme');
    $service = old('service', $presetService);
    $sent = session('contact_sent', false);
    $err = fn (string $f) => $errors->has($f);
@endphp

@section('title', 'İletişim ve görüşme')
@section('description', '34Pazar ile ilgili görüşme, hizmet teklifi ya da destek için formu doldur, e-posta at ya da WhatsApp\'tan yaz. Mesajın doğrudan 34Devs ekibine gelir.')

@push('jsonld')
    @include('site.partials.seo.breadcrumb', ['items' => [
        ['name' => 'Ana sayfa', 'url' => route('home')],
        ['name' => 'İletişim', 'url' => route('site.contact')],
    ]])
@endpush

@section('content')
    <div class="zemin zemin-mavi">
        <div class="wrap grid gap-10 pt-12 pb-16 lg:grid-cols-12 lg:gap-16 lg:pt-16 lg:pb-24">
            <div class="lg:col-span-5">
                <h1 id="iletisim-h1" class="oz-baslik">Bize ulaş</h1>
                <p class="lead mt-5">Görüşme planla, bir hizmet için teklif al ya da kanal bağlarken takıldığın yeri yaz. Mesajın doğrudan 34Devs ekibine gelir.</p>

                {{-- ═══════════════════════════════ DOĞRUDAN İLETİŞİM --}}
                <section class="mt-10" aria-labelledby="dogrudan-h2">
                    <h2 id="dogrudan-h2" class="sr-only">E-posta ve WhatsApp</h2>
                    <dl class="grid gap-6">
                        <div class="border-t-2 pt-4" style="border-color: var(--color-trust, #17457a)">
                            <dt class="font-semibold text-ink">E-posta</dt>
                            <dd class="mt-1 text-xl"><a href="mailto:{{ $email }}" class="mavi-bag [overflow-wrap:anywhere]">{{ $email }}</a></dd>
                        </div>
                        {{-- Fiyat sayfasının destek sözüyle aynı: WhatsApp + e-posta, her gün (24 Eki kararı). --}}
                        <div class="border-t-2 pt-4" style="border-color: var(--color-trust, #17457a)">
                            <dt class="font-semibold text-ink">WhatsApp</dt>
                            <dd class="mt-1 text-xl"><a href="https://wa.me/{{ config('site.whatsapp') }}" class="mavi-bag">{{ config('site.whatsapp_display') }}</a></dd>
                            <dd class="mt-1 text-sm">Her gün {{ config('site.support_hours') }} (Türkiye saati).</dd>
                        </div>
                    </dl>
                </section>

                <div class="kutu-mavi mt-10 p-6 lg:p-8">
                    <p class="heading-3">Cevabın hazır olabilir</p>
                    <ul class="mt-4 grid gap-3">
                        <li><a href="{{ route('site.faq') }}" class="mavi-bag">Sık sorulanlar</a></li>
                        <li><a href="{{ route('site.help') }}" class="mavi-bag">Kanal bağlama rehberleri</a></li>
                        <li><a href="{{ route('site.security') }}" class="mavi-bag">Güvenlik ve KVKK</a></li>
                    </ul>
                </div>
            </div>

            {{-- ═══════════════════════════════ FORM --}}
            <section id="form" class="oz-form self-start lg:col-span-7" aria-labelledby="form-h2">
                <h2 id="form-h2" class="heading-2">Mesaj gönder</h2>

            @if ($sent)
                <div class="notice notice--ok mt-6" role="status">
                    <p class="font-semibold text-ink">Mesajın bize ulaştı.</p>
                    <p class="mt-1 muted">Her gün {{ config('site.support_hours') }} (Türkiye saati) arasında, yazdığın e-posta adresinden dönüyoruz. Acil bir durum varsa WhatsApp'tan da yazabilirsin.</p>
                </div>
            @endif

            @if ($errors->any())
                <div class="notice mt-6" role="alert">
                    <p class="font-semibold text-ink">Form gönderilemedi.</p>
                    <ul class="mt-1 list-disc pl-5 text-sm">
                        @foreach ($errors->all() as $message)
                            <li>{{ $message }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <form method="POST" action="{{ route('site.contact.store') }}" class="mt-6 grid gap-5" novalidate>
                @csrf
                <input type="hidden" name="ft" value="{{ $formStamp }}">
                {{-- BOT KALKANI (FormShield): ekranda ve ekran okuyucuda olmayan tuzak alan. --}}
                <div aria-hidden="true" style="position:absolute;left:-10000px;width:1px;height:1px;overflow:hidden">
                    <label for="c-website">Web sitesi</label>
                    <input id="c-website" type="text" name="website" tabindex="-1" autocomplete="off" value="">
                </div>

                <div class="field">
                    <label for="c-topic">Konu</label>
                    <select id="c-topic" name="topic" required @if ($err('topic')) aria-invalid="true" @endif>
                        @foreach ($topics as $key => $label)
                            <option value="{{ $key }}" @selected($topic === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>

                <div class="field">
                    <label for="c-service">Hizmet <span class="font-normal muted">(teklif için, isteğe bağlı)</span></label>
                    <select id="c-service" name="service" @if ($err('service')) aria-invalid="true" @endif>
                        <option value="">Seçilmedi</option>
                        @foreach ($services as $slug => $s)
                            <option value="{{ $slug }}" @selected($service === $slug)>{{ $s['title'] }}</option>
                        @endforeach
                    </select>
                </div>

                <div class="grid gap-5 sm:grid-cols-2">
                    <div class="field">
                        <label for="c-name">Adın</label>
                        <input id="c-name" type="text" name="name" value="{{ old('name') }}" required maxlength="120" autocomplete="name" @if ($err('name')) aria-invalid="true" aria-describedby="c-name-err" @endif>
                        @error('name')<p id="c-name-err" class="field-error">{{ $message }}</p>@enderror
                    </div>
                    <div class="field">
                        <label for="c-email">E-posta</label>
                        <input id="c-email" type="email" name="email" value="{{ old('email') }}" required maxlength="190" autocomplete="email" @if ($err('email')) aria-invalid="true" aria-describedby="c-email-err" @endif>
                        @error('email')<p id="c-email-err" class="field-error">{{ $message }}</p>@enderror
                    </div>
                </div>

                <div class="field">
                    <label for="c-phone">Telefon <span class="font-normal muted">(isteğe bağlı)</span></label>
                    <input id="c-phone" type="tel" name="phone" value="{{ old('phone') }}" maxlength="40" autocomplete="tel" @if ($err('phone')) aria-invalid="true" aria-describedby="c-phone-err" @endif>
                    @error('phone')<p id="c-phone-err" class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="c-message">Mesajın</label>
                    <textarea id="c-message" name="message" required minlength="10" maxlength="5000" @if ($err('message')) aria-invalid="true" aria-describedby="c-message-err" @endif>{{ old('message') }}</textarea>
                    @error('message')<p id="c-message-err" class="field-error">{{ $message }}</p>@enderror
                </div>

                <p class="text-sm muted">
                    Formdaki bilgileri yalnız sana dönmek için kullanırız. Ayrıntılar: <a href="{{ route('site.legal', 'gizlilik') }}" class="plain-link">gizlilik ve KVKK aydınlatma metni</a>.
                </p>

                <div>
                    <button type="submit" class="btn btn-primary btn-lg">Gönder</button>
                </div>
            </form>
            </section>
        </div>
    </div>
@endsection
