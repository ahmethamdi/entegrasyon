<?php

declare(strict_types=1);

namespace App\Domain\Orders\Routing;

use App\Domain\Channels\Contracts\MapsOrderState;
use App\Domain\Channels\Contracts\SupportsOrders;
use App\Domain\Channels\Registry\AdapterRegistry;
use App\Domain\Invoicing\Actions\MaybeAutoInvoice;
use App\Domain\Messaging\Actions\WakeDeferredOrderEvents;
use App\Domain\Messaging\Models\InboxMessage;
use App\Domain\Messaging\Support\DeferUntilOrderArrives;
use App\Domain\Orders\Actions\ApplyOrderCancellation;
use App\Domain\Orders\Actions\ApplyOrderReturn;
use App\Domain\Orders\Actions\IngestChannelOrder;
use App\Domain\Orders\Actions\RecordOrderRefunds;
use App\Domain\Orders\Actions\TransitionOrderState;
use App\Domain\Orders\Actions\UpdateFulfillment;
use App\Domain\Orders\Actions\UpdateOrderSnapshot;
use App\Domain\Orders\Enums\OrderEventType;
use App\Domain\Orders\Enums\OrderState;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Support\CancellationEvent;
use App\Domain\Orders\Support\CancelledLine;
use App\Domain\Orders\Support\FulfillmentEvent;
use App\Domain\Orders\Support\OrderSnapshotEvent;
use App\Domain\Orders\Support\ReturnedLine;
use App\Domain\Orders\Support\ReturnEvent;
use App\Domain\Sync\Support\NormalizedOrderEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Sipariş olaylarını tipine göre AYRI yollara dağıtır.
 *
 * Mimari Karar Dokümanı v2.2 · §6 · Sipariş olayı yönlendirme, §1 · Karar 24.
 *
 * DEĞİŞMEZ KURAL:
 *   orders üzerindeki UNIQUE(channel_connection_id, external_id) kısıtı
 *   YALNIZCA yeni sipariş almak için kullanılır. Güncelleme, iptal, iade ve
 *   kargo olayları bu yola girerse ON CONFLICT DO NOTHING dalına düşer ve
 *   SESSİZCE YUTULUR — iptaller hiçbir zaman işlenmez ve stok geri gelmez.
 *
 *   Bedeli burada açık tip dağıtımı yapmaktır; kabul edilmiştir.
 *
 * SIRA BAĞIMSIZLIĞI (A14): güncelleme veya kargo olayı, oluşturma
 * olayından ÖNCE gelebilir — webhook kanalı sırayı garanti etmez, yoklama
 * kanalı (Trendyol) siparişi ilk kez "Picking"/"Shipped" durumunda
 * görebilir. Önceden bu olay log'a düşüp SESSİZCE kayboluyordu: sipariş
 * hiç yaratılmaz, stok hiç düşmezdi. Artık kaçırılan yaratma TAMAMLANIR
 * (`adoptMissedOrder`) — ama yalnızca bağlantıdan SONRA verilmiş siparişte.
 */
final class OrderEventRouter
{
    public function __construct(
        private readonly AdapterRegistry $adapters = new AdapterRegistry,
        private readonly IngestChannelOrder $ingestOrder = new IngestChannelOrder,
        private readonly ApplyOrderCancellation $applyCancellation = new ApplyOrderCancellation,
        private readonly ApplyOrderReturn $applyReturn = new ApplyOrderReturn,
        // §13 · Faz 3 — bu ikisi olmadan UPDATED ve FULFILLED olayları
        // yalnızca log'lanıyordu ve sessizce düşüyordu.
        private readonly UpdateOrderSnapshot $updateSnapshot = new UpdateOrderSnapshot,
        private readonly UpdateFulfillment $updateFulfillment = new UpdateFulfillment,
        // Otomatik fatura — durum ilerleyince ayara göre istek açar. Sipariş
        // yolunun bir parçası DEĞİLDİR: hatası log'a düşer, olay yine işlenir.
        private readonly MaybeAutoInvoice $autoInvoice = new MaybeAutoInvoice,
        private readonly WakeDeferredOrderEvents $wakeDeferred = new WakeDeferredOrderEvents,
        // ADR-001 · kanonik durumun tek yazma noktası.
        private readonly TransitionOrderState $transition = new TransitionOrderState,
        // ADR-002 · iadenin para tarafı — stoktan ayrı.
        private readonly RecordOrderRefunds $recordRefunds = new RecordOrderRefunds,
    ) {}

