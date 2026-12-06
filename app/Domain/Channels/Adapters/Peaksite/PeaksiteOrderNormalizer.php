<?php

declare(strict_types=1);

namespace App\Domain\Channels\Adapters\Peaksite;

use App\Domain\Messaging\Models\InboxMessage;
use App\Domain\Orders\Support\LineFinancials;
use App\Domain\Sync\Support\NormalizedOrderEvent;
use DateTimeImmutable;
use Throwable;

/**
 * Peaksite sipariş webhook'unu (ve mutabakatın aynı biçimde kurduğu gövdeyi)
 * kanonik olaya çevirir.
 *
 * GÖVDE ZARFLIDIR: `{event_id, topic, shop_domain, resource: {...}}`.
 * Sipariş `resource` altındadır; `resource.id` gid, `legacy_resource_id`
 * sayıdır. Kanonik sipariş kimliği SAYIDIR (kalem ve paket kimlikleri de
 * gövdede sayı olarak gelir). Mutabakat zarfsız `resource` biçimini verir;
 * ikisi de buradan geçer.
 *
 * TİP KONUDAN OKUNUR (Shopify kuralı): iptal ayrı konudur
 * (`orders/cancelled`); iptal edilmiş siparişin sonraki `orders/updated`'i
 * yeniden iptal sayılmaz, stok ikinci kez geri eklenmez.
 *
 * ⚠️ YALNIZ PEAKSITE'IN KENDİ SİPARİŞİ ALINIR. Peaksite'a başka yerden
 * aktarılmış sipariş (`source_name`: mağaza taşıma `import`, ya da
 * `trendyol` gibi bir kanal) 34Pazar'a ALINMAZ: pazaryeri siparişi zaten
 * kendi kanalından gelir, ikinci kez alınsaydı aynı satış İKİ KEZ düşerdi;
 * taşınmış eski sipariş ise bugünkü stoğu haksız yere düşerdi.
 */
final class PeaksiteOrderNormalizer
{
    /** Konu ADIYLA eşlenir; listede olmayan konu sipariş olayı değildir. */
    private const TOPIC_TO_TYPE = [
        'orders/create' => 'created',
        'orders/updated' => 'updated',
        'orders/paid' => 'updated',
        'orders/cancelled' => 'cancelled',
        'orders/fulfilled' => 'fulfilled',
        'refunds/create' => 'returned',
    ];

    /**
     * Peaksite'ın kendi siparişleri: vitrin (`web`) ve panelde açılan
     * (`admin`). Alan hiç yoksa (eski gövde) kendi siparişi sayılır.
     */
    private const OWN_SOURCES = ['web', 'admin'];

    /**
     * Konu: webhook zarfında İMZALI gövdedeki `topic`; başlıktan gelen
     * event_type imzanın dışında olduğu için yalnız onunla AYNIYSA kabul
     * (eski bir orders/updated gövdesi "cancelled" başlığıyla tekrar
     * gönderilip stok iade ettirilemesin). Zarfsız gövde mutabakatın
     * kendi yazdığı mesajdır; orada event_type bizimdir.
     *
     * @param  array<string, mixed>  $body
     */
    private static function topic(array $body, ?string $eventType): string
    {
        $header = mb_strtolower(trim((string) $eventType));

        if (! array_key_exists('topic', $body)) {
            return $header;
        }

        $signed = is_string($body['topic']) ? mb_strtolower(trim($body['topic'])) : '';

        return $header === '' || hash_equals($signed, $header) ? $signed : '';
    }

    /** Kapıda ödeme: ödeme teslimde alınır, sipariş "ödeme bekliyor" DEĞİLDİR. */
    private const CASH_ON_DELIVERY = 'manual_cod';

