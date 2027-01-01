@extends('site.guide.layout')

@section('description', $lang === 'de' ? 'Dokumentation zu 34Pazar: die Bereiche des Panels, der Bestandsabgleich, Kanäle, Tarife, Zahlung und Datenschutz.' : '34Pazar documentation: the screens of the panel, how stock sync works, channels, plans, billing and data handling.')

@section('help_body')
@if ($lang === 'de')
    <p>Neu bei 34Pazar? Beginnen Sie mit <a href="{{ $u('getting-started') }}">Erste Schritte</a>. Hier lesen Sie, was die einzelnen Bereiche zeigen und wie das Panel arbeitet.</p>

    <h2>{{ $ekran('Ana sayfa', 'Home', 'Startseite') }}</h2>
    <p>Bestellungen und Umsatz des Tages sowie eine Aufgabenliste: Überverkäufe, offene Sendungen, Bestellungen mit unbekannten Produkten und abgelehnte Produkte. Jeder Eintrag führt zur passenden Ansicht.</p>

    <h2>{{ $ekran('Ürünler', 'Products', 'Produkte') }}</h2>
    <p>Alle Produkte mit Preis, verfügbarer Menge und Status je Kanal. Klicken Sie auf die Bestandszahl, um eine Zählung einzutragen. Die Differenz wird festgehalten und an Ihre Kanäle gesendet.</p>
    <p>Über <strong>{{ $ekran('Toplu içe aktarma', 'Bulk import', 'Import') }}</strong> übernehmen Sie Produkte aus einem verbundenen Kanal oder einer CSV-Datei. Pflichtspalten sind sku, title, price und stock. Optional sind description, brand, barcode und category.</p>

    <h2>{{ $ekran('Siparişler', 'Orders', 'Bestellungen') }}</h2>
    <p>Bestellungen aller Kanäle in einer Liste. Sie sehen, ob der Bestand abgezogen wurde, ob ein Überverkauf vorliegt oder ein Produkt im Katalog fehlt. In der Bestellung stehen Positionen und Verlauf. Unterstützt der Kanal das, geht die eingetragene Sendungsnummer dorthin und die Bestellung gilt als versendet. Andernfalls weist die Bestellung Sie auf das Panel des Kanals hin.</p>

    <h2>{{ $ekran('Kanallar', 'Channels', 'Kanäle') }}</h2>
    <p>Ihre verbundenen Shops, der Zustand der Verbindung, die Möglichkeiten des Kanals und die Schalter für das Senden von Bestand, Preisen und Produkten.</p>

    <h2>{{ $ekran('Kanal onayları', 'Channel approvals', 'Freigaben') }}</h2>
    <p>Produkte, die auf die Freigabe des Marktplatzes warten, und abgelehnte Produkte mit der Begründung des Marktplatzes.</p>

    <h2>Prüfungen und Fehler</h2>
    <ul>
        <li><strong>{{ $ekran('Gönderilemeyenler', 'Failed updates', 'Fehlgeschlagene Übertragungen') }}</strong>: Änderungen an Bestand, Preis oder Produkt, die ein Kanal nicht angenommen hat, mit Grund und erneutem Versuch.</li>
        <li><strong>{{ $ekran('Fiyat ve stok kontrolü', 'Price and stock check', 'Preis- und Bestandsprüfung') }}</strong>: Abweichungen zwischen 34Pazar und dem Kanal. Der Bestand wird automatisch korrigiert, beim Preis entscheiden Sie, welcher gilt.</li>
        <li><strong>{{ $ekran('Kategori eşleştirme', 'Category mapping', 'Kategoriezuordnung') }}</strong>: Kategorien und Merkmale den Vorgaben des Marktplatzes zuordnen, sofern er das verlangt.</li>
    </ul>

    <h2>So funktioniert der Bestandsabgleich</h2>
    <ul>
        <li>34Pazar führt je Produkt einen Bestand. Bestellungen, Stornos, Retouren und Ihre Zählungen ändern ihn.</li>
        <li>Nach jeder Änderung geht die neue verfügbare Menge an alle verbundenen Kanäle, bei denen das Senden des Bestands eingeschaltet ist.</li>
        <li>Bestellungen werden alle 5 Minuten abgerufen. Kanäle mit Benachrichtigungen melden sie sofort.</li>
        <li>Ein negativer Bestand (Überverkauf) wird als null an die Kanäle gesendet.</li>
        <li>Beim Import eines vorhandenen Produkts wird Ihr Bestand nie mit der Zahl des Kanals überschrieben.</li>
    </ul>

    <h2>Tarife und Zahlung</h2>
    <p>Die Tarife unterscheiden sich bei Produkten, verbundenen Shops, Benutzern und E-Rechnungen, siehe <a href="{{ $u('pricing') }}">Preise</a>. Kostenpflichtige Tarife zahlen Sie monatlich per Karte auf der Seite von Stripe. Wechseln oder kündigen können Sie unter <strong>{{ $ekran('Abonelik', 'Subscription', 'Abo') }}</strong>. Ein gekündigter Tarif läuft bis zum Ende des bezahlten Zeitraums, danach gilt der kostenlose Tarif.</p>

    <h2>Daten und Datenschutz</h2>
    <p>Zugangsdaten der Kanäle werden verschlüsselt gespeichert. Name, E-Mail, Telefonnummer und Adresse des Käufers stehen nicht in der Bestellung. Mehr dazu unter <a href="{{ $u('security') }}">Sicherheit</a> und in den <a href="{{ route('site.legal', 'privacy') }}">Datenschutzhinweisen (Englisch)</a>.</p>

    <h2>Konto schließen</h2>
    <p>Soll Ihr 34Pazar-Konto vollständig geschlossen werden, schreiben Sie an <a href="mailto:{{ config('site.contact_email') }}">{{ config('site.contact_email') }}</a>.</p>
