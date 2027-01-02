<?php

declare(strict_types=1);

namespace App\Domain\Channels\Adapters\Wix;

use RuntimeException;
use stdClass;

/**
 * Wix ürün gövdesine YALNIZ fiyatı işler — saf, ağ ve veritabanı yok.
 *
 * ⚠️ TAM DEĞİŞTİRME TUZAĞI: Wix'te dizi alanları (`options`,
 * `variantsInfo.variants`) birleştirilmez, EZİLİR ve ikisi birlikte gönderilmek
 * zorundadır. Yalnız fiyatı değişen varyant gönderilseydi öteki varyantlar
 * mağazadan SİLİNİRDİ. Bu yüzden okunan dizinin tamamı geri yazılır.
 *
 * Salt okunur alanlar (stok durumu, kâr, indirimli fiyat) gövdeye konmaz.
 */
final class WixPriceMerger
{
    /**
     * @param  array<string, mixed>  $product  `GET /products/{id}` yanıtındaki ürün
     * @param  array<string, array{price: string, compare_at: ?string}>  $prices  varyant kimliği → fiyat
     * @return array<string, mixed> `PATCH` gövdesindeki `product`
     */
    public static function merge(array $product, array $prices): array
    {
        $variants = self::variants($product);
        $declared = $product['variantSummary']['variantCount'] ?? null;

        // Eksik okunan dizi geri yazılırsa okunmayan varyantlar silinir.
        if ($variants === [] || (is_numeric($declared) && (int) $declared !== count($variants))) {
            throw new RuntimeException('Wix ürünün varyantlarının tamamını döndürmedi; eksik liste geri yazılmaz.');
        }

        $merged = [];

        foreach ($variants as $variant) {
            $id = (string) ($variant['id'] ?? '');

            // Kimliksiz varyant gönderilirse Wix YENİ varyant açar.
            if ($id === '') {
                throw new RuntimeException('Wix varyant kimliği döndürmedi; ürün geri yazılmaz.');
            }

            $merged[] = self::writable($variant, $prices[$id] ?? null);
        }

        return [
            'id' => (string) ($product['id'] ?? ''),
            'revision' => (string) ($product['revision'] ?? ''),
            'options' => array_map(self::option(...), self::rows($product['options'] ?? null)),
            'variantsInfo' => ['variants' => $merged],
        ];
    }

    /**
     * Yazılacak fiyat varyantta geçerli mi? Geçersizse satıcıya gösterilecek sebep.
     *
     * Kampanya korunur: bizde üstü çizili fiyat yoksa Wix'teki kalır. Yeni fiyat
     * onun ÜSTÜNE çıkıyorsa Wix isteği reddeder (428); değeri sessizce silmek
     * satıcının kampanyasını kaldırmak olurdu, bu yüzden kalem hatası verilir.
     *
     * @param  array<string, mixed>  $variant
     * @param  array{price: string, compare_at: ?string}  $price
     */
    public static function violation(array $variant, array $price): ?string
    {
        $compareAt = $price['compare_at'] ?? self::amount($variant, 'compareAtPrice');

        if ($compareAt === null || self::mills($compareAt) >= self::mills($price['price'])) {
            return null;
        }

        return "Yeni fiyat ({$price['price']}), üstü çizili fiyatın ({$compareAt}) üstünde ve Wix bunu kabul etmez. "
            .'Wix\'te ürünün üstü çizili fiyatını kaldır ya da yükselt, sonra yeniden dene.';
    }

    /**
     * @param  array<string, mixed>  $product
     * @return list<array<string, mixed>>
     */
    public static function variants(array $product): array
    {
        return self::rows($product['variantsInfo']['variants'] ?? null);
    }

    /** @param array<string, mixed> $variant */
    public static function amount(array $variant, string $field): ?string
    {
        $amount = $variant['price'][$field]['amount'] ?? null;

        return is_numeric($amount) ? (string) $amount : null;
    }

    /** Wix en çok üç ondalık taşır; karşılaştırma tam sayıyla yapılır. */
    public static function mills(string $amount): int
    {
        return (int) round(((float) $amount) * 1000);
    }

