<?php

declare(strict_types=1);

namespace App\Domain\Orders\Actions;

use App\Domain\Catalog\Models\Variant;
use App\Domain\Finance\Actions\ApplyChargeRules;
use App\Domain\Inventory\Actions\ApplyMovement;
use App\Domain\Inventory\Actions\LockInventoryRows;
use App\Domain\Inventory\Enums\MovementType;
use App\Domain\Inventory\Models\InventoryLevel;
use App\Domain\Inventory\Support\MovementKey;
use App\Domain\Inventory\Support\SellableStock;
use App\Domain\Orders\Enums\OrderEventType;
use App\Domain\Orders\Enums\StockStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderEvent;
use App\Domain\Orders\Models\OrderLine;
use App\Domain\Orders\Support\IncomingOrder;
use App\Domain\Orders\Support\IncomingOrderLine;
use App\Support\Privacy\SealedJson;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Kanal siparişini alır ve stoğu düşürür — tek transaction.
 *
 * Mimari Karar Dokümanı v2.2 · §5 · Sipariş alımı, §1 · Kararlar 07, 09, 24.
 *
 * SORUMLULUK SINIRI (§5):
 *   YAPAR:   transaction açar · domain kaydını yazar · TÜM varyantları TEK
 *            sorguda kilitler · satır başına ApplyMovement çağırır · commit eder
 *   YAPMAZ:  ledger yazmaz, bakiye hesaplamaz — o ApplyMovement'ın işi
 *
 * DEĞİŞMEZ KURALLAR:
 *   - Sipariş ASLA reddedilmez veya geri alınmaz. Pazaryeri onu kabul etmiştir;
 *     bu otoriter gerçektir. Stok yetmese bile bakiye negatife düşer ve satır
 *     OVERSOLD işaretlenir.
 *   - Kilit TEK sorguda, ORDER BY variant_id ile alınır (LockInventoryRows).
 *   - Transaction içinde HİÇBİR HTTP çağrısı yok: kilit süresi ağ gecikmesine
 *     bağlanamaz. Hedef kilit süresi < 50 ms.
 *   - Deadlock (40P01) geçici hatadır; 3 kez yeniden denenir.
 *
 * Bu sınıf YALNIZCA order.created yolu içindir. Güncelleme, iptal ve iade
 * mevcut siparişi bulur ve order_events üzerinden işlenir (Karar 24) — hepsi
 * tek yola girseydi güncellemeler ON CONFLICT DO NOTHING dalına düşer ve
 * sessizce yutulurdu.
 */
final class IngestChannelOrder
{
    public function __construct(
        private readonly ApplyMovement $applyMovement = new ApplyMovement,
        private readonly LockInventoryRows $lockInventoryRows = new LockInventoryRows,
        private readonly ApplyChargeRules $chargeRules = new ApplyChargeRules(new RecordOrderCharge),
    ) {}

    public function run(IncomingOrder $incoming, string $warehouseId): Order
    {
        $tenantId = TenantContext::idOrFail();

        return DB::transaction(function () use ($incoming, $warehouseId, $tenantId): Order {

            // (1) Sipariş IDEMPOTENT yazılır.
            //     (channel_connection_id, external_id) tekilliği çıpadır:
            //     aynı sipariş ikinci kez geldiğinde stok ikinci kez düşmez.
            [$order, $isNew] = $this->recordOrder($incoming, $tenantId);

            if (! $isNew) {
                return $order;              // bu sipariş zaten alınmış
            }

            $lines = $this->recordLines($order, $incoming, $tenantId);

            // Kâr paneli B: kanal kesinti varsayılanından BEKLENEN komisyon,
            // kargo ve paketleme (kural yoksa hiçbir şey yazılmaz).
            $this->chargeRules->forOrder($order);

            // (2) TÜM varyantlar TEK sorguda, variant_id sırasıyla kilitlenir.
            //     Eşzamanlı ikinci sipariş burada BEKLER.
            $variantIds = $incoming->variantIds();

            if ($variantIds === []) {
                return $order;              // hiçbir satır eşleşmedi, stok yok
            }

            // SET satırı stok taşımaz: kilit ve hareket BİLEŞENLERİNE gider.
            // Kilit listesi bileşenlerle genişler ve yine tek sorguda, aynı
            // sırayla alınır — setin bileşeni ile ayrı satırdaki aynı ürün
            // tek satır kilidiyle korunur.
            $targets = SellableStock::targetsOf($tenantId, $variantIds);
            $levels = $this->lockInventoryRows->run($warehouseId, self::stockBearing($targets));

            // (3) Satır başına hareket. Kilit zaten alınmış durumda.
            foreach ($lines as $line) {
                if (! $line->isStockable()) {
                    continue;               // eşleşmemiş SKU — PENDING kalır
                }

                $this->applyLine($order, $line, $targets[$line->variant_id] ?? [], $levels, $warehouseId, $incoming);
            }

            return $order->refresh();
        }, attempts: 3);
    }

