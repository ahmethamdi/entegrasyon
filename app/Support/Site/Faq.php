<?php

declare(strict_types=1);

namespace App\Support\Site;

/**
 * Genel sık sorulanlar — ana sayfa (kısa liste) ve /sss (tamamı) AYNI
 * kaynaktan okur (6 Kas 2026 · site sprint 1; önceden ana sayfanın içinde
 * yazılıydı). Üç dil: TR · EN · DE.
 *
 * Cevaplar YALNIZ doğrulanmış şeyleri söyler:
 *   - Kanal adları veritabanından; kapalı kanal hiç anılmaz, doğrulama
 *     düzeyi yazılmaz (1 Oca 2027 kararı).
 *   - E-fatura cevabı ilk faturayı birlikte kurmayı önerir.
 *   - "Kart bilgisi gerekmez" yalnız ücretsiz paket varsa (kayıt formu
 *     ödeme sormuyor). Aylık abonelik ve "istediğin zaman iptal" kullanım
 *     koşullarındaki maddelerle aynı.
 *   - Panel dili `app.english_panel` ayarından: İngilizce panel kapalıyken
 *     EN/DE ziyaretçiye panelin Türkçe olduğu açıkça söylenir.
 */
final class Faq
{
    /**
     * @param  list<array<string, mixed>>  $plans  SiteController::planList()
     * @param  list<array<string, mixed>>  $channels  SiteController::channelList()
     * @return list<array{q: string, a: string}>
     */
    public static function general(array $plans, array $channels, string $lang = 'tr'): array
    {
        $t = SiteText::picker($lang);
        $names = SiteText::join(array_column(array_filter($channels, fn (array $c): bool => (bool) $c['available']), 'name'), $lang);
        $freePlan = collect($plans)->first(fn (array $p): bool => (float) $p['priceMonthly'] === 0.0);
        $email = (string) config('site.contact_email');
        $screen = SiteText::screen('Abonelik', 'Subscription', 'Abo', $lang);

        $faqs = [
            [
                'q' => $t('34Pazar ne işe yarar?', 'What does 34Pazar do?', 'Was macht 34Pazar?'),
                'a' => $t(
                    'Birden fazla kanalda satış yapıyorsan stoğunu, ürünlerini, fiyatlarını ve siparişlerini tek panelden yönetirsin. Bir kanalda satılan ürünün stoğu diğer kanallarda da düşer.',
                    'If you sell on more than one channel, you manage stock, products, prices and orders from one panel. When an item sells on one channel, its stock goes down on the others too.',
                    'Wenn Sie auf mehreren Kanälen verkaufen, verwalten Sie Bestand, Produkte, Preise und Bestellungen in einem Panel. Wird ein Artikel auf einem Kanal verkauft, sinkt der Bestand auch auf den anderen.',
                ),
            ],
        ];

        if ($names !== '') {
            $faqs[] = [
                'q' => $t('Hangi kanallarla çalışıyor?', 'Which channels does it support?', 'Welche Kanäle werden unterstützt?'),
                'a' => $t(
                    "{$names}. Her kanalın sayfasında stok, sipariş, fiyat ve kargoda neler yapabildiğin satır satır yazar.",
                    "{$names}. Each channel page lists what you can do there with stock, orders, prices and shipping.",
                    "{$names}. Auf der Seite jedes Kanals steht, was dort bei Bestand, Bestellungen, Preisen und Versand möglich ist.",
                ),
            ];
        }

        if ($freePlan) {
            $products = $freePlan['productLimit'];
            $stores = $freePlan['channelLimit'];
            $number = fn (int $v): string => SiteText::number($v, $lang);
            $tr = ($products === null ? 'sınırsız ürün' : $number($products).' ürün').' ve '.($stores === null ? 'sınırsız kanal' : $number($stores).' kanal');
            $en = ($products === null ? 'unlimited products' : $number($products).' products').' and '.($stores === null ? 'unlimited channels' : $number($stores).($stores === 1 ? ' channel' : ' channels'));
            $de = ($products === null ? 'unbegrenzt viele Produkte' : $number($products).' Produkte').' und '.($stores === null ? 'unbegrenzt viele Kanäle' : $number($stores).($stores === 1 ? ' Kanal' : ' Kanäle'));

            $faqs[] = [
                'q' => $t('Kart bilgisi vermeden başlayabilir miyim?', 'Can I start without a card?', 'Kann ich ohne Kreditkarte starten?'),
                'a' => $t(
                    "Evet. {$freePlan['name']} paketle kart bilgisi girmeden başlarsın. Bu pakette {$tr} hakkın var.",
                    "Yes. The {$freePlan['name']} plan needs no card and includes {$en}.",
                    "Ja. Für den Tarif „{$freePlan['name']}“ brauchen Sie keine Karte. Er enthält {$de}.",
                ),
            ];
        }

        $faqs[] = [
            'q' => $t('Yıllık ödeme zorunlu mu?', 'Do I have to pay yearly?', 'Muss ich jährlich zahlen?'),
            'a' => $t(
                'Hayır. Ücretli paketler aylık abonelikle çalışır. Aboneliğini istediğin zaman iptal edebilirsin; iptal, ödemesi yapılmış dönemin sonunda geçerli olur.',
                'No. Paid plans are monthly subscriptions. You can cancel at any time; cancellation takes effect at the end of the paid period.',
                'Nein. Kostenpflichtige Tarife sind Monatsabos. Sie können jederzeit kündigen, die Kündigung gilt zum Ende des bezahlten Zeitraums.',
            ),
        ];
        $faqs[] = [
            'q' => $t('Bir kanalda satış olunca diğerlerinde ne olur?', 'What happens on other channels after a sale?', 'Was passiert nach einem Verkauf auf den anderen Kanälen?'),
            'a' => $t(
                'Stok tek bir yerde tutulur. Ürün hangi kanalda satılırsa satılsın adet oradan düşer ve yeni adet bağlı kanallara gönderilir. Siparişler 5 dakikada bir alınır; yeni sayı genelde birkaç dakika içinde kanallara gider.',
                'Stock is kept in one place. Whichever channel the item sells on, the count is reduced there and the new number is sent to your connected channels. Orders are fetched every 5 minutes and the new number usually reaches the channels within a few minutes.',
                'Der Bestand wird an einer Stelle geführt. Egal wo der Artikel verkauft wird, die Menge sinkt dort und die neue Zahl geht an die verbundenen Kanäle. Bestellungen werden alle 5 Minuten abgerufen, die neue Zahl erreicht die Kanäle meist innerhalb weniger Minuten.',
            ),
        ];
        $faqs[] = [
            'q' => $t('Yine de fazla satış olabilir mi?', 'Can overselling still happen?', 'Kann es trotzdem zu Überverkäufen kommen?'),
            'a' => $t(
                'Nadiren olabilir: iki kanalda neredeyse aynı anda satış olursa ya da bir kanal satışı geç bildirirse. Böyle bir durumda ürün panelinde kırmızıyla en üstte görünür; stoğu düzeltir ya da müşteriye haber verirsin.',
                'Rarely: if two channels sell at almost the same moment or a channel reports a sale late. The item then shows in red at the top of your panel so you can fix stock or inform the customer.',
                'Selten, etwa wenn zwei Kanäle fast gleichzeitig verkaufen oder ein Kanal einen Verkauf verspätet meldet. Der Artikel steht dann rot markiert ganz oben im Panel, und Sie können den Bestand anpassen oder den Kunden informieren.',
            ),
        ];
        $faqs[] = [
            'q' => $t('Her kanalda farklı fiyat kullanabilir miyim?', 'Can I use different prices per channel?', 'Kann ich je Kanal andere Preise verwenden?'),
            'a' => $t(
                'Evet. Kanal başına yüzde ya da tutar farkı ve yuvarlama tanımlarsın; bir ürüne o kanal için elle fiyat da girebilirsin. Alış maliyetini girdiysen maliyetin altına düşen fiyat kanala gönderilmez.',
                'Yes. Set a percentage or fixed difference and rounding per channel, or enter a manual channel price for a product. If you entered a cost price, a price below cost is never sent.',
                'Ja. Sie legen je Kanal einen prozentualen oder festen Aufschlag und die Rundung fest oder geben für ein Produkt einen eigenen Kanalpreis ein. Ist der Einkaufspreis hinterlegt, wird kein Preis darunter gesendet.',
            ),
        ];
        $faqs[] = [
            'q' => $t('Kanalın kendi panelinde fiyat değiştirirsem ne olur?', 'What if I change a price in the channel\'s own panel?', 'Was ist, wenn ich einen Preis direkt beim Kanal ändere?'),
            'a' => $t(
                'Değişikliğini sessizce ezmeyiz. Farkı gördüğümüzde sana gösteririz; hangi fiyatın geçerli olacağına sen karar verirsin.',
                'We never overwrite it silently. When we see the difference we show it to you, and you decide which price applies.',
                'Wir überschreiben ihn nicht stillschweigend. Sobald wir die Abweichung sehen, zeigen wir sie Ihnen, und Sie entscheiden, welcher Preis gilt.',
            ),
        ];
        $faqs[] = [
            'q' => $t('Teknik bilgi gerekiyor mu?', 'Do I need technical skills?', 'Brauche ich technische Kenntnisse?'),
            'a' => $t(
                'Kod yazman gerekmez. Bir kanalı bağlamak için o kanalın satıcı panelinden API anahtarı gibi birkaç bilgiyi alıp bağlantı formuna yapıştırırsın; form hangi bilgiyi istediğini tek tek gösterir.',
                'No coding. To connect a channel you copy a few details such as an API key from its seller panel into the connection form, which tells you exactly what it needs.',
                'Programmieren müssen Sie nicht. Um einen Kanal zu verbinden, kopieren Sie einige Angaben wie den API-Schlüssel aus dem Händlerbereich in das Formular. Es zeigt Ihnen Schritt für Schritt, was gebraucht wird.',
            ),
        ];

        // E-fatura: düzey rozeti yazılmaz (1 Oca 2027 kararı). Gerçek hesapta
        // doğrulanana kadar ilk fatura satıcıyla birlikte kurulur.
        if (app(SiteProof::class)->service('Nilvera e-fatura') !== null) {
            $faqs[] = [
                'q' => $t('E-fatura kesebiliyor muyum?', 'Can I issue e-invoices?', 'Kann ich türkische E-Rechnungen ausstellen?'),
                'a' => $t(
                    'Kendi Nilvera hesabını bağlayıp e-fatura ve e-arşivi 34Pazar panelinden kesersin. İlk faturandan önce bize yaz, kurulumu birlikte yapalım.',
                    'Connect your own Nilvera account and issue Turkish e-invoices (e-Fatura and e-Arşiv) from the 34Pazar panel. Write to us before your first invoice and we will set it up together.',
                    'Sie verbinden Ihr eigenes Nilvera-Konto und stellen e-Fatura und e-Arşiv im 34Pazar-Panel aus. Schreiben Sie uns vor der ersten Rechnung, wir richten es gemeinsam ein.',
                ),
            ];
        }

        $faqs[] = [
            'q' => $t('Müşterilerimin kişisel bilgilerini saklıyor musunuz?', 'Do you store my customers\' personal data?', 'Speichern Sie personenbezogene Daten meiner Kunden?'),
            'a' => $t(
                'Siparişte alıcının adı, telefonu, e-postası ve adresi tutulmaz; yalnız bir müşteri referansı kalır.',
                'Orders do not keep the buyer\'s name, phone number, email or address, only a customer reference.',
                'In der Bestellung werden Name, Telefonnummer, E-Mail und Adresse des Käufers nicht gespeichert, nur eine Kundenreferenz.',
            ),
        ];

        if ($lang !== 'tr') {
            $faqs[] = [
                'q' => $t('', 'Which language is the panel in?', 'In welcher Sprache ist das Panel?'),
                'a' => config('app.english_panel')
                    ? $t('', 'English and Turkish. You switch at the bottom of the left menu.', 'Englisch und Türkisch. Sie wechseln die Sprache unten im linken Menü.')
                    : $t('', 'The panel is currently in Turkish. This website is available in English so you can see what it does before you start.', 'Das Panel ist derzeit auf Türkisch. Diese Website gibt es auf Deutsch, damit Sie vorab sehen, was es kann.'),
            ];
        }

        $faqs[] = [
            'q' => $t('Hesabımı nasıl kapatırım?', 'How do I close my account?', 'Wie schließe ich mein Konto?'),
            'a' => $t(
                "Aboneliğini Abonelik ekranından iptal edersin. Hesabının tamamen kapatılması için {$email} adresine yazman yeterli.",
                "Cancel your subscription on the {$screen} screen. To close the account completely, write to {$email}.",
                "Das Abo kündigen Sie im Panel unter „{$screen}“. Soll das Konto vollständig geschlossen werden, schreiben Sie an {$email}.",
            ),
        ];

        return $faqs;
    }
}