    public function route(InboxMessage $message): void
    {
        $connection = $message->connection;

        if ($connection === null) {
            throw new RuntimeException("Inbox mesajı {$message->id} için bağlantı bulunamadı.");
        }

        $adapter = $this->adapters->for($connection);

        if (! $adapter instanceof SupportsOrders) {
            Log::warning('inbox.channel_does_not_support_orders', [
                'message' => $message->id,
                'channel' => $connection->channel_type_code,
            ]);

            return;                     // yetenek yok — mesaj işlenmiş sayılır
        }

        $normalized = $adapter->parseOrderEvent($message);

        if ($normalized === null) {
            // Adapter bu mesajı sipariş olayı olarak tanımadı (ürün güncelleme
            // webhook'u olabilir). Mesaj işlenmiş sayılır; aksi halde kurtarma
            // taraması onu sonsuza kadar yeniden dener.
            Log::info('inbox.not_an_order_event', ['message' => $message->id]);

            return;
        }

        $type = OrderEventType::tryFrom($normalized->type);

        if ($type === null) {
            Log::warning('inbox.unknown_order_event_type', [
                'message' => $message->id,
                'type' => $normalized->type,
            ]);

            return;
        }

        // KANONİK DURUM YALNIZ ADAPTER'DA EŞLENİR (ADR-001); çekirdek kanal
        // kelimesi tanımaz. Yeteneği olmayan kanalda null = "değişmedi".
        $state = $adapter instanceof MapsOrderState ? $adapter->orderStateFor($normalized) : null;

        match ($type) {
            // YENİ SİPARİŞ — tekillik kısıtı yalnızca burada anlamlı.
            OrderEventType::CREATED => $this->handleCreated($normalized, $message, $state),

            // MEVCUT SİPARİŞ — önce bulunur, sonra olay uygulanır.
            OrderEventType::CANCELLED => $this->handleCancelled($normalized, $message, $state),
            OrderEventType::RETURNED => $this->handleReturned($normalized, $message, $state),

            // Güncelleme ve kargo: sipariş anlık görüntüsünü tazeler, stok
            // hareketi ÜRETMEZ (§4). Mal satışta zaten düşülmüştür;
            // hareket üretselerdi aynı satış iki kez düşülürdü.
            OrderEventType::UPDATED => $this->handleUpdated($normalized, $message, $state),
            OrderEventType::FULFILLED => $this->handleFulfilled($normalized, $message, $state),

            // Bizim ürettiğimiz denetim olayı kanaldan gelmez.
            OrderEventType::OVERSELL_DETECTED => null,
        };
    }

