<?php

declare(strict_types=1);

namespace App\Domain\Channels\Adapters\Wix;

use App\Domain\Sync\Support\NormalizedOrderEvent;
use DateTimeImmutable;
use Throwable;

/**
 * Wix siparişini kayıtlara böler ve kanonik olaya çevirir — saf sınıf.
 *
 * Bir siparişten birden çok kayıt çıkabilir: `created` (stok düşer),
 * `cancelled` (sipariş iptal), `returned` (stoğa geri konan adet) ve `updated`
 * (ödeme/kargo durumu; stok hareketi üretmez).
 *
 * İADEDE ÖLÇÜT `restockQuantity`'DİR: `refundQuantity` yalnız PARA iadesidir ve
 * malın döndüğünü söylemez. Sayı TOPLAMDIR (kümülatif); çekirdek farkı alır.
 */
final class WixOrderNormalizer
{
    /** Siparişin `catalogReference.appId`'si — Wix Stores ürünü. */
    public const STORES_APP_ID = '215238eb-22a5-4c36-9e7b-e7c08025e04e';

    private const APPROVED = 'APPROVED';

    private const CANCELED = 'CANCELED';

    /** Ödemesi onay bekleyen, reddedilen ya da yarım kalan sipariş satış değildir. */
    private const NOT_A_SALE = ['INITIALIZED', 'PENDING', 'REJECTED'];

    /**
     * @param  array<string, mixed>  $order
     * @return list<array<string, mixed>>
     */
    public static function records(array $order): array
    {
        $order = self::clean($order);
        $status = (string) ($order['status'] ?? '');

        // Test siparişi gerçek satış değildir.
        if (($order['id'] ?? '') === '' || ($order['demo'] ?? false) === true || in_array($status, self::NOT_A_SALE, true)) {
            return [];
        }

        // BİLİNMEYEN DURUM stok düşürmez: yalnız başlık güncellenir.
        if (! in_array($status, [self::APPROVED, self::CANCELED], true)) {
            return [['_kind' => 'updated', ...$order]];
        }

        $records = [['_kind' => 'created', ...$order]];

        if ($status === self::CANCELED) {
            $records[] = ['_kind' => 'cancelled', ...$order];

            return $records;
        }

        if (self::restocked($order) !== []) {
            $records[] = ['_kind' => 'returned', ...$order];
        }

        $records[] = ['_kind' => 'updated', ...$order];

        return $records;
    }