@else
    <p>New to 34Pazar? Start with <a href="{{ $u('getting-started') }}">Getting started</a>. This page describes each screen and how the panel behaves.</p>

    <h2>{{ $ekran('Ana sayfa', 'Home', 'Startseite') }}</h2>
    <p>Today's orders and sales, and a to-do list: oversold items, orders waiting to ship, orders with products the panel doesn't recognise, and products a channel rejected. Each item links to the screen where you fix it.</p>

    <h2>{{ $ekran('Ürünler', 'Products', 'Produkte') }}</h2>
    <p>Every product with its price, available stock and status on each channel. Click a stock number to count stock in place; the difference is recorded and sent to your channels.</p>
    <p><strong>{{ $ekran('Toplu içe aktarma', 'Bulk import', 'Import') }}</strong> brings products in from a connected channel or a CSV file. The file needs the columns sku, title, price and stock; description, brand, barcode and category are optional.</p>

    <h2>{{ $ekran('Siparişler', 'Orders', 'Bestellungen') }}</h2>
    <p>Orders from all channels in one list, showing whether stock was deducted, the order is oversold or a product is not in your catalogue. Open an order to see its items and history. Where the channel accepts it, the tracking number you enter is sent there and the order is marked as shipped; otherwise the order tells you to use the channel's own panel.</p>

    <h2>{{ $ekran('Kanallar', 'Channels', 'Kanäle') }}</h2>
    <p>Your connected stores, their connection health, what each channel supports, and the switches for sending stock, prices and products.</p>

    <h2>{{ $ekran('Kanal onayları', 'Channel approvals', 'Freigaben') }}</h2>
    <p>Products waiting for a marketplace's approval, and rejected products with the reason the marketplace gave.</p>

    <h2>Checks and errors</h2>
    <ul>
        <li><strong>{{ $ekran('Gönderilemeyenler', 'Failed updates', 'Fehlgeschlagene Übertragungen') }}</strong>: stock, price or product updates a channel did not accept, with the reason and a retry button.</li>
        <li><strong>{{ $ekran('Fiyat ve stok kontrolü', 'Price and stock check', 'Preis- und Bestandsprüfung') }}</strong>: differences between 34Pazar and a channel. Stock is corrected automatically; for prices you decide which one applies.</li>
        <li><strong>{{ $ekran('Kategori eşleştirme', 'Category mapping', 'Kategoriezuordnung') }}</strong>: map your categories and attributes to the marketplace's, where it requires them.</li>
    </ul>

    <h2>How stock sync works</h2>
    <ul>
        <li>34Pazar holds one stock count per product. Orders, cancellations, returns and your own counts change it.</li>
        <li>After every change, the new available quantity is sent to each connected channel that has stock sending turned on.</li>
        <li>Orders are fetched every 5 minutes, or arrive right away on channels that send notifications.</li>
        <li>A negative balance (oversold) is sent to channels as zero.</li>
        <li>Importing an existing product never overwrites your stock count with the channel's number.</li>
    </ul>

    <h2>Plans and billing</h2>
    <p>Plans differ by products, connected stores, users and e-invoices; see <a href="{{ $u('pricing') }}">pricing</a>. Paid plans are billed monthly by card on Stripe's payment page. Change or cancel under <strong>{{ $ekran('Abonelik', 'Subscription', 'Abo') }}</strong>; a cancelled plan runs until the end of the paid period, then your account moves to the free plan.</p>

    <h2>Data and privacy</h2>
    <p>Channel credentials are stored encrypted. Buyer names, emails, phone numbers and addresses are not kept with orders. More on the <a href="{{ $u('security') }}">security page</a> and in the <a href="{{ route('site.legal', 'privacy') }}">Privacy Policy</a>.</p>

    <h2>Closing your account</h2>
    <p>To close your 34Pazar account entirely, write to <a href="mailto:{{ config('site.contact_email') }}">{{ config('site.contact_email') }}</a>.</p>
@endif
@endsection
