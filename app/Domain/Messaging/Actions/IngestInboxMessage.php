<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Actions;

use App\Domain\Channels\Models\ChannelConnection;
use App\Domain\Messaging\Models\InboxMessage;
use App\Support\Privacy\PersonalDataMask;
use App\Support\Privacy\SealedJson;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * Gelen mesajı tekilleştirerek kaydeder — TEK gelen hat.
 *
 * Mimari Karar Dokümanı v2.2 · §6 · Inbox, §1 · Karar 23, §4 · inbox_messages.
 *
 * WEBHOOK VE YOKLAMA AYNI TABLOYA YAZAR. İki ayrı yol olsaydı tekilleştirme
 * iki kez yazılır, biri unutulurdu; kurtarma taraması da iki yeri bilmek
 * zorunda kalırdı.
 *
 * HAM GÖVDE ÖNCE YAZILIR, SONRA AYRIŞTIRILIR: ayrıştırma hatası siparişin
 * kaybolmasına değil, satırın failed durumuna düşmesine yol açar ve mesaj
 * yeniden işlenebilir.
 *
 * ÇİFT TEKİLLEŞTİRME:
 *   Birincil  external_event_id — kanalın gerçek olay kimliği
 *   Son çare  payload_hash + saatlik pencere
 *
 * Hash yolu BİLİNÇLİ OLARAK SON ÇAREDİR: 10:59:59 ve 11:00:01'de gelen aynı
 * mesaj farklı pencerelere düşer. Woo (X-WC-Webhook-Delivery-ID), Shopify
 * (X-Shopify-Event-Id) ve Trendyol (sipariş numarası) kimlik verdiği için o
 * yol pratikte hiç çalışmaz. Yeni kanal eklerken olay kimliği aramak ilk iş
 * olmalıdır.
 */