    /**
     * ⚠️ BAĞLANTIDAN ÖNCE VERİLMİŞ SİPARİŞ ALINMAZ (A14, `created` için de):
     * o satış içe aktarılan açılış stoğunda ZATEN düşülmüştür, burada
     * yaratmak ikinci kez düşerdi. Yoklama DEĞİŞİKLİK tarihine göre sorar;
     * yani kural olmadan eski siparişler yalnız ilk turda değil, durumları
     * her değiştiğinde süresiz gelirdi (gerçek PrestaShop 8.2'de ölçüldü).
     *
     * Tarih ya da bağlantı anı bilinmiyorsa sipariş ALINIR: `created` siparişin
     * tek giriş yoludur ve elenen yeni sipariş bir daha gelmez. Bizde zaten
     * kayıtlı sipariş de elenmez; durumu ilerlemeye devam eder.
     */
    private function handleCreated(NormalizedOrderEvent $normalized, InboxMessage $message, ?OrderState $state = null): void
    {
        if ($this->placedBeforeConnection($normalized, $message) && ! $this->orderExists($normalized, $message)) {
            Log::info('inbox.event_for_pre_connection_order', [
                'message' => $message->id,
                'external_order_id' => $normalized->externalOrderId,
                'type' => $normalized->type,
            ]);

            return;
        }

        $incoming = OrderPayloadMapper::toIncomingOrder(
            $normalized,
            $message->channel_connection_id,
            $message->id,
            $state,
        );

        $order = $this->ingestOrder->run($incoming, $this->defaultWarehouseId($message->tenant_id));

        // Sipariş zaten vardıysa (tekrar gelen `created`) durum yine ileri
        // taşınabilir; geri gidemez (`TransitionOrderState`).
        if ($state !== null && $order->state !== $state->value) {
            $this->transition->run($order, $state);
        }

        // Siparişten ÖNCE gelip ertelenmiş iptal/iade olayları beklemeden
        // işlensin (P0-1). Sipariş zaten varsa da çağrılır: zararsızdır ve
        // yarışta kaçmış bir uyandırmayı telafi eder.
        $this->wakeDeferred->run($message->channel_connection_id, $normalized->externalOrderId, $message->id);
    }

    private function handleCancelled(NormalizedOrderEvent $normalized, InboxMessage $message, ?OrderState $state = null): void
    {
        $order = $this->resolveOrderOrDefer($normalized, $message);

        if ($order === null) {
            return;
        }

        $this->syncHeaderStatus($order, $normalized, $state);

        $lines = OrderPayloadMapper::toAffectedLines($normalized, $order);

        if ($lines === []) {
            Log::warning('inbox.cancellation_without_matching_lines', ['message' => $message->id]);

            return;
        }

        $this->applyCancellation->run(new CancellationEvent(
            orderId: $order->id,
            externalRef: $normalized->externalRef,
            lines: array_map(
                static fn (array $pair): CancelledLine => new CancelledLine($pair['line_id'], $pair['quantity']),
                $lines,
            ),
            payload: $normalized->payload,
            occurredAt: $normalized->occurredAt,
            inboxMessageId: $message->id,
        ));

        // Sonuç kalem sayaçlarından: tamamı iptalse `cancelled`.
        $this->transition->syncFromLines($order);
    }

    private function handleReturned(NormalizedOrderEvent $normalized, InboxMessage $message, ?OrderState $state = null): void
    {
        $order = $this->resolveOrderOrDefer($normalized, $message);

        if ($order === null) {
            return;
        }

        $this->syncHeaderStatus($order, $normalized, $state);

        $lines = OrderPayloadMapper::toAffectedLines($normalized, $order);

        // PARA TARAFI STOKTAN ÖNCE ve ondan BAĞIMSIZ: stoğa dönmeyen
        // (no_restock) bir iade de para iadesidir ve kâr hesabına girer.
        $this->recordRefunds->run($order, $normalized, $message->id, $lines);

        // Kanal iade stoğunu AYRI bir talep yolundan getiriyor (S4 · Trendyol
        // claim): bu olay yalnız başlığı ve para kaydını günceller; stok ve
        // kalem sayaçları talep yolunun işidir — aynı iade iki kez stoklanmaz.
        if (($normalized->payload['returns_restocked_via_claims'] ?? false) === true) {
            return;
        }

        if ($lines === []) {
            Log::warning('inbox.return_without_matching_lines', ['message' => $message->id]);

            return;
        }

        $this->applyReturn->run(new ReturnEvent(
            orderId: $order->id,
            externalRef: $normalized->externalRef,
            lines: array_map(
                static fn (array $pair): ReturnedLine => new ReturnedLine($pair['line_id'], $pair['quantity']),
                $lines,
            ),
            payload: $normalized->payload,
            occurredAt: $normalized->occurredAt,
            inboxMessageId: $message->id,
            // Miktarın HEDEF mi ARTIŞ mı olduğu kanalın ŞEKLİDİR ve
            // normalizer söyler — `if ($channel === 'woocommerce')` YAZILMAZ.
            cumulative: (bool) ($normalized->payload['returned_quantities_cumulative'] ?? false),
        ));

        // Kısmi iade `partially_returned`, kalan yoksa `returned`.
        $this->transition->syncFromLines($order);
    }

