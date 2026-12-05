<?php

declare(strict_types=1);

namespace App\Domain\Channels\Adapters\Peaksite;

use App\Domain\Sync\Support\RemoteProduct;

/**
 * Peaksite ürün/varyant düğümü → `RemoteProduct` (içe aktarma).
 *
 * Satılabilir birim VARYANTTIR: çok varyantlı ürün tek satıra çökseydi
 * varyant SKU'ları kaybolurdu. Kanal kimliği varyant gid'idir; stok
 * (`inventorySetQuantities`) ve fiyat okuması doğrudan onu kullanır, fiyat
 * yazımı üst ürün gid'ini (`external_parent_id`) ister.
 */
final class PeaksiteProductMapper
{
    /**
     * @param  array<string, mixed>  $variant
     * @param  array<string, mixed>  $product
     */
    public static function toRemoteProduct(array $variant, array $product, string $shopDomain, ?string $currency): RemoteProduct
    {
        $variantGid = (string) ($variant['id'] ?? '');
        $productGid = is_string($product['id'] ?? null) ? $product['id'] : null;
        $sku = trim((string) ($variant['sku'] ?? ''));

        $identity = array_filter([
            'external_id' => $variantGid !== '' ? $variantGid : null,
            'external_parent_id' => $productGid,
            // Satıcı ürünü DÜZENLEMEK için tıklar; vitrin adresi taslakta 404 verir.
            'external_url' => ($id = PeaksiteOrderNormalizer::numericTail($productGid)) !== null
                ? "https://{$shopDomain}/admin/products/{$id}/edit"
                : null,
        ], static fn (mixed $v): bool => $v !== null);

        return new RemoteProduct(
            externalId: $variantGid,
            sku: $sku !== '' ? $sku : null,
            title: self::nonEmpty($product['title'] ?? null),
            price: self::nonEmpty($variant['price']['amount'] ?? null),
            quantity: is_int($variant['inventoryQuantity'] ?? null) ? $variant['inventoryQuantity'] : null,
            description: self::nonEmpty($product['descriptionHtml'] ?? null),
            brand: self::nonEmpty($product['vendor'] ?? null),
            barcode: self::nonEmpty($variant['barcode'] ?? null),
            status: self::nonEmpty($product['status'] ?? null),
            // Varyantın kendi görseli önce: kırmızı tişörtün ilk görseli kırmızı olmalı.
            images: array_values(array_unique(array_filter([
                $variant['image']['url'] ?? null,
                ...array_map(static fn (mixed $i): mixed => is_array($i) ? ($i['url'] ?? null) : null, (array) ($product['images'] ?? [])),
            ], static fn (mixed $u): bool => is_string($u) && $u !== ''))),
            raw: $variant,
            listingIdentity: isset($identity['external_id']) ? $identity : [],
            currency: self::nonEmpty($currency),
            options: self::options($variant['selectedOptions'] ?? null),
        );
    }

    /**
     * Seçenekler `ad => değer`. Tek varyantlı üründe Peaksite seçenek
     * döndürmez ya da varsayılanı döndürür; "Title / Default Title" seçenek
     * sayılmaz.
     *
     * @return array<string, string>
     */
    private static function options(mixed $selected): array
    {
        $options = [];

        foreach (is_array($selected) ? $selected : [] as $option) {
            $name = is_array($option) ? self::nonEmpty($option['name'] ?? null) : null;
            $value = is_array($option) ? self::nonEmpty($option['value'] ?? null) : null;

            if ($name === null || $value === null || ($name === 'Title' && $value === 'Default Title')) {
                continue;
            }

            $options[$name] = $value;
        }

        return $options;
    }

    private static function nonEmpty(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