final class IngestInboxMessage
{
    /**
     * Mesajı kaydeder; zaten varsa mevcut satırı döner.
     *
     * Dönen nesnenin wasRecentlyCreated bayrağı çağıranın kuyruğa atıp
     * atmayacağını belirler — tekrar gelen webhook ikinci kez işlenmez.
     *
     * @param  string  $payload  HAM gövde; ayrıştırılmadan saklanır
     */
    public function run(
        ChannelConnection $connection,
        string $source,
        ?string $externalEventId,
        string $eventType,
        string $payload,
        bool $signatureValid = true,
    ): InboxMessage {
        $tenantId = $connection->tenant_id;

        return TenantContext::runFor($tenantId, function () use (
            $connection, $source, $externalEventId, $eventType, $payload, $signatureValid, $tenantId,
        ): InboxMessage {
            $hash = InboxMessage::hashPayload($payload);
            $decoded = json_decode($payload, true);
            $now = now();
            $id = InboxMessage::generateUuidV7();

            // Tek INSERT. İki kısmi tekillik indeksinden hangisi devreye
            // girerse girsin, çakışma sessizce yutulur ve mevcut satır okunur.
            //
            // insertOrIgnore kullanılıyor, istisna yakalamaya güvenilmiyor:
            // PostgreSQL'de tekillik ihlali transaction'ı kirletir ve sonraki
            // her sorgu hata verir.
            DB::table('inbox_messages')->insertOrIgnore([
                'id' => $id,
                'tenant_id' => $tenantId,
                'channel_connection_id' => $connection->id,
                'source' => $source,
                'external_event_id' => $externalEventId,
                'event_type' => $eventType,
                'payload' => $this->encodePayload($payload, $decoded),
                'payload_hash' => $hash,
                'resource_id' => $this->resourceId($decoded),
                'signature_valid' => $signatureValid,
                'received_at' => $now,
                'status' => 'pending',
                'attempt_count' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $message = $this->find($connection, $externalEventId, $hash);

            // wasRecentlyCreated Eloquent'in bayrağıdır ve DB::table ile
            // yazdığımız için kendiliğinden dolmaz; çağıranın kuyruğa atma
            // kararı buna dayandığı için elle kuruluyor.
            //
            // Ölçüt satırın KİMLİĞİDİR, zaman damgası değil: zaman damgaları
            // saniye hassasiyetlidir ve aynı saniyede yazılan iki mesaj
            // ayırt edilemezdi. Bizim ürettiğimiz uuid geri geldiyse INSERT
            // gerçekten bu çağrıda oldu demektir.
            $message->wasRecentlyCreated = $message->id === $id;

            return $message;
        });
    }

    /**
     * Kaydı hangi tekilleştirme yolundan geldiyse ondan bulur.
     *
     * Olay kimliği varsa birincil indeks; yoksa hash + saatlik pencere.
     * Pencere veritabanında üretiliyor (date_trunc), bu yüzden burada
     * yeniden hesaplanmaz — iki taraf sapabilirdi.
     */
    private function find(
        ChannelConnection $connection,
        ?string $externalEventId,
        string $hash,
    ): InboxMessage {
        $query = InboxMessage::query()
            ->where('channel_connection_id', $connection->id);

        if ($externalEventId !== null) {
            return $query->where('external_event_id', $externalEventId)->firstOrFail();
        }

        return $query
            ->whereNull('external_event_id')
            ->where('payload_hash', $hash)
            ->orderByDesc('received_at')
            ->firstOrFail();
    }

    /**
     * Ham gövdeyi saklanacak biçime getirir: maskeli ve ŞİFRELİ.
     *
     * Geçersiz JSON gelirse ham metin sarmalanır: mesaj KAYBEDİLMEZ,
     * ayrıştırma hatası işleme aşamasında görülür ve satır failed olur.
     */
    private function encodePayload(string $payload, mixed $decoded): string
    {
        // Alıcının kişisel verisi SAKLANMAZ (gizlilik politikası §2.3).
        // Tekillik özeti (`payload_hash`) ham gövdeden hesaplanır; maske
        // yalnız saklanan kopyaya uygulanır.
        //
        // Kalan gövde de diskte şifreli durur (SealedJson): `DB::table()`
        // modelin `encrypted:array` cast'inden geçmez.
        if (is_array($decoded)) {
            return (string) SealedJson::seal(PersonalDataMask::apply($decoded));
        }

        return (string) SealedJson::seal(['_raw' => $payload]);
    }

    /**
     * Gövdenin üst düzey `id`'si (Shopify sipariş webhook'unda sipariş kimliği).
     *
     * Gövde şifreli olduğu için `payload->>'id'` artık sorgulanamaz;
     * Shopify'ın `customers/redact` isteği siparişi bu kolondan bulur
     * (ShopifyComplianceController).
     */
    private function resourceId(mixed $decoded): ?string
    {
        // Peaksite gövdesi zarflıdır (`resource`) ve kimliği gid'dir; KVKK
        // silme isteği siparişi SAYISAL kimlikle (`legacy_resource_id`) arar.
        // Mutabakat zarfsız `resource` biçimini yazar. Shopify'da bu alanlar
        // yoktur, davranış değişmez.
        if (is_array($decoded)) {
            $resource = is_array($decoded['resource'] ?? null) ? $decoded['resource'] : $decoded;

            // İade/kargo gövdesinin `id`'si o nesnenin kendi kimliğidir;
            // siparişe ait olduğunu `order_id` söyler. Bu sütunu yalnız KVKK
            // silmesi kullanır ve SİPARİŞ kimliğiyle arar — iade mesajı da
            // müşterinin silme talebinde bulunsun.
            $orderId = $resource['order_id'] ?? null;

            if (is_int($orderId) || (is_string($orderId) && ctype_digit($orderId))) {
                return (string) $orderId;
            }

            $legacy = $resource['legacy_resource_id'] ?? null;

            if (is_int($legacy) || (is_string($legacy) && ctype_digit($legacy))) {
                return (string) $legacy;
            }

            // legacy_resource_id yoksa gid'in sayısal ucu: KVKK silmesi aynı kimlikle eşlesin
            $gid = $resource['id'] ?? null;

            if (is_string($gid) && preg_match('~^gid://peaksite/[A-Za-z]+/(\d+)$~', $gid, $m) === 1) {
                return $m[1];
            }
        }

        $id = is_array($decoded) ? ($decoded['id'] ?? null) : null;

        return is_int($id) || (is_string($id) && $id !== '') ? mb_substr((string) $id, 0, 191) : null;
    }
}