    /**
     * Siparişi external_id ile bulur.
     *
     * Bulunamazsa güncelleme, oluşturma olayından ÖNCE gelmiş demektir.
     * Doğru çözüm kanaldan tam siparişi çekip önce almaktır; o yol adapter'ın
     * sipariş çekme yeteneğine bağlı ve henüz yazılmadı. Olay SESSİZCE
     * yutulmuyor — uyarı düşüyor ki eksik görünür kalsın.
     */
    /**
     * Sipariş bizde yoksa ve kaçırıldıysa YARATIR; aksi hâlde null (A14).
     *
     * ⚠️ YALNIZCA BAĞLANTIDAN SONRA VERİLEN SİPARİŞ. Bağlantıdan önce
     * verilmiş sipariş, kanaldan içe aktarılan açılış stoğuna ZATEN
     * yansımıştır; onu şimdi yaratmak aynı satışı İKİNCİ kez düşerdi.
     * Ölçüt olayın `placedAt`'idir — siparişin
     * YARATILMA anı (olayın güncellenme anı değil).
     * Tarih ya da bağlantı zamanı bilinmiyorsa YARATILMAZ: emin
     * olunamayan durumda çift düşüş, kaçırılan düşüşten kötüdür.
     *
     * KALEMSİZ GÖVDEDEN SİPARİŞ YARATILMAZ: bazı kanallar durum
     * güncellemesinde kalemleri taşımaz; boş sipariş stok düşmez ve
     * sonraki tam olayın yaratmasını "zaten alınmış" diye engellerdi.
     *
     * Yaratma idempotenttir: asıl `created` olayı sonra gelirse
     * `IngestChannelOrder` siparişi bulur ve stoğu ikinci kez düşmez.
     */
    private function adoptMissedOrder(NormalizedOrderEvent $normalized, InboxMessage $message, ?OrderState $state = null): ?Order
    {
        if ($this->orderExists($normalized, $message)) {
            return null;
        }

        $connectedAt = $message->connection?->connected_at;
        $placedAt = $normalized->placedAt;

        if ($connectedAt === null || $placedAt === null || $placedAt < $connectedAt->toDateTimeImmutable()) {
            return null;
        }

        if (! is_array($normalized->payload['lines'] ?? null) || $normalized->payload['lines'] === []) {
            return null;
        }

        Log::info('inbox.missed_order_adopted', [
            'message' => $message->id,
            'external_order_id' => $normalized->externalOrderId,
            'type' => $normalized->type,
        ]);

        $this->handleCreated($normalized, $message, $state);

        return Order::query()
            ->where('channel_connection_id', $message->channel_connection_id)
            ->where('external_id', $normalized->externalOrderId)
            ->first();
    }

