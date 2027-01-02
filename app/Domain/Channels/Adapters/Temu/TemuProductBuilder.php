<?php

declare(strict_types=1);

namespace App\Domain\Channels\Adapters\Temu;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\Variant;
use App\Domain\Catalog\Support\ChannelImages;
use App\Domain\Channels\Exceptions\ListingNotPublishable;
use App\Domain\Channels\Support\Ean13;
use App\Domain\Sync\Enums\PublishReason;
use App\Domain\Sync\Models\Listing;
use App\Domain\Sync\Support\ListingPayload;
use App\Domain\Sync\Support\ListingProjection;
use App\Support\Tenancy\TenantContext;

/**
 * Kanonik ürün → `temu.local.goods.v3.add` gövdesi.
 *
 * Bir varyantın eksiği bütün ürünü durdurur: varyantlar tek istekte gider ve
 * sonradan eklenemez; eksik varyant sessizce atlansaydı Temu'da hiç açılmazdı.
 */
final class TemuProductBuilder
{
    public const MAX_TITLE = 500;

    public const MAX_DESCRIPTION = 10_000;

    private const MAX_IMAGES = 10;

    private const MAX_CODE = 128;

    private const MAX_OPTIONS = 5;

    /**
     * @param  list<Listing>  $listings  ürünün bu bağlantıdaki bütün listing'leri
     * @return array<string, mixed>
     */
    public static function build(ListingPayload $payload, Product $product, array $listings, string $currency): array
    {
        $productSku = self::code((string) $product->sku);
        $skus = [];
        $combinations = [];
        $gallery = [];

        foreach ($listings as $listing) {
            $sku = self::sku($listing, $currency);
            $combination = TemuSignature::json($sku['variations']);

            if (isset($combinations[$combination])) {
                throw ListingNotPublishable::because(PublishReason::INVALID_VARIANT, $sku['externalSkuId'].': '.$combinations[$combination].' ile aynı seçenekler');
            }

            $combinations[$combination] = $sku['externalSkuId'];
            $gallery = [...$gallery, ...$sku['images']];
            $skus[] = $sku;
        }

        $description = trim((string) $payload->description);
        $brand = trim((string) $product->brand);
        $category = trim((string) $product->internal_category_id);

        return [
            'goodsBasic' => array_filter([
                'externalGoodsId' => $productSku,
                'goodsName' => self::title($payload),
                'extCatName' => mb_substr($category, 0, 500),
                'goodsDesc' => mb_substr($description, 0, self::MAX_DESCRIPTION),
                'goodsCarouselImage' => array_slice(array_values(array_unique($gallery)), 0, self::MAX_IMAGES),
            ], static fn (mixed $v): bool => $v !== '' && $v !== []),
            ...($brand === '' ? [] : ['attributes' => [['name' => 'Brand', 'value' => [$brand]]]]),
            'skuList' => $skus,
        ];
    }

    public static function title(ListingPayload $payload): string
    {
        $title = trim($payload->title);

        // Temu uzun adı sessizce keser; satıcı ne yayınlandığını bilmeli.
        if ($title === '' || mb_strlen($title) > self::MAX_TITLE) {
            throw ListingNotPublishable::because(PublishReason::TITLE_INVALID);
        }

        return $title;
    }

    /** @return list<string> */
    public static function images(Listing $listing): array
    {
        return $listing->variant === null ? [] : array_slice(array_values(array_filter(
            ChannelImages::urlsFor($listing->variant, 'temu'),
            static fn (string $url): bool => str_starts_with($url, 'https://'),
        )), 0, self::MAX_IMAGES);
    }

    /** @return array<string, mixed> */
    private static function sku(Listing $listing, string $currency): array
    {
        $variant = $listing->variant;
        $code = self::code((string) $variant?->sku);
        $images = self::images($listing);

        if ($images === []) {
            throw ListingNotPublishable::because(PublishReason::IMAGE_REQUIRED, $code);
        }

        [$blocked, $price, $listPrice, $quantity] = TenantContext::runAsSystem(static fn (): array => [
            $listing->priceBlockReason($currency),
            ListingProjection::salePrice($listing),
            ListingProjection::listPrice($listing),
            ListingProjection::quantity($listing),
        ]);

        if ($blocked !== null) {
            throw new ListingNotPublishable("{$code}: {$blocked}", PublishReason::PRICE_INVALID);
        }

        if ((float) $price <= 0) {
            throw ListingNotPublishable::because(PublishReason::PRICE_INVALID, $code);
        }

        $sku = [
            'externalSkuId' => $code,
            'images' => $images,
            'price' => ['basePrice' => ['amount' => number_format((float) $price, 2, '.', ''), 'currency' => $currency]],
            'quantity' => min(1_000_000, max(0, $quantity)),
            // Ölçü katalogda yok: "0" Temu'nun varsayılanını seçer.
            'packageInfo' => ['weight' => (string) max(0, (int) $variant?->weight_grams), 'length' => '0', 'width' => '0', 'height' => '0'],
            'variations' => self::variations($variant, $code),
        ];

        if ((float) $listPrice > (float) $price) {
            $sku['price']['listPrice'] = ['amount' => number_format((float) $listPrice, 2, '.', ''), 'currency' => $currency];
        }

        if (Ean13::valid($variant?->barcode)) {
            $sku['barCode'] = ['barCodeType' => 'EAN', 'barCodeId' => [trim((string) $variant?->barcode)]];
        }

        return $sku;
    }

    /**
     * En az bir seçenek zorunludur. Seçeneksiz üründe SKU "Model" adıyla
     * gider; Temu'nun bunu nasıl gösterdiği DOĞRULANMADI.
     *
     * @return list<array{name: string, value: string}>
     */
    private static function variations(?Variant $variant, string $code): array
    {
        $out = [];

        foreach ($variant?->options ?? [] as $option) {
            $name = trim((string) $option->definition?->name);
            $value = trim((string) $option->value?->value);

            if ($name !== '' && $value !== '') {
                $out[] = ['name' => $name, 'value' => $value];
            }
        }

        if (count($out) > self::MAX_OPTIONS) {
            throw ListingNotPublishable::because(PublishReason::INVALID_VARIANT, $code);
        }

        usort($out, static fn (array $a, array $b): int => $a['name'] <=> $b['name']);

        return $out === [] ? [['name' => 'Model', 'value' => $code]] : $out;
    }

    private static function code(string $sku): string
    {
        $sku = trim($sku);

        if ($sku === '' || mb_strlen($sku) > self::MAX_CODE) {
            throw ListingNotPublishable::because(PublishReason::SKU_INVALID, $sku === '' ? null : $sku);
        }

        return $sku;
    }
}