    /**
     * @param  array<string, mixed>  $variant
     * @param  array{price: string, compare_at: ?string}|null  $price
     * @return array<string, mixed>
     */
    private static function writable(array $variant, ?array $price): array
    {
        $actual = $price['price'] ?? self::amount($variant, 'actualPrice');

        if ($actual === null) {
            throw new RuntimeException('Wix varyant fiyatını döndürmedi; ürün geri yazılmaz.');
        }

        $compareAt = $price['compare_at'] ?? self::amount($variant, 'compareAtPrice');
        $cost = $variant['revenueDetails']['cost']['amount'] ?? null;

        $body = [
            'id' => (string) $variant['id'],
            'visible' => $variant['visible'] ?? null,
            'sku' => $variant['sku'] ?? null,
            'barcode' => $variant['barcode'] ?? null,
            'choices' => array_map(self::choice(...), self::rows($variant['choices'] ?? null)),
            'price' => array_filter([
                'actualPrice' => ['amount' => $actual],
                'compareAtPrice' => $compareAt !== null ? ['amount' => $compareAt] : null,
            ]),
            'revenueDetails' => $cost !== null ? ['cost' => ['amount' => (string) $cost]] : null,
        ];

        // Ürün türüne göre ikisinden biri ZORUNLUDUR; boşu da nesne olarak
        // gider (`{}`), PHP'nin boş dizisi `[]` olurdu.
        if (isset($variant['digitalProperties'])) {
            $file = $variant['digitalProperties']['digitalFile']['id'] ?? null;
            $body['digitalProperties'] = $file !== null ? ['digitalFile' => ['id' => $file]] : new stdClass;
        } else {
            $body['physicalProperties'] = self::physical($variant['physicalProperties'] ?? null);
        }

        return array_filter($body, static fn (mixed $value): bool => $value !== null && $value !== '');
    }

    /** @return array<string, mixed>|stdClass */
    private static function physical(mixed $properties): array|stdClass
    {
        if (! is_array($properties)) {
            return new stdClass;
        }

        $kept = array_intersect_key($properties, array_flip(['weight', 'productDimensions', 'packageDimensions']));

        // `pricePerUnit.value` hesaplanan, salt okunur alandır.
        if (isset($properties['pricePerUnit']['settings'])) {
            $kept['pricePerUnit'] = ['settings' => $properties['pricePerUnit']['settings']];
        }

        $kept = array_filter($kept, static fn (mixed $value): bool => $value !== null && $value !== []);

        return $kept === [] ? new stdClass : $kept;
    }

    /**
     * @param  array<string, mixed>  $choice
     * @return array<string, mixed>
     */
    private static function choice(array $choice): array
    {
        $kept = array_filter(array_intersect_key($choice, array_flip(['optionChoiceIds', 'optionChoiceNames'])));

        if (! isset($kept['optionChoiceNames'])) {
            throw new RuntimeException('Wix seçenek adlarını döndürmedi; ürün geri yazılmaz.');
        }

        return $kept;
    }

    /**
     * @param  array<string, mixed>  $option
     * @return array<string, mixed>
     */
    private static function option(array $option): array
    {
        $choices = array_map(
            // `key`, `inStock`, `visible` salt okunurdur; `linkedMedia` yerine
            // istekte `media` istenir (belge ikisinin birlikte dolmadığını söyler).
            static fn (array $choice): array => array_filter(
                array_diff_key($choice, array_flip(['key', 'inStock', 'visible', 'linkedMedia'])),
                static fn (mixed $value): bool => $value !== null && $value !== [] && $value !== ['items' => []],
            ),
            self::rows($option['choicesSettings']['choices'] ?? null),
        );

        return array_filter([
            'id' => $option['id'] ?? null,
            'name' => $option['name'] ?? null,
            'optionRenderType' => $option['optionRenderType'] ?? null,
            'choicesSettings' => ['choices' => $choices],
        ]);
    }

    /** @return list<array<string, mixed>> */
    private static function rows(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }
}