    /**
     * İptal/iade siparişin BAŞLIK durumunu da günceller.
     *
     * Bu yollar kalemleri ve stoğu işler ama başlığa dokunmuyordu: gerçek
     * Trendyol iptalinde kalem "1 iptal" gösterirken sipariş hâlâ
     * "ReadyToShip" yazıyordu (6 Eki). Kalem eşleşmese bile başlık
     * güncellenir — satıcı siparişin iptal olduğunu görmeli.
     */
    private function syncHeaderStatus(Order $order, NormalizedOrderEvent $normalized, ?OrderState $state = null): void
    {
        // Kanonik durum önce: geçiş kuralı geri yazımı reddeder.
        $this->transition->run($order, $state);

        $changes = [];

        foreach (['status', 'financial_status'] as $field) {
            $value = $normalized->payload[$field] ?? null;

            if (is_string($value) && $value !== '' && $order->{$field} !== $value) {
                $changes[$field] = $value;
            }
        }

        if ($changes !== []) {
            $order->forceFill($changes)->save();
        }
    }

    /**
     * İptal/iade için sipariş — YOKSA OLAY ERTELENİR, KAYBOLMAZ (P0-1).
     *
     * Önceden sipariş bulunamayınca olay uyarıyla "işlendi" sayılırdı: sipariş
     * sonra gelir, stok düşer ve iptal/iade HİÇ uygulanmazdı.
     *
     * Sipariş SAHİPLENİLMEZ (A14'ün tersi): iptal/iade gövdesindeki kalem
     * miktarı siparişin tamamını değil yalnız iptal/iade edilen kısmı taşıyabilir;
     * ondan sipariş yaratmak asıl `created` olayını "zaten var" diye eler ve
     * kalan adetler hiç düşülmezdi. Beklemek güvenli taraftır.
     *
     * Tek istisna: sipariş BAĞLANTIDAN ÖNCE verilmişse (A14 kuralı) hiç
     * gelmeyecektir — o satış açılış stoğundadır, olay işlenmiş sayılır.
     */
    private function resolveOrderOrDefer(NormalizedOrderEvent $normalized, InboxMessage $message): ?Order
    {
        $order = Order::query()
            ->where('channel_connection_id', $message->channel_connection_id)
            ->where('external_id', $normalized->externalOrderId)
            ->first();

        if ($order !== null) {
            return $order;
        }

        if ($this->placedBeforeConnection($normalized, $message)) {
            Log::info('inbox.event_for_pre_connection_order', [
                'message' => $message->id,
                'external_order_id' => $normalized->externalOrderId,
                'type' => $normalized->type,
            ]);

            return null;
        }

        throw new DeferUntilOrderArrives($normalized->externalOrderId);
    }

    /** Yalnız iki tarih de BİLİNİYORSA `true`. */
    private function placedBeforeConnection(NormalizedOrderEvent $normalized, InboxMessage $message): bool
    {
        $connectedAt = $message->connection?->connected_at;

        return $connectedAt !== null
            && $normalized->placedAt !== null
            && $normalized->placedAt < $connectedAt->toDateTimeImmutable();
    }

    private function orderExists(NormalizedOrderEvent $normalized, InboxMessage $message): bool
    {
        return Order::query()
            ->where('channel_connection_id', $message->channel_connection_id)
            ->where('external_id', $normalized->externalOrderId)
            ->exists();
    }

    private function resolveOrder(NormalizedOrderEvent $normalized, InboxMessage $message): ?Order
    {
        $order = Order::query()
            ->where('channel_connection_id', $message->channel_connection_id)
            ->where('external_id', $normalized->externalOrderId)
            ->first();

        if ($order === null) {
            Log::warning('inbox.order_not_found_for_event', [
                'message' => $message->id,
                'external_order_id' => $normalized->externalOrderId,
                'type' => $normalized->type,
            ]);
        }

        return $order;
    }

