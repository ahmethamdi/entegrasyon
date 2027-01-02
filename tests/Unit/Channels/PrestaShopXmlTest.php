<?php

declare(strict_types=1);

namespace Tests\Unit\Channels;

use App\Domain\Channels\Adapters\PrestaShop\PrestaShopPrice;
use App\Domain\Channels\Adapters\PrestaShop\PrestaShopXml;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** PrestaShop XML güvenliği (XXE, kaçış) ve KDV çevirisi — ağ ve veritabanı yok. */
final class PrestaShopXmlTest extends TestCase
{
    /** Değer metin düğümüdür: `&` ve `<` gövdeyi bozmaz, yeni alan açmaz. */
    #[Test]
    public function values_are_escaped(): void
    {
        $evil = 'A & B</tracking_number><id_order>999</id_order>';
        $xml = PrestaShopXml::build('order_carrier', ['id' => 5, 'tracking_number' => $evil]);
        $record = simplexml_load_string($xml)->order_carrier;

        $this->assertSame($evil, (string) $record->tracking_number);
        $this->assertCount(2, $record->children());
    }

    /** Dış varlık taşıyan yanıt ayrıştırılmadan reddedilir. */
    #[Test]
    #[DataProvider('hostileDocuments')]
    public function a_document_with_a_doctype_is_refused(string $xml): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('PrestaShop yanıtı');

        PrestaShopXml::merge($xml, 'product', ['price' => '1'], []);
    }

    /** @return iterable<string, array{0: string}> */
    public static function hostileDocuments(): iterable
    {
        $body = '<prestashop><product><id>1</id><reference>&x;</reference></product></prestashop>';

        yield 'dosya okuyan dış varlık' => ['<?xml version="1.0"?><!DOCTYPE p [<!ENTITY x SYSTEM "file:///etc/passwd">]>'.$body];
        yield 'küçük harfli doctype' => ['<?xml version="1.0"?><!doctype p [<!ENTITY x "a">]>'.$body];
        // Metin araması UTF-16'da `<!DOCTYPE` görmez; ikinci kapı yakalar.
        yield 'kodlamayla gizlenmiş doctype' => [mb_convert_encoding(
            '<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE p [<!ENTITY x "a">]>'.$body, 'UTF-16', 'UTF-8',
        )];
    }

    /** Hata sayfası ya da eksik kayıt yazma gövdesine DÖNÜŞMEZ. */
    #[Test]
    #[DataProvider('unusableDocuments')]
    public function an_unusable_response_never_becomes_a_write_body(string $xml): void
    {
        $this->expectException(RuntimeException::class);

        PrestaShopXml::merge($xml, 'product', ['price' => '1'], []);
    }

    /** @return iterable<string, array{0: string}> */
    public static function unusableDocuments(): iterable
    {
        yield 'boş' => [''];
        yield 'bakım sayfası' => ['<html><body>Bakımdayız</body></html>'];
        yield 'yarım belge' => ['<prestashop><product><id>1</id>'];
        yield 'kimliksiz kayıt' => ['<prestashop><product><price>5</price></product></prestashop>'];
    }

    /** Diller ve öteki alanlar aynen kalır, yalnız istenen değişir. */
    #[Test]
    public function merging_keeps_every_other_field(): void
    {
        $xml = '<prestashop><product><id>1</id><name><language id="1">Cup</language><language id="2"><![CDATA[Kupa & Çay]]></language></name>'
            .'<price>10</price><quantity>4</quantity><low_stock_threshold/><associations><x/></associations></product></prestashop>';

        $record = simplexml_load_string(PrestaShopXml::merge($xml, 'product', ['price' => '12.5'], ['quantity', 'associations'], ['low_stock_threshold']))->product;

        $this->assertSame('12.5', (string) $record->price);
        $this->assertSame('Kupa & Çay', (string) $record->name->language[1]);
        $this->assertSame('2', (string) $record->name->language[1]['id']);
        $this->assertSame(['id', 'name', 'price'], array_keys(get_object_vars($record)));
    }

    /** Oran kanalın iki fiyatının bölümüdür; sonuç kuruşu kuruşuna döner. */
    #[Test]
    #[DataProvider('prices')]
    public function the_vat_rate_is_derived_and_round_trips(float $net, float $rate, string $target): void
    {
        $price = PrestaShopPrice::fromRecord([
            PrestaShopPrice::NET => number_format($net, 6, '.', ''),
            PrestaShopPrice::GROSS => number_format($net * (1 + $rate / 100), 6, '.', ''),
            PrestaShopPrice::FULL => number_format($net * (1 + $rate / 100) + 1.5, 6, '.', ''),
        ]);

        $this->assertNotNull($price);
        $this->assertEqualsWithDelta($rate, $price->ratePercent, 0.0005);
        $this->assertSame($target, $price->gross((float) $price->net($target)));
    }

    /** @return iterable<string, array{0: float, 1: float, 2: string}> */
    public static function prices(): iterable
    {
        yield '%20' => [99.916667, 20.0, '119.90'];
        yield '%10' => [33.333333, 10.0, '199.99'];
        yield '%5,5 (Fransa)' => [7.109005, 5.5, '12349.95'];
        yield '%0' => [50.0, 0.0, '49.90'];
    }

    /** Oran güvenle çıkmıyorsa nesne yoktur → fiyat yazılmaz. */
    #[Test]
    public function an_unreliable_rate_yields_nothing(): void
    {
        $record = static fn (mixed $net, mixed $gross, mixed $full): array => [
            PrestaShopPrice::NET => $net, PrestaShopPrice::GROSS => $gross, PrestaShopPrice::FULL => $full,
        ];

        $this->assertNull(PrestaShopPrice::fromRecord([]));
        $this->assertNull(PrestaShopPrice::fromRecord($record('', '', '')));
        $this->assertNull(PrestaShopPrice::fromRecord($record('0.000000', '0.000000', '0.000000')));
        $this->assertNull(PrestaShopPrice::fromRecord($record('0.05', '0.06', '0.06')));
        $this->assertNull(PrestaShopPrice::fromRecord($record('100', '90', '90')));
        // Çevre vergisi fiyatın üstündeyse net eksiye düşer.
        $this->assertNull(PrestaShopPrice::fromRecord($record('10', '12', '62'))?->net('49.00'));
    }
}