    public static function normalize(InboxMessage $message): ?NormalizedOrderEvent
    {
        $body = is_array($message->payload) ? $message->payload : [];
        $order = self::resource($body);

        $type = self::TOPIC_TO_TYPE[self::topic($body, $message->event_type)] ?? null;

        if ($type === 'returned') {
            return self::refund($order, $message);
        }

        $orderId = self::orderId($order);

        if ($type === null || $orderId === null || ! self::isOwnOrder($order)) {
            return null;
        }

        return new NormalizedOrderEvent(
            type: $type,
            externalOrderId: $orderId,
            externalRef: $message->external_event_id ?? "{$orderId}:{$type}",
            payload: self::toCanonicalPayload($order, $type),
            occurredAt: self::date($order['created_at'] ?? null),
        );
    }

    /**
     * `refunds/create`: kökü İADE nesnesidir — sipariş kimliği `order_id`'de,
     * `id`/`legacy_resource_id` iadenin KENDİ kimliğidir (Shopify tuzağı).
     *
     * - Başka kanaldan aktarılmış siparişin iadesi alınmaz (sipariş de
     *   alınmamıştı; `order_source_name`).
     * - `placedAt` siparişin tarihidir: bağlantıdan önceki siparişin iadesi
     *   router'da beklemeden atlanır; yoksa "sipariş gelsin" diye saatlerce
     *   ertelenip süresi dolardı.
     * - STOK yalnız `restock: true` kalemden: hasarlı/kayıp üründe Peaksite
     *   rafa koymadı, 34Pazar da koymaz. Alan yoksa (eski gövde) koymaz —
     *   olmayan stoğu göstermek fazla satış doğurur. Para kaydı her kalemi
     *   taşır.
     *
     * @param  array<string, mixed>  $refund
     */
    private static function refund(array $refund, InboxMessage $message): ?NormalizedOrderEvent
    {
        $orderId = self::numericTail($refund['order_id'] ?? null);

        if ($orderId === null || ! self::isOwnOrder(['source_name' => $refund['order_source_name'] ?? null])) {
            return null;
        }

        $refundId = self::orderId($refund);
        $restocked = [];
        $recordLines = [];

        foreach ((array) ($refund['line_items'] ?? []) as $item) {
            if (! is_array($item)) {
                continue;
            }

            $lineId = (string) (self::numericTail($item['order_item_id'] ?? null) ?? '');
            $quantity = abs((int) ($item['quantity'] ?? 0));
            $restock = ($item['restock'] ?? false) === true;

            $recordLines[] = [
                'external_line_id' => $lineId,
                'quantity' => $quantity,
                'amount' => is_numeric($item['subtotal'] ?? null) ? (string) $item['subtotal'] : null,
                'restock' => $restock,
            ];

            if ($restock && $quantity > 0 && $lineId !== '') {
                $restocked[] = ['external_line_id' => $lineId, 'quantity' => $quantity];
            }
        }

        $record = array_filter([
            'external_refund_id' => $refundId,
            'amount' => is_numeric($refund['amount'] ?? null) ? (string) $refund['amount'] : null,
            'shipping_amount' => is_numeric($refund['shipping_amount'] ?? null) && (float) $refund['shipping_amount'] > 0 ? (string) $refund['shipping_amount'] : null,
            'reason' => self::nonEmpty($refund['note'] ?? null),
            'occurred_at' => $refund['created_at'] ?? null,
            'lines' => $recordLines,
        ], static fn (mixed $v): bool => $v !== null);

        return new NormalizedOrderEvent(
            type: 'returned',
            externalOrderId: $orderId,
            // Çıpa İADENİN kimliği, olayın değil: aynı iade webhook'tan ve
            // mutabakattan farklı olay kimlikleriyle gelir; olay kimliğine
            // bağlansaydı stok iki kez geri eklenirdi.
            externalRef: $refundId !== null ? "refund:{$refundId}" : ($message->external_event_id ?? "{$orderId}:returned"),
            // İade gövdesi sipariş durumu taşımaz: durum kalem sayaçlarından türer.
            payload: [
                'type' => 'returned',
                'status' => null,
                'financial_status' => null,
                'lines' => $restocked,
                'refund_records' => [$record],
            ],
            occurredAt: self::date($refund['created_at'] ?? null),
            placedAt: self::date($refund['order_created_at'] ?? null),
        );
    }