    /**
     * Sipariş anlık görüntüsünü tazeler — STOK HAREKETİ ÜRETMEZ (§4).
     *
     * Mal satışta zaten düşülmüştür. Bu yol hareket üretseydi aynı satış
     * iki kez düşülür ve bakiye KALICI olarak bozulurdu.
     */
    private function handleUpdated(NormalizedOrderEvent $normalized, InboxMessage $message, ?OrderState $state = null): void
    {
        $order = $this->adoptMissedOrder($normalized, $message, $state) ?? $this->resolveOrder($normalized, $message);

        if ($order === null) {
            return;
        }

        $payload = $normalized->payload;

        $updated = $this->updateSnapshot->run(new OrderSnapshotEvent(
            orderId: $order->id,
            externalRef: $normalized->externalRef,
            status: isset($payload['status']) ? (string) $payload['status'] : null,
            financialStatus: isset($payload['financial_status'])
                ? (string) $payload['financial_status']
                : null,
            payload: $payload,
            occurredAt: $normalized->occurredAt,
            inboxMessageId: $message->id,
            exportType: isset($payload['export_type']) ? (string) $payload['export_type'] : null,
            destinationCountry: isset($payload['destination_country']) ? (string) $payload['destination_country'] : null,
        ));

        // Trendyol `Shipped`/`Delivered` bu yoldan gelir. Olay daha önce
        // işlenmiş olsa da (`UpdateOrderSnapshot` erken döner) kanca yine
        // sorulur: önceki tur fatura isteği açamadan düşmüşse yoklamanın
        // bir sonraki görüşü onu tamamlar. Tekrar zararsızdır.
        if ($updated !== null) {
            $this->transition->run($updated, $state);

            $this->autoInvoice->run(
                $updated,
                MaybeAutoInvoice::stageOfState($updated->state) ?? MaybeAutoInvoice::stageOf($updated->status),
            );
        }
    }

    /**
     * Kargo bildirimini kaydeder — STOK HAREKETİ ÜRETMEZ (§4).
     *
     * Kargo yalnızca teslim durumunu izler. Paketin durumu otomatik fatura
     * kancasına da gider; paket durumu yoksa siparişin başlık durumu.
     */
    private function handleFulfilled(NormalizedOrderEvent $normalized, InboxMessage $message, ?OrderState $state = null): void
    {
        $order = $this->adoptMissedOrder($normalized, $message, $state) ?? $this->resolveOrder($normalized, $message);

        if ($order === null) {
            return;
        }

        $payload = $normalized->payload;

        /** @var array<string, mixed> $shipment */
        $shipment = is_array($payload['fulfillment'] ?? null) ? $payload['fulfillment'] : [];

        $fulfillment = $this->updateFulfillment->run(new FulfillmentEvent(
            orderId: $order->id,
            externalId: isset($shipment['external_id']) ? (string) $shipment['external_id'] : null,
            carrier: isset($shipment['carrier']) ? (string) $shipment['carrier'] : null,
            trackingNumber: isset($shipment['tracking_number'])
                ? (string) $shipment['tracking_number']
                : null,
            status: isset($shipment['status'])
                ? (string) $shipment['status']
                : (isset($payload['status']) ? (string) $payload['status'] : null),
            payload: $payload,
            occurredAt: $normalized->occurredAt,
            inboxMessageId: $message->id,
        ));

        if ($fulfillment !== null) {
            // Kargo kaydı = en az "kargoda". Kanal açık bir durum verdiyse o,
            // paket teslim dediyse "teslim edildi".
            $this->transition->run($order, $state ?? (
                MaybeAutoInvoice::stageOf($fulfillment->status) === MaybeAutoInvoice::STAGE_DELIVERED
                    ? OrderState::DELIVERED
                    : OrderState::SHIPPED
            ));

            $this->autoInvoice->run(
                $order,
                MaybeAutoInvoice::stageOf($fulfillment->status)
                    ?? MaybeAutoInvoice::stageOfState($order->state)
                    ?? MaybeAutoInvoice::stageOf($order->status),
            );
        }
    }

    private function defaultWarehouseId(string $tenantId): string
    {
        $id = DB::table('warehouses')
            ->where('tenant_id', $tenantId)
            ->where('is_default', true)
            ->value('id');

        if ($id === null) {
            throw new RuntimeException("Kiracı {$tenantId} için varsayılan depo yok.");
        }

        return (string) $id;
    }
}