    /** @param array<string, mixed> $record */
    public static function eventId(array $record): ?string
    {
        $id = trim((string) ($record['id'] ?? ''));

        if ($id === '') {
            return null;
        }

        return match ($record['_kind'] ?? null) {
            'created' => "{$id}:created",
            'cancelled' => "{$id}:CANCELED",
            // Hedef adetler kimliğe girer: ikinci kısmi iade aynı kimlikle yutulmasın.
            'returned' => $id.':restock:'.substr(sha1((string) json_encode(self::restocked($record))), 0, 16),
            'updated' => implode(':', [
                $id,
                (string) ($record['status'] ?? ''),
                (string) ($record['paymentStatus'] ?? ''),
                (string) ($record['fulfillmentStatus'] ?? ''),
            ]),
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $record
     * @param  array<string, string>  $linkedSkus  kanal varyant kimliği → bizdeki SKU
     */
    public static function normalize(array $record, ?string $eventId, array $linkedSkus = []): ?NormalizedOrderEvent
    {
        $id = trim((string) ($record['id'] ?? ''));
        $kind = $record['_kind'] ?? null;

        if ($id === '' || ! in_array($kind, ['created', 'cancelled', 'returned', 'updated'], true)) {
            return null;
        }

        $placedAt = self::placedAt($record);
        $payload = match ($kind) {
            'created' => self::created($record, $linkedSkus),
            'cancelled' => [...self::header($record), 'lines' => self::quantities($record, 'quantity')],
            'returned' => [
                'lines' => self::quantities($record, 'restockQuantity'),
                'returned_quantities_cumulative' => true,
                'refund_records' => self::returnRecords($record),
            ],
            // Bilinmeyen durum kalemsiz gider: kaçırılmış sipariş gibi
            // sahiplenilip stok düşürmesin.
            'updated' => ($record['status'] ?? null) === self::APPROVED
                ? self::created($record, $linkedSkus)
                : self::header($record),
        };

        return new NormalizedOrderEvent(
            type: $kind,
            externalOrderId: $id,
            externalRef: $eventId ?? self::eventId($record),
            payload: ['type' => $kind, ...$payload],
            occurredAt: $kind === 'created' ? $placedAt : (self::date($record['updatedDate'] ?? null) ?? $placedAt),
            placedAt: $placedAt,
        );
    }

    /** @param array<string, mixed> $order */
    public static function placedAt(array $order): ?DateTimeImmutable
    {
        return self::date($order['purchasedDate'] ?? null) ?? self::date($order['createdDate'] ?? null);
    }

    /**
     * Kalemin bizdeki listing kimliği; Wix Stores ürünü değilse ya da varyant
     * bildirilmediyse null — ilk varyanta DÜŞÜLMEZ.
     *
     * @param  array<string, mixed>  $line
     */
    public static function listingId(array $line): ?string
    {
        $reference = $line['catalogReference'] ?? null;

        if (! is_array($reference) || ($reference['appId'] ?? null) !== self::STORES_APP_ID) {
            return null;
        }

        $product = (string) ($reference['catalogItemId'] ?? '');
        $variant = (string) ($reference['variantId'] ?? '');

        return $product !== '' && $variant !== '' ? "{$product}:{$variant}" : null;
    }

    /**
     * Yalnız iş alanları saklanır; alıcı adı, e-posta, telefon ve adres ALINMAZ.
     *
     * @param  array<string, mixed>  $order
     * @return array<string, mixed>
     */
    private static function clean(array $order): array
    {
        $clean = array_intersect_key($order, array_flip([
            'id', 'number', 'createdDate', 'purchasedDate', 'updatedDate', 'status',
            'paymentStatus', 'fulfillmentStatus', 'currency', 'demo',
        ]));

        foreach (['subtotal', 'shipping', 'tax', 'total'] as $field) {
            $clean['totals'][$field] = $order['priceSummary'][$field]['amount'] ?? null;
        }

        $clean['lineItems'] = [];

        foreach ((array) ($order['lineItems'] ?? []) as $line) {
            if (! is_array($line) || ! isset($line['id'])) {
                continue;
            }

            $clean['lineItems'][] = [
                'id' => (string) $line['id'],
                'title' => (string) ($line['productName']['original'] ?? ''),
                'sku' => trim((string) ($line['physicalProperties']['sku'] ?? '')),
                'quantity' => (int) ($line['quantity'] ?? 0),
                'restockQuantity' => (int) ($line['restockQuantity'] ?? 0),
                'price' => $line['price']['amount'] ?? null,
                'lineTotal' => $line['lineItemPrice']['amount'] ?? null,
                'catalogReference' => [
                    'appId' => $line['catalogReference']['appId'] ?? null,
                    'catalogItemId' => $line['catalogReference']['catalogItemId'] ?? null,
                    'variantId' => $line['catalogReference']['options']['variantId'] ?? null,
                ],
            ];
        }

        return $clean;
    }

    /**
     * @param  array<string, mixed>  $record
     * @param  array<string, string>  $linkedSkus
     * @return array<string, mixed>
     */
    private static function created(array $record, array $linkedSkus): array
    {
        $lines = [];

        foreach (self::lines($record) as $line) {
            $quantity = (int) $line['quantity'];
            $listingId = self::listingId($line);

            $lines[] = [
                'external_line_id' => (string) $line['id'],
                // Bağlı ürün varsa KİMLİK esas alınır: Wix'teki SKU boş ya da
                // başka bir ürünün SKU'suyla aynı olabilir.
                'sku' => $linkedSkus[$listingId ?? ''] ?? (string) $line['sku'],
                'external_variant_id' => $listingId,
                'title' => (string) $line['title'],
                'quantity' => $quantity,
                'unit_price' => self::money($line['price'] ?? null),
                'line_total' => self::money($line['lineTotal'] ?? ((float) ($line['price'] ?? 0) * $quantity)),
            ];
        }

        return [
            ...self::header($record),
            'external_number' => (string) ($record['number'] ?? $record['id']),
            'currency' => (string) ($record['currency'] ?? ''),
            'subtotal' => self::money($record['totals']['subtotal'] ?? null),
            'shipping_total' => self::money($record['totals']['shipping'] ?? null),
            'tax_total' => self::money($record['totals']['tax'] ?? null),
            'grand_total' => self::money($record['totals']['total'] ?? null),
            'lines' => $lines,
            'customer_ref' => [],
        ];
    }

    /**
     * Başlık durumu: iptal > kargo > onay. Kargolanmamış sipariş `approved`'dır.
     *
     * @param  array<string, mixed>  $record
     * @return array<string, string>
     */
    private static function header(array $record): array
    {
        $status = (string) ($record['status'] ?? '');
        $fulfillment = (string) ($record['fulfillmentStatus'] ?? '');

        if ($status === self::APPROVED && in_array($fulfillment, ['FULFILLED', 'PARTIALLY_FULFILLED'], true)) {
            $status = $fulfillment;
        }

        return array_filter([
            'status' => strtolower($status),
            'financial_status' => strtolower((string) ($record['paymentStatus'] ?? '')),
        ], static fn (string $value): bool => $value !== '');
    }

    /**
     * @param  array<string, mixed>  $record
     * @return list<array<string, mixed>>
     */
    private static function quantities(array $record, string $field): array
    {
        $lines = [];

        foreach (self::lines($record) as $line) {
            if ((int) ($line[$field] ?? 0) > 0) {
                // SKU yedeği VERİLMEZ: aynı SKU'lu iki kalemden yanlışı eşleşebilirdi.
                $lines[] = ['external_line_id' => (string) $line['id'], 'quantity' => (int) $line[$field]];
            }
        }

        return $lines;
    }

    /**
     * Panelde görünen iade kaydı, ADET BAŞINA bir satır. Wix iade kimliği
     * vermez; toplam tek kayda yazılsaydı ikinci kısmi iadede ilk adetler
     * yeniden sayılırdı. Tutar sipariş gövdesinde yok, bu yüzden yazılmaz.
     *
     * @param  array<string, mixed>  $record
     * @return list<array<string, mixed>>
     */
    private static function returnRecords(array $record): array
    {
        $records = [];

        foreach (self::quantities($record, 'restockQuantity') as $line) {
            for ($unit = 1; $unit <= $line['quantity']; $unit++) {
                $records[] = [
                    'kind' => 'return',
                    'external_refund_id' => "{$record['id']}:{$line['external_line_id']}:{$unit}",
                    'currency' => $record['currency'] ?? null,
                    'lines' => [['external_line_id' => $line['external_line_id'], 'quantity' => 1, 'restock' => true]],
                ];
            }
        }

        return $records;
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array<string, int>
     */
    private static function restocked(array $record): array
    {
        $quantities = array_column(self::quantities($record, 'restockQuantity'), 'quantity', 'external_line_id');
        ksort($quantities);

        return $quantities;
    }

    /**
     * @param  array<string, mixed>  $record
     * @return list<array<string, mixed>>
     */
    private static function lines(array $record): array
    {
        return array_values(array_filter(
            (array) ($record['lineItems'] ?? []),
            static fn (mixed $line): bool => is_array($line) && (int) ($line['quantity'] ?? 0) > 0,
        ));
    }

    private static function money(mixed $amount): string
    {
        return number_format(is_numeric($amount) ? (float) $amount : 0.0, 2, '.', '');
    }

    private static function date(mixed $raw): ?DateTimeImmutable
    {
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        try {
            return new DateTimeImmutable(trim($raw));
        } catch (Throwable) {
            return null;
        }
    }
}
