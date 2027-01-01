@extends('site.guide.layout')

@section('description', $lang === 'de' ? 'Was sich in 34Pazar geändert hat: neue Funktionen und Verbesserungen.' : 'What changed in 34Pazar: new features and improvements.')

@section('help_body')
@if ($lang === 'de')
    <h2><time datetime="2026-12-30">30. Dezember 2026</time></h2>
    <ul>
        <li>Bestandsprognose: wie viele Tage Ihr Bestand beim aktuellen Absatz reicht, mit Vorschlag für die Nachbestellung.</li>
    </ul>

    <h2><time datetime="2026-12-05">5. Dezember 2026</time></h2>
    <ul>
        <li>Peaksite-Shops lassen sich verbinden: Produkte, Bestand, Preise, Bestellungen und Sendungsnummern.</li>
    </ul>

    <h2><time datetime="2026-11-17">17. November 2026</time></h2>
    <ul>
        <li>Preis, Einkaufspreis und Bestand direkt in der Produktliste bearbeiten.</li>
        <li>Gewinnübersicht: Provision, Versand und Einkaufspreis nach Kanal, Kategorie und Marke.</li>
    </ul>

    <h2><time datetime="2026-11-05">5. November 2026</time></h2>
    <ul>
        <li>Shopify-Shops verbinden Sie über Ihre eigene App, mit Schritt-für-Schritt-Anleitung im Formular.</li>
    </ul>

    <h2><time datetime="2026-10-24">24. Oktober 2026</time></h2>
    <ul>
        <li>Sets: Der Bestand ergibt sich aus den enthaltenen Produkten und wird beim Verkauf dort abgezogen.</li>
        <li>Türkische E-Rechnungen (e-Fatura und e-Arşiv) über Ihr eigenes Nilvera-Konto.</li>
    </ul>

    <h2><time datetime="2026-10-23">23. Oktober 2026</time></h2>
    <ul>
        <li>Team einladen und Rollen vergeben.</li>
        <li>Automatische Währungsumrechnung für internationale Marktplätze.</li>
        <li>Sendungen mit Yurtiçi und Aras über Ihren eigenen Vertrag, für WooCommerce-Bestellungen.</li>
    </ul>

    <h2><time datetime="2026-10-14">14. Oktober 2026</time></h2>
    <ul>
        <li>Preise und Bestand gesammelt in Excel bearbeiten, mit Vorschau vor jeder Änderung.</li>
        <li>Produkte, Bestand und Preise aus der XML-Liste des Lieferanten.</li>
        <li>Retouren und Kundenfragen der Marktplätze im Panel.</li>
    </ul>

    <h2><time datetime="2026-10-11">11. Oktober 2026</time></h2>
    <ul>
        <li>Produkte mit Varianten auf Hepsiburada und n11 veröffentlichen.</li>
        <li>Trendyol-Versandetiketten gesammelt drucken, dazu eine Pickliste.</li>
    </ul>

    <h2><time datetime="2026-10-05">5. Oktober 2026</time></h2>
    <ul>
        <li>Produkte und Bestand in einer Ansicht: Menge und Kanalstatus nebeneinander, Zählung direkt in der Liste.</li>
        <li>Produktbilder werden aus Ihrem Shop importiert und an Trendyol gesendet.</li>
    </ul>

    <h2><time datetime="2026-10-04">4. Oktober 2026</time></h2>
    <ul>
        <li>Sendungsnummern in 34Pazar eintragen, sie gehen an Ihren Shop.</li>
        <li>Bestellungen mit noch unbekannten Produkten werden zugeordnet, sobald das Produkt angelegt ist.</li>
        <li>Freigabestatus und Ablehnungsgründe für Trendyol-Produkte.</li>
    </ul>
@else
    <h2><time datetime="2026-12-30">30 December 2026</time></h2>
    <ul>
        <li>Stock forecast: how many days your stock will last at the current sales rate, with a suggested order quantity.</li>
    </ul>

    <h2><time datetime="2026-12-05">5 December 2026</time></h2>
    <ul>
        <li>Peaksite stores can be connected: products, stock, prices, orders and tracking numbers.</li>
    </ul>

    <h2><time datetime="2026-11-17">17 November 2026</time></h2>
    <ul>
        <li>Edit price, purchase cost and stock count directly in the product list.</li>
        <li>Profit panel: commission, shipping and purchase cost by channel, category and brand.</li>
    </ul>

    <h2><time datetime="2026-11-05">5 November 2026</time></h2>
    <ul>
        <li>Shopify stores connect with the seller's own app, with step-by-step instructions in the form.</li>
    </ul>

    <h2><time datetime="2026-10-24">24 October 2026</time></h2>
    <ul>
        <li>Bundles: stock is calculated from the products inside and deducted from them on sale.</li>
        <li>Turkish e-invoices (e-Fatura and e-Arşiv) from your own Nilvera account.</li>
    </ul>

    <h2><time datetime="2026-10-23">23 October 2026</time></h2>
    <ul>
        <li>Invite your team and give each person a role.</li>
        <li>Automatic currency conversion for international marketplaces.</li>
        <li>Yurtiçi and Aras shipments on your own contract, for WooCommerce orders.</li>
    </ul>

    <h2><time datetime="2026-10-14">14 October 2026</time></h2>
    <ul>
        <li>Bulk price and stock editing in Excel, with a preview before anything changes.</li>
        <li>Products, stock and prices from a supplier's XML feed.</li>
        <li>Marketplace returns and customer questions in the panel.</li>
    </ul>

    <h2><time datetime="2026-10-11">11 October 2026</time></h2>
    <ul>
        <li>Publish products with variants to Hepsiburada and n11.</li>
        <li>Trendyol shipping labels in bulk and a picking list.</li>
    </ul>

    <h2><time datetime="2026-10-05">5 October 2026</time></h2>
    <ul>
        <li>Products and stock are one screen: see stock and channel status together and count stock in place.</li>
        <li>Product images are imported from your store and sent to Trendyol.</li>
    </ul>

    <h2><time datetime="2026-10-04">4 October 2026</time></h2>
    <ul>
        <li>Enter tracking numbers in 34Pazar and they are sent to your store.</li>
        <li>Orders that arrive before their product exists in your catalogue are matched once the product is added.</li>
        <li>Product approval tracking and rejection reasons for Trendyol.</li>
    </ul>
@endif
@endsection
