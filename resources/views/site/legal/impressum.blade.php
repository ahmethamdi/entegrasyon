{{--
    Almanca Impressum (§ 5 DDG) — `kunye.blade.php` ile aynı bilgiler; biri
    değişince öteki de değişir. Hedef pazar Almanya (kullanıcı kararı,
    1 Oca 2027): Almanca ziyaretçi Türkçe künyeye düşmesin. Telefon YOK.
--}}
@extends('site.legal.layout')

@section('updated', '2027-01-01')
@section('lang', 'de')
@section('og_locale', 'de_DE')

@section('description', 'Impressum von 34Pazar: Anbieter, Anschrift, Kontakt und verantwortliche Person. 34Pazar ist ein Produkt von 34Devs.')

@section('legal_body')
    <p>Angaben gemäß § 5 DDG. <strong>{{ config('site.brand') }}</strong> ist ein Produkt von 34Devs.</p>

    <h2>Anbieter</h2>
    <p>
        {{ config('site.operator') }}<br>
        Einzelunternehmen, Inhaber: {{ config('site.owner') }}<br>
        {{ config('site.street') }}<br>
        {{ config('site.postal_code') }} {{ config('site.city') }}<br>
        Deutschland
    </p>

    <h2>Kontakt</h2>
    <p>
        E-Mail: <a href="mailto:{{ config('site.contact_email') }}">{{ config('site.contact_email') }}</a><br>
        Kontaktformular: <a href="{{ route('site.de.contact') }}#form">{{ route('site.de.contact') }}</a>
    </p>

    <h2>Umsatzsteuer-Identifikationsnummer</h2>
    <p>Gemäß § 27 a UStG: {{ config('site.vat_id') }}</p>

    <h2>Verantwortlich für den Inhalt</h2>
    <p>Nach § 18 Abs. 2 MStV:</p>
    <p>
        {{ config('site.owner') }}<br>
        {{ config('site.street') }}<br>
        {{ config('site.postal_code') }} {{ config('site.city') }}
    </p>

    <h2>Verbraucherstreitbeilegung</h2>
    <p>Wir sind nicht bereit und nicht verpflichtet, an Streitbeilegungsverfahren vor einer Verbraucherschlichtungsstelle teilzunehmen.</p>
@endsection