    /**
     * Zarflı gövdede `resource`, zarfsızda gövdenin kendisi.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public static function resource(array $body): array
    {
        return is_array($body['resource'] ?? null) ? $body['resource'] : $body;
    }

    /**
     * Sayısal sipariş kimliği: `legacy_resource_id`, yoksa gid'in sonu.
     *
     * @param  array<string, mixed>  $order
     */
    public static function orderId(array $order): ?string
    {
        $legacy = $order['legacy_resource_id'] ?? null;

        if (is_int($legacy) || (is_string($legacy) && ctype_digit($legacy))) {
            return (string) $legacy;
        }

        return self::numericTail($order['id'] ?? null);
    }

    /** @param  array<string, mixed>  $order */
    public static function isOwnOrder(array $order): bool
    {
        $source = $order['source_name'] ?? null;

        return $source === null || $source === '' || in_array(mb_strtolower((string) $source), self::OWN_SOURCES, true);
    }

    /** `gid://peaksite/Order/12` → `12`; düz sayı olduğu gibi; başka şey null. */
    public static function numericTail(mixed $id): ?string
    {
        if (is_int($id)) {
            return (string) $id;
        }

        if (! is_string($id) || $id === '') {
            return null;
        }

        $tail = substr($id, (int) strrpos($id, '/') + (str_contains($id, '/') ? 1 : 0));

        return ctype_digit($tail) ? $tail : null;
    }

    /**
     * @param  array<string, mixed>  $order
     * @return array<string, mixed>
     */
    private static function toCanonicalPayload(array $order, string $type): array
    {
        // Kargo bloğu `OrderEventRouter::handleFulfilled()`'ın sözleşmesidir.
        $fulfillment = $type === 'fulfilled' ? ['fulfillment' => self::fulfillmentBlock($order)] : [];

        return [...$fulfillment, ...[
            'type' => $type,
            'external_number' => isset($order['order_number']) ? (string) $order['order_number'] : null,
            'status' => self::status($order, $type),
            'financial_status' => isset($order['financial_status']) ? (string) $order['financial_status'] : null,
            'currency' => (string) ($order['currency'] ?? 'TRY'),
            // Para STRING taşınır (Peaksite de string gönderir).
            'subtotal' => self::money($order['subtotal_price'] ?? null),
            'shipping_total' => self::money($order['total_shipping'] ?? null),
            'tax_total' => self::money($order['total_tax'] ?? null),
            'grand_total' => self::money($order['total_price'] ?? null),
            'lines' => self::lines($order),
            'refund_records' => [],
            // KİŞİSEL VERİ TAŞINMAZ, yalnız referans.
            'customer_ref' => array_filter([
                'external_customer_id' => self::numericTail($order['customer_id'] ?? null),
            ]),
        ]];
    }

    /**
     * Sipariş durumu — kanonik metin. Kargo durumu önce (`partial`,
     * `fulfilled`), sonra ödeme. Peaksite kargolanmamışa `unfulfilled`
     * der; o bir durum bilgisi taşımaz, ödemeye düşülür.
     *
     * @param  array<string, mixed>  $order
     */
    private static function status(array $order, string $type): string
    {
        if ($type === 'cancelled' || ($order['status'] ?? null) === 'cancelled' || ($order['cancelled_at'] ?? null) !== null) {
            return 'cancelled';
        }

        // TAM İADE kargodan önce gelir: parası dönmüş sipariş "kargolanacak"
        // görünseydi satıcı onu kargoya verebilirdi (stoğa dönmeyen iadede
        // kalem sayaçları değişmez, durumu yalnız bu söyler).
        if (($order['financial_status'] ?? null) === 'refunded') {
            return 'refunded';
        }

        $fulfillment = $order['fulfillment_status'] ?? null;

        if ($fulfillment === 'partial' || $fulfillment === 'fulfilled') {
            return $fulfillment;
        }

        $financial = is_string($order['financial_status'] ?? null) && $order['financial_status'] !== ''
            ? $order['financial_status']
            : 'pending';

        // Kapıda ödemede "ödenmedi" beklenen durumdur: kargoya hazır.
        if ($financial === 'pending' && ($order['gateway'] ?? null) === self::CASH_ON_DELIVERY) {
            return 'cash_on_delivery';
        }

        return $financial;
    }