    /**
     * Siparişi idempotent yazar.
     *
     * insertOrIgnore + okuma kullanılıyor, istisna yakalamaya güvenilmiyor:
     * PostgreSQL'de tekillik ihlali transaction'ı kirletir ve sonraki her
     * sorgu hata verir. ON CONFLICT DO NOTHING bunu baştan engeller.
     *
     * @return array{0: Order, 1: bool} [sipariş, yeni mi]
     */
    private function recordOrder(IncomingOrder $incoming, string $tenantId): array
    {
        $now = now();

        DB::table('orders')->insertOrIgnore([
            'id' => Order::generateUuidV7(),
            'tenant_id' => $tenantId,
            'channel_connection_id' => $incoming->channelConnectionId,
            'external_id' => $incoming->externalId,
            'external_number' => $incoming->externalNumber,
            'status' => $incoming->status,
            'financial_status' => $incoming->financialStatus,
            'state' => $incoming->state?->value,
            'state_changed_at' => $incoming->state === null ? null : $now,
            'currency' => $incoming->currency,
            'subtotal' => $incoming->subtotal,
            'shipping_total' => $incoming->shippingTotal,
            'tax_total' => $incoming->taxTotal,
            'grand_total' => $incoming->grandTotal,
            'placed_at' => $incoming->placedAt ?? $now,
            'customer_ref' => SealedJson::seal($incoming->customerRef),
            'export_type' => $incoming->exportType,
            'destination_country' => $incoming->destinationCountry,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $order = Order::query()
            ->where('channel_connection_id', $incoming->channelConnectionId)
            ->where('external_id', $incoming->externalId)
            ->firstOrFail();

        // Bu çağrı satırı yarattıysa henüz hiç satırı ve olayı yoktur.
        $isNew = ! OrderEvent::query()
            ->where('order_id', $order->id)
            ->where('type', OrderEventType::CREATED->value)
            ->exists();

        if ($isNew) {
            OrderEvent::create([
                'tenant_id' => $tenantId,
                'order_id' => $order->id,
                'type' => OrderEventType::CREATED,
                'external_ref' => $incoming->externalId,
                'payload' => ['lines' => count($incoming->lines)],
                'occurred_at' => $incoming->placedAt ?? $now,
                'source' => 'webhook',
                'inbox_message_id' => $incoming->inboxMessageId,
            ]);
        }

        return [$order, $isNew];
    }

    /**
     * Sipariş satırlarını yazar.
     *
     * @return Collection<int, OrderLine>
     */
    private function recordLines(Order $order, IncomingOrder $incoming, string $tenantId): Collection
    {
        $now = now();

        // SATIŞ ANI MALİYETİ — varyantın ŞU ANKİ maliyeti satış anında
        // dondurulur; sonradan değişen maliyet geçmiş kârı değiştirmez (ADR-002).
        $costs = $this->costsFor($incoming);

        $rows = array_map(fn (IncomingOrderLine $line): array => [
            'id' => OrderLine::generateUuidV7(),
            'tenant_id' => $tenantId,
            'order_id' => $order->id,
            'variant_id' => $line->variantId,
            'external_line_id' => $line->externalLineId,
            'sku' => $line->sku,
            'title' => $line->title,
            'quantity' => $line->quantity,
            'quantity_cancelled' => 0,
            'quantity_returned' => 0,
            'quantity_fulfilled' => 0,
            'unit_price' => $line->unitPrice,
            'line_total' => $line->lineTotal,
            'stock_status' => StockStatus::PENDING->value,
            'gross_line_total' => $line->grossLineTotal,
            'discount_total' => $line->discountTotal,
            'net_line_total' => $line->netLineTotal,
            'amounts_include_vat' => $line->amountsIncludeVat,
            'vat_rate' => $line->vatRate,
            'vat_amount' => $line->vatAmount,
            'financials_source' => $line->financialsSource === [] ? null : json_encode($line->financialsSource, JSON_THROW_ON_ERROR),
            'financials_captured_at' => $line->hasFinancials() ? $now : null,
            'unit_cost' => $costs[$line->variantId ?? '']['cost'] ?? null,
            'cost_currency' => $costs[$line->variantId ?? '']['currency'] ?? null,
            'cost_captured_at' => isset($costs[$line->variantId ?? '']) ? $now : null,
            'created_at' => $now,
            'updated_at' => $now,
        ], $incoming->lines);

        DB::table('order_lines')->insertOrIgnore($rows);

        return OrderLine::query()->where('order_id', $order->id)->get();
    }

    /**
     * Eşleşen varyantların maliyeti — maliyeti girilmemiş varyant yok sayılır
     * (NULL = bilinmiyor; 0 maliyet uydurulmaz).
     *
     * @return array<string, array{cost: string, currency: string}>
     */
    private function costsFor(IncomingOrder $incoming): array
    {
        $ids = $incoming->variantIds();

        if ($ids === []) {
            return [];
        }

        return Variant::query()
            ->whereIn('id', $ids)
            ->whereNotNull('cost_price')
            ->get(['id', 'cost_price', 'currency'])
            ->mapWithKeys(static fn (Variant $v): array => [
                $v->id => ['cost' => (string) $v->cost_price, 'currency' => (string) $v->currency],
            ])
            ->all();
    }

    /**
     * Hedeflerin stok taşıyan varyantları — kilit listesi.
     *
     * @param  array<string, list<array{variant_id: string, quantity: int}>>  $targets
     * @return list<string>
     */
    public static function stockBearing(array $targets): array
    {
        $ids = [];

        foreach ($targets as $list) {
            foreach ($list as $target) {
                $ids[] = $target['variant_id'];
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Tek satırın stoğunu düşürür ve sonucu işaretler.
     *
     * available_before KİLİTLİ satırdan okunur; kilit alınmadan okunsaydı
     * OVERSOLD kararı yarış durumunda yanlış verilirdi.
     *
     * SET SATIRI: her bileşene (satır adedi × bileşen adedi) kadar SALE,
     * anahtar `sale:{satır}:{bileşen}`; "önce" stoğu bileşenlerden türetilen
     * set stoğudur (min ⌊available / adet⌋).
     *
     * @param  list<array{variant_id: string, quantity: int}>  $targets
     * @param  array<string, InventoryLevel>  $levels
     */
    private function applyLine(
        Order $order,
        OrderLine $line,
        array $targets,
        array $levels,
        string $warehouseId,
        IncomingOrder $incoming,
    ): void {
        $bundle = ! ($targets === [['variant_id' => $line->variant_id, 'quantity' => 1]]);

        if ($targets === []) {
            return;                         // bileşensiz set — stok yok, PENDING kalır
        }

        $availableBefore = null;

        foreach ($targets as $target) {
            $sets = (int) floor($levels[$target['variant_id']]->available / $target['quantity']);
            $availableBefore = $availableBefore === null ? $sets : min($availableBefore, $sets);
        }

        foreach ($targets as $target) {
            $this->applyMovement->run(
                warehouseId: $warehouseId,
                variantId: $target['variant_id'],
                type: MovementType::SALE,
                quantity: $line->quantity * $target['quantity'],
                idempotencyKey: $bundle ? MovementKey::component(MovementKey::sale($line->id), $target['variant_id']) : MovementKey::sale($line->id),
                sourceType: $bundle ? ApplyMovement::SOURCE_BUNDLE_COMPONENT : 'order_line',
                sourceId: $line->id,
                channelConnectionId: $incoming->channelConnectionId,
            );
        }

        // Sipariş satırı işaretlenir. SİPARİŞ ASLA GERİ ALINMAZ.
        $status = StockStatus::forAvailability($availableBefore, $line->quantity);

        $line->forceFill([
            'stock_status' => $status->value,
            'stock_applied_at' => now(),
            // Satış anı set görüntüsü — iptal/iade bunu okur.
            'bundle_components' => $bundle ? $targets : null,
        ])->save();

        // Fazla satışta AYRICA denetim olayı. Bu olay bizim ürettiğimizdir ve
        // external_ref taşımaz — kısmi tekillik indeksi onu kapsamaz.
        if ($status->isOversold()) {
            OrderEvent::create([
                'tenant_id' => $order->tenant_id,
                'order_id' => $order->id,
                'order_line_id' => $line->id,
                'type' => OrderEventType::OVERSELL_DETECTED,
                'quantity' => $line->quantity,
                'external_ref' => null,
                'payload' => [
                    'variant_id' => $line->variant_id,
                    'available_before' => $availableBefore,
                    'available_after' => $availableBefore - $line->quantity,
                ],
                'occurred_at' => now(),
                'source' => 'system',
            ]);
        }
    }
}
