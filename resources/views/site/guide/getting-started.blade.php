@extends('site.guide.layout')

@section('description', $lang === 'de' ? '34Pazar Schritt für Schritt einrichten: Konto erstellen, Shop verbinden, Produkte importieren und den Bestand auf allen Kanälen abgleichen.' : 'Set up 34Pazar step by step: create an account, connect your store, import products and keep stock in sync across your channels.')

@section('help_body')
@if ($lang === 'de')
    <p>Diese Anleitung führt Sie vom neuen Konto bis zum ersten abgeglichenen Produkt.</p>

    <h2>1. Konto erstellen</h2>
    <p><a href="{{ route('register') }}">Registrieren Sie sich</a> mit Name und E-Mail. Für den kostenlosen Tarif brauchen Sie keine Karte. 34Pazar läuft im Browser unter 34pazar.com, zu installieren ist nichts.</p>

    <h2>2. Ersten Shop verbinden</h2>
    <p>Öffnen Sie <strong>{{ $ekran('Kanallar', 'Channels', 'Kanäle') }}</strong>, klicken Sie auf <strong>{{ $ekran('Mağaza bağla', 'Connect store', 'Shop verbinden') }}</strong> und wählen Sie Ihren Kanal. Das Formular zeigt, welche Angaben nötig sind und wo Sie sie finden. Nach dem Speichern wird die Verbindung sofort getestet. Auf den <a href="{{ $u('channels') }}">Kanalseiten</a> sehen Sie vorab, was gebraucht wird.</p>
    <p><strong>Shopify:</strong> Sie legen im Dev Dashboard von Shopify eine App für Ihren eigenen Shop an und tragen Client ID und Client Secret zusammen mit Ihrer Shop-Adresse in 34Pazar ein. Programmieren ist nicht nötig, das Formular führt Sie durch jeden Schritt. Hat Ihr Shop mehrere Standorte, wählen Sie den, dessen Bestand 34Pazar abgleichen soll.</p>

    <h2>3. Produkte importieren</h2>
    <p>Öffnen Sie <strong>{{ $ekran('Toplu içe aktarma', 'Bulk import', 'Import') }}</strong> und wählen Sie Ihren Shop. Die Produkte werden über die SKU zugeordnet und mit dem Angebot auf dem Kanal verknüpft, nichts wird doppelt angelegt. Alternativ laden Sie eine CSV-Datei hoch oder legen Produkte von Hand an.</p>

    <h2>4. Bestand prüfen</h2>
    <p>Vergleichen Sie unter <strong>{{ $ekran('Ürünler', 'Products', 'Produkte') }}</strong> die Mengen mit Ihrem Lager. Zum Korrigieren klicken Sie auf die Bestandszahl und geben ein, was tatsächlich da ist.</p>

    <h2>5. Weiteren Kanal verbinden</h2>
    <p>Wiederholen Sie Schritt 2 für den nächsten Marktplatz oder Shop. Wie viele Shops möglich sind, hängt von Ihrem <a href="{{ $u('pricing') }}">Tarif</a> ab.</p>

    <h2>6. Senden einschalten</h2>
    <p>Jede Verbindung hat eigene Schalter für Bestand, Preise und das Veröffentlichen von Produkten. Bei den meisten Kanälen sind sie zunächst aus, bei Shopify sind Bestand und Preise bereits an. Schalten Sie sie ein, sobald die Mengen stimmen.</p>

    <h2>7. Produkte an einen Marktplatz senden</h2>
    <p>Verlangt der Marktplatz eine Kategorie, ordnen Sie sie unter <strong>{{ $ekran('Kategori eşleştirme', 'Category mapping', 'Kategoriezuordnung') }}</strong> zu. Öffnen Sie dann das Produkt, wechseln Sie zu den Kanälen und senden Sie es. Sie sehen, ob es im Verkauf ist, auf Freigabe wartet oder abgelehnt wurde, samt Begründung des Kanals.</p>

    <h2>Brauchen Sie Hilfe?</h2>
    <p>Lesen Sie die <a href="{{ $u('faq') }}">häufigen Fragen</a> oder schreiben Sie an <a href="mailto:{{ config('site.contact_email') }}">{{ config('site.contact_email') }}</a>.</p>
@else
    <p>This guide takes you from a new account to your first synced product.</p>

    <h2>1. Create your account</h2>
    <p><a href="{{ route('register') }}">Sign up</a> with your name and email. The free plan needs no card. 34Pazar is a web app: it runs in your browser at 34pazar.com, with nothing to install.</p>

    <h2>2. Connect your first store</h2>
    <p>Open <strong>{{ $ekran('Kanallar', 'Channels', 'Kanäle') }}</strong>, choose <strong>{{ $ekran('Mağaza bağla', 'Connect store', 'Shop verbinden') }}</strong> and pick your channel. The form lists what it needs and where to find it, and the connection is tested as soon as you save. Each <a href="{{ $u('channels') }}">channel page</a> shows the same details in advance.</p>
    <p><strong>Shopify:</strong> you create an app for your own store in Shopify's Dev Dashboard and paste its Client ID and Client secret into 34Pazar, together with your store address. No coding is needed and the form walks you through each step. If your store has more than one location, choose the one 34Pazar should keep in sync.</p>

    <h2>3. Import your products</h2>
    <p>Go to <strong>{{ $ekran('Toplu içe aktarma', 'Bulk import', 'Import') }}</strong> and pick your store. Products are matched by SKU and linked to their listing on the channel, so nothing is created twice. You can also upload a CSV file or add products by hand.</p>

    <h2>4. Check your stock</h2>
    <p>On <strong>{{ $ekran('Ürünler', 'Products', 'Produkte') }}</strong>, compare the counts with your shelf. To correct one, click the stock number and enter what you have.</p>

    <h2>5. Connect your next channel</h2>
    <p>Repeat step 2 for the next marketplace or store. How many stores you can connect depends on your <a href="{{ $u('pricing') }}">plan</a>.</p>

    <h2>6. Turn on sending</h2>
    <p>Each connection has its own switches for stock, prices and product publishing. On most channels they start off; on Shopify, stock and price start on. Turn them on once the counts are right.</p>

    <h2>7. Send products to a marketplace</h2>
    <p>Map your categories on <strong>{{ $ekran('Kategori eşleştirme', 'Category mapping', 'Kategoriezuordnung') }}</strong> if the marketplace requires it. Then open the product, go to its channels and send it. You will see whether it is on sale, waiting for approval or rejected, with the reason the channel gave.</p>

    <h2>Need help?</h2>
    <p>See the <a href="{{ $u('faq') }}">FAQ</a> or write to <a href="mailto:{{ config('site.contact_email') }}">{{ config('site.contact_email') }}</a>.</p>
@endif
@endsection