    /**
     * Sipariş kalemleri. SKU'SUZ KALEM DÜŞÜRÜLMEZ: içe aktarmanın kurduğu
     * varyant bağıyla (`external_variant_id`) eşlenir; o da tutmazsa satır
     * stoksuz bekler — sipariş kaybetmek stok tutarsızlığından kötüdür.
     *
     * @param  array<string, mixed>  $order
     * @return list<array<string, mixed>>
     */
    private static function lines(array $order): array
    {
        $lines = [];

        foreach ((array) ($order['line_items'] ?? []) as $item) {
            if (! is_array($item)) {
                continue;
            }

            $quantity = (int) ($item['quantity'] ?? 0);
            $unitPrice = self::money($item['price'] ?? null);
            $variantId = self::numericTail($item['variant_id'] ?? null);
            $title = trim((string) ($item['title'] ?? ''));
            $variantTitle = trim((string) ($item['variant_title'] ?? ''));

            $lines[] = [
                'external_line_id' => (string) (self::numericTail($item['id'] ?? null) ?? ''),
                'sku' => (string) ($item['sku'] ?? ''),
                'external_variant_id' => $variantId === null ? null : 'gid://peaksite/ProductVariant/'.$variantId,
                'title' => $variantTitle !== '' && $variantTitle !== $title ? $title.' · '.$variantTitle : $title,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'line_total' => isset($item['total_price'])
                    ? self::money($item['total_price'])
                    : number_format((float) $unitPrice * $quantity, 2, '.', ''),
                ...LineFinancials::from(
                    gross: LineFinancials::times($unitPrice, $quantity),
                    source: ['price' => $item['price'] ?? null, 'quantity' => $quantity, 'total_price' => $item['total_price'] ?? null],
                ),
            ];
        }

        return $lines;
    }

    /**
     * Son paket (iptal edilmemiş; yoksa son paket). Paket kimliği çok paketli
     * siparişin çıpasıdır: 34Pazar'ın gönderdiği paket aynı kimlikle döner.
     *
     * @param  array<string, mixed>  $order
     * @return array<string, mixed>
     */
    private static function fulfillmentBlock(array $order): array
    {
        $packages = array_values(array_filter((array) ($order['fulfillments'] ?? []), 'is_array'));
        $active = array_values(array_filter($packages, static fn (array $f): bool => ($f['status'] ?? null) !== 'cancelled'));
        $latest = $active === [] ? (end($packages) ?: []) : end($active);

        return array_filter([
            'external_id' => self::numericTail($latest['id'] ?? null),
            'carrier' => self::nonEmpty($latest['tracking_company'] ?? null),
            'tracking_number' => self::nonEmpty($latest['tracking_number'] ?? null),
            'status' => self::nonEmpty(is_string($latest['shipment_status'] ?? null) ? mb_strtolower($latest['shipment_status']) : ($latest['status'] ?? null)),
        ], static fn (mixed $v): bool => $v !== null);
    }

    private static function money(mixed $value): string
    {
        return is_numeric($value) ? (string) $value : '0';
    }

    private static function nonEmpty(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private static function date(mixed $raw): ?DateTimeImmutable
    {
        if (! is_string($raw) || $raw === '') {
            return null;
        }

        try {
            return new DateTimeImmutable($raw);
        } catch (Throwable) {
            return null;
        }
    }
}
