<?php

declare(strict_types=1);

namespace App\Domain\Channels\Adapters\Ideasoft;

use App\Domain\Channels\Contracts\AdapterResult;
use App\Domain\Channels\Contracts\ChannelAdapter;
use App\Domain\Channels\Contracts\DeclaresChannelCurrency;
use App\Domain\Channels\Contracts\DeclaresRequestQuota;
use App\Domain\Channels\Contracts\HealthResult;
use App\Domain\Channels\Contracts\MapsOrderState;
use App\Domain\Channels\Contracts\RateLimitProfile;
use App\Domain\Channels\Contracts\RefreshedCredentials;
use App\Domain\Channels\Contracts\SupportsCatalogImport;
use App\Domain\Channels\Contracts\SupportsFulfillment;
use App\Domain\Channels\Contracts\SupportsInventory;
use App\Domain\Channels\Contracts\SupportsOrders;
use App\Domain\Channels\Contracts\SupportsPricing;
use App\Domain\Channels\Contracts\SupportsTokenRefresh;
use App\Domain\Channels\Models\ChannelConnection;
use App\Domain\Channels\Support\ChannelHttpClient;
use App\Domain\Channels\Support\CredentialVault;
use App\Domain\Channels\Support\MapsOrderStateFromTable;
use App\Domain\Messaging\Models\InboxMessage;
use App\Domain\Orders\Models\Fulfillment;
use App\Domain\Orders\Models\Order;
use App\Domain\Sync\Enums\ErrorClass;
use App\Domain\Sync\Models\Listing;
use App\Domain\Sync\Support\InventoryPushBatch;
use App\Domain\Sync\Support\NormalizedOrderEvent;
use App\Domain\Sync\Support\OrderPage;
use App\Domain\Sync\Support\PricePushBatch;
use App\Domain\Sync\Support\RemoteInventorySnapshot;
use App\Domain\Sync\Support\RemotePriceSnapshot;
use App\Domain\Sync\Support\RemoteProduct;
use App\Domain\Sync\Support\RemoteProductPage;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonInterface;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use RuntimeException;
use Throwable;

/**
 * IdeaSoft kanal adapter'ı — Admin API (REST, JSON).
 *
 * Belge ve kaynak adresleri: `docs/IDEASOFT-API-NOTLARI.md`. Gerçek
 * mağazayla HENÜZ SINANMADI → kanal `is_active = false`.
 *
 * ─────────────────────────────────────────────────────────────────────
 * KİMLİK — MAĞAZANIN KENDİ API KAYDI (OAuth 2, `IdeasoftAuth`)
 * ─────────────────────────────────────────────────────────────────────
 * Satıcı IdeaSoft panelinde Entegrasyonlar → API → Ekle ile bir kayıt açar
 * ve çıkan Client ID / Client Secret'ı girer. Hesap kimliği mağazanın alan
 * adıdır; bütün adresler oradan kurulur.
 *
 * ─────────────────────────────────────────────────────────────────────
 * VARYANT AYRI ÜRÜNDÜR
 * ─────────────────────────────────────────────────────────────────────
 * Varyant, `parent` alanı ana ürünü gösteren bir ürün kaydıdır ve kendi
 * `sku` / `stockAmount` / `price1` değerini taşır. Ana ürün (`hasOption` = 1)
 * SATILAN bir şey değildir; içe aktarılsaydı aynı mal iki kez sayılırdı.
 *
 * ─────────────────────────────────────────────────────────────────────
 * ⚠️ PUT'UN KISMİ OLDUĞU BELGESİZ (DOĞRULANMADI)
 * ─────────────────────────────────────────────────────────────────────
 * Şemada tek zorunlu alan `id`'dir; gönderilmeyen alanın korunduğu hiçbir
 * yerde YAZMIYOR. Bütün ürünü okuyup geri yazmak daha tehlikelidir (arada
 * değişen fiyat/stok ezilirdi). Bu yüzden yalnız değişen alan gönderilir ve
 * yanıttaki ürünün `sku`'su denetlenir: boşalmışsa kanal alanları siliyordur
 * ve iş KALICI hatayla durur, ikinci ürüne geçilmez.
 *
 * ─────────────────────────────────────────────────────────────────────
 * `SupportsCatalog` BİLİNÇLİ OLARAK YOK
 * ─────────────────────────────────────────────────────────────────────
 * Ürün açma ucu var ama zorunlu alan listesi belgede yok ve KDV oranını
 * 34Pazar bilmiyor; tahmini KDV ile açılan ürün yanlış fatura üretirdi.
 */
final class IdeasoftAdapter implements ChannelAdapter, DeclaresChannelCurrency, MapsOrderState, SupportsCatalogImport, SupportsFulfillment, SupportsInventory, SupportsOrders, SupportsPricing, SupportsTokenRefresh
{
    use DeclaresRequestQuota;
    use MapsOrderStateFromTable;

    /**
     * Ham durum → kanonik durum (ADR-001).
     *
     * `fulfilled` = kargoya verildi sayıldı: `being_prepared` ve `delivered`
     * ayrı durumlar (DOĞRULANMADI). `refunded` burada YOK: para iadesidir,
     * malın döndüğünü söylemez. Mağazanın kendi adlandırdığı
     * `personal_status_*` de yok — anlamını bilmiyoruz.
     *
     * @var array<string, string>
     */
    private const ORDER_STATE_MAP = [
        'waiting_for_payment' => 'awaiting_payment',
        'waiting_for_approval' => 'awaiting_shipment',
        'approved' => 'awaiting_shipment',
        'being_prepared' => 'awaiting_shipment',
        'on_accumulation' => 'awaiting_shipment',
        'fulfilled' => 'shipped',
        'delivered' => 'delivered',
        'cancelled' => 'cancelled',
    ];

    /** Mağaza alan adı — hesap kimliği. SIR DEĞİL. */
    public const DOMAIN_KEY = 'ideasoft_domain';

    /** Mağaza para birimi (`settings`). Yoksa TRY. */
    public const CURRENCY_KEY = 'ideasoft_currency';

    public const DEFAULT_CURRENCY = 'TRY';

    public const CLIENT_ID_SECRET = 'client_id';

    public const CLIENT_SECRET_SECRET = 'client_secret';

    /** Liste uçlarının üst sınırı (şema: `limit` en çok 100). */
    private const PAGE_SIZE = 100;

    private const CHANNEL_TIMEZONE = 'Europe/Istanbul';

    public function __construct(
        private readonly ChannelConnection $connection,
        private readonly ChannelHttpClient $client,
    ) {}

    public function connection(): ChannelConnection
    {
        return $this->connection;
    }

    public function channelCurrency(): ?string
    {
        $value = $this->connection->settings[self::CURRENCY_KEY] ?? null;

        return is_string($value) && trim($value) !== '' ? strtoupper(trim($value)) : self::DEFAULT_CURRENCY;
    }

    // ---------------------------------------------------------------- sağlık

    /**
     * Ürün ve sipariş OKUMA izni birlikte denenir.
     *
     * İzinler IdeaSoft panelindeki API kaydında tek tek seçilir. Yalnız
     * ürün denenseydi sipariş izni unutulmuş bağlantı "sağlıklı" görünür,
     * siparişler hiç gelmez ve kimse fark etmezdi.
     */
    public function healthCheck(): HealthResult
    {
        $startedAt = hrtime(true);

        foreach (['products' => 'ürün', 'orders' => 'sipariş'] as $resource => $label) {
            try {
                $this->get($resource, ['limit' => 1]);
            } catch (RequestException $e) {
                return HealthResult::unhealthy(self::isPermissionDenied($e->response)
                    ? "IdeaSoft API kaydının {$label} okuma izni yok. IdeaSoft panelinde Entegrasyonlar → API sayfasından izni ver."
                    : $e->getMessage());
            } catch (Throwable $e) {
                return HealthResult::unhealthy($e->getMessage());
            }
        }

        return HealthResult::healthy((int) round((hrtime(true) - $startedAt) / 1_000_000));
    }

    /** Belgede sayı YOK ("çok fazla istek → 429"); tutucu değer. */
    public function rateLimitProfile(): RateLimitProfile
    {
        $profile = $this->connection->channelType?->rate_limit_profile;

        return is_array($profile) && $profile !== []
            ? RateLimitProfile::fromArray($profile)
            : new RateLimitProfile(requestsPerSecond: 2, burstCapacity: 4);
    }

    /**
     * ⚠️ 401 İKİ ŞEY DEMEKTİR. OAuth biçimli gövde (`error`) anahtarın
     * geçersiz olduğunu, uygulama biçimli gövde (`errorMessage`) API
     * kaydında o İZNİN olmadığını söyler. İkincisi kimlik hatası sayılsaydı
     * devre kesici SÜRESİZ açılır ve tek eksik izin bütün stok akışını
     * durdururdu.
     */
    public function classifyError(Throwable $e): ErrorClass
    {
        if ($e instanceof ConnectionException || ! $e instanceof RequestException) {
            return ErrorClass::NETWORK;
        }

        $status = $e->response->status();

        return match (true) {
            self::isPermissionDenied($e->response) => ErrorClass::VALIDATION,
            $status === 401 => ErrorClass::AUTHENTICATION,
            $status === 429 => ErrorClass::RATE_LIMITED,
            $status === 404 => ErrorClass::NOT_FOUND,
            $status >= 500 => ErrorClass::SERVER_ERROR,
            $status >= 400 => ErrorClass::VALIDATION,
            default => ErrorClass::SERVER_ERROR,
        };
    }

    /**
     * `X-Ideashop-Hmac-Sha256` = base64(hmac_sha256(ham gövde, client_secret)).
     *
     * Webhook AKIŞI kullanılmıyor (yalnız değişen alanlar gelir, olay
     * kimliği yok, yalnız 5xx'te 3 deneme); yine de gelen istek imzasız
     * kabul edilmez. Sır yoksa REDDEDİLİR.
     *
     * @param  array<string, mixed>  $headers
     */
    public function verifyWebhookSignature(string $raw, array $headers): bool
    {
        $received = null;

        foreach ($headers as $name => $value) {
            if (strcasecmp((string) $name, 'X-Ideashop-Hmac-Sha256') === 0) {
                $received = is_array($value) ? ($value[0] ?? null) : $value;
            }
        }

        $secret = $this->secrets()[self::CLIENT_SECRET_SECRET] ?? null;

        return is_string($received) && $received !== '' && is_string($secret) && $secret !== ''
            && hash_equals(base64_encode(hash_hmac('sha256', $raw, $secret, true)), $received);
    }

    public function extractEventId(array $headers): ?string
    {
        return null;
    }

    public function extractEventType(array $headers): string
    {
        return 'unknown';
    }

    // ------------------------------------------------------------ token

    /** ⚠️ Yenileme anahtarı TEK KULLANIMLIKTIR: yanıttaki yenisi yazılır. */
    public function refreshCredentials(): RefreshedCredentials
    {
        $secrets = $this->secrets();
        $clientId = (string) ($secrets[self::CLIENT_ID_SECRET] ?? '');
        $clientSecret = (string) ($secrets[self::CLIENT_SECRET_SECRET] ?? '');
        $refreshToken = (string) ($secrets['refresh_token'] ?? '');

        if ($clientId === '' || $clientSecret === '' || $refreshToken === '') {
            throw new RuntimeException('IdeaSoft yenileme bilgileri (client_id / client_secret / refresh_token) kasada yok; mağazayı yeniden yetkilendir.');
        }

        $response = $this->client->post(
            IdeasoftAuth::baseUrl($this->connection).IdeasoftAuth::TOKEN_PATH,
            IdeasoftAuth::refreshRequest($clientId, $clientSecret, $refreshToken),
            headers: ['Authorization' => ''],
            asForm: true,
        );

        $response->throw();

        $fresh = IdeasoftAuth::credentialsFrom((array) $response->json(), $clientId, $clientSecret);

        return new RefreshedCredentials(
            secrets: [...$secrets, ...$fresh['secrets']],
            expiresAt: $fresh['expires_at'],
            refreshExpiresAt: $fresh['refresh_expires_at'],
        );
    }

    /** 24 saatlik anahtar; 3 saatlik pay taramaya (15 dk) on iki deneme verir. */
    public function refreshLeadSeconds(): int
    {
        return 10800;
    }

    public function tokenEndpointFragment(): ?string
    {
        return IdeasoftAuth::TOKEN_PATH;
    }

    // ------------------------------------------------------------ içe aktarma

    /**
     * `GET /admin-api/products` — imleç son `id` (`sinceId`): sayfa numarası
     * olsaydı tur sürerken silinen ürün bir sonrakini atlatırdı.
     */
    public function fetchProductPage(?string $cursor = null): RemoteProductPage
    {
        $rows = $this->rows($this->get('products', array_filter([
            'limit' => self::PAGE_SIZE,
            'sort' => 'id',
            'sinceId' => $cursor !== null && ctype_digit($cursor) ? (int) $cursor : null,
        ], static fn (mixed $v): bool => $v !== null)));

        $products = [];
        $lastId = 0;

        foreach ($rows as $row) {
            $lastId = max($lastId, (int) ($row['id'] ?? 0));

            if ((int) ($row['id'] ?? 0) > 0 && (int) ($row['hasOption'] ?? 0) !== 1) {
                $products[] = $this->toRemoteProduct($row);
            }
        }

        $hasMore = count($rows) >= self::PAGE_SIZE && $lastId > (int) $cursor;

        return new RemoteProductPage(
            products: $products,
            nextCursor: $hasMore ? (string) $lastId : null,
            hasMore: $hasMore,
        );
    }

    public function maxImportPages(): int
    {
        return 500;
    }

    /** @param array<string, mixed> $row */
    private function toRemoteProduct(array $row): RemoteProduct
    {
        $images = [];

        foreach ((array) ($row['images'] ?? []) as $image) {
            $url = is_array($image) ? trim((string) ($image['originalUrl'] ?? '')) : '';

            // Adres protokolsüz (`//cdn…`) gelebilir.
            $url = str_starts_with($url, '//') ? 'https:'.$url : $url;

            if (str_starts_with($url, 'https://')) {
                $images[] = $url;
            }
        }

        $sku = trim((string) ($row['sku'] ?? ''));
        $barcode = trim((string) ($row['barcode'] ?? ''));
        $brand = trim((string) ($row['brand']['name'] ?? ''));
        $description = trim((string) ($row['detail']['details'] ?? $row['shortDetails'] ?? ''));
        $parentId = (int) ($row['parent']['id'] ?? 0);

        return new RemoteProduct(
            externalId: (string) (int) $row['id'],
            sku: $sku !== '' ? $sku : null,
            // `fullName` varyantta "ana ürün + varyant adı"dır.
            title: trim((string) ($row['fullName'] ?? '')) ?: trim((string) ($row['name'] ?? '')),
            price: self::money(self::gross($row)),
            quantity: self::stock($row),
            description: $description !== '' ? $description : null,
            brand: $brand !== '' ? $brand : null,
            barcode: $barcode !== '' ? $barcode : null,
            status: (int) ($row['status'] ?? 0) === 1 ? 'active' : 'inactive',
            images: $images,
            raw: array_intersect_key($row, array_flip(['id', 'sku', 'price1', 'discount', 'discountType', 'tax', 'taxIncluded', 'status'])),
            listingIdentity: array_filter([
                'external_id' => (string) (int) $row['id'],
                'external_parent_id' => $parentId > 0 ? (string) $parentId : null,
            ], static fn (mixed $v): bool => $v !== null),
            currency: self::currencyCode($row['currency']['abbr'] ?? null) ?? $this->channelCurrency(),
        );
    }

    // ---------------------------------------------------------------- stok

    /** MUTLAK stok — ürün başına `PUT`, gövdede yalnız `id` + `stockAmount`. */
    public function pushInventory(InventoryPushBatch $batch): AdapterResult
    {
        $pushed = 0;

        foreach ($batch->toArray() as $item) {
            $failure = $this->writeProduct((string) $item['external_id'], ['stockAmount' => (int) $item['quantity']]);

            if ($failure !== null) {
                return $failure;
            }

            $pushed++;
        }

        return AdapterResult::success(['pushed' => $pushed]);
    }

    /** Toplu stok ucu YOK — iş başına tek ürün. */
    public function maxInventoryBatchSize(): int
    {
        return 1;
    }

    /** @param list<Listing> $listings */
    public function fetchInventory(array $listings): RemoteInventorySnapshot
    {
        return new RemoteInventorySnapshot(
            array_map(static fn (array $row): int => self::stock($row), $this->remoteProducts($listings)),
            new DateTimeImmutable,
        );
    }

    // --------------------------------------------------------------- fiyat

    /**
     * MUTLAK fiyat — önce ürün okunur, sonra `price1` yazılır.
     *
     * Okuma ZORUNLU: fiyat KDV dahil mi, oranı ve para birimi üründedir ve
     * IdeaSoft panelinden değişebilir. 34Pazar fiyatı KDV dahildir; net
     * yazılması gereken ürüne brüt yazılsaydı müşteri KDV'yi iki kez öderdi.
     *
     * ⚠️ İNDİRİM SIFIRLANIR. `discountType` değerlerinin hangisinin yüzde,
     * hangisinin tutar olduğu belgede yok (DOĞRULANMADI); üstü çizili fiyat
     * bu yüzden gönderilemez. Eski indirim bırakılsaydı vitrindeki fiyat
     * gönderdiğimizden düşük kalırdı.
     */
    public function pushPrices(PricePushBatch $batch): AdapterResult
    {
        $pushed = 0;

        foreach ($batch->items as $item) {
            $id = (string) $item['external_id'];
            $product = $this->get("products/{$id}")->json();

            if (! is_array($product) || (int) ($product['id'] ?? 0) !== (int) $id) {
                return AdapterResult::failure(ErrorClass::NOT_FOUND, 'Ürün IdeaSoft\'ta okunamadı; fiyat yazılmadı.');
            }

            $currency = self::currencyCode($product['currency']['abbr'] ?? null);

            if ($currency !== null && $currency !== $this->channelCurrency()) {
                return AdapterResult::failure(
                    ErrorClass::VALIDATION,
                    "IdeaSoft'taki ürün {$currency} fiyatlı; 34Pazar fiyatı {$this->channelCurrency()}. Kanal fiyatı gir ya da para birimini eşitle.",
                );
            }

            $failure = $this->writeProduct($id, [
                'price1' => self::net((float) $item['price'], $product),
                'discount' => 0,
            ]);

            if ($failure !== null) {
                return $failure;
            }

            $pushed++;
        }

        return AdapterResult::success(['pushed' => $pushed]);
    }

    public function maxPriceBatchSize(): int
    {
        return 1;
    }

    /**
     * Liste fiyatı (KDV dahil). İndirim DÜŞÜLMEZ: türü belgesiz olduğu için
     * indirimli fiyat hesaplanamaz ve tahmin sahte çakışma üretirdi.
     *
     * @param  list<Listing>  $listings
     */
    public function fetchPrices(array $listings): RemotePriceSnapshot
    {
        return new RemotePriceSnapshot(
            array_map(static fn (array $row): string => self::money(self::gross($row)), $this->remoteProducts($listings)),
            new DateTimeImmutable,
        );
    }

    /**
     * `PUT /admin-api/products/{id}` — yalnız verilen alanlar (sınıf notu).
     *
     * @param  array<string, mixed>  $fields
     */
    private function writeProduct(string $id, array $fields): ?AdapterResult
    {
        if (! ctype_digit($id)) {
            return AdapterResult::failure(ErrorClass::VALIDATION, 'IdeaSoft ürün kimliği geçersiz.');
        }

        $response = $this->send('PUT', "products/{$id}", ['id' => (int) $id, ...$fields]);
        $product = $response->json();

        // `sku` alanı yanıtta VAR ama boşsa gönderilmeyen alanlar silinmiştir.
        if (is_array($product) && array_key_exists('sku', $product) && trim((string) $product['sku']) === ''
            && $this->hadSku($id)) {
            return AdapterResult::failure(
                ErrorClass::VALIDATION,
                'IdeaSoft güncelleme sonrası ürünün stok kodunu boş döndürdü. Ürünü IdeaSoft panelinde kontrol et; gönderim durduruldu.',
            );
        }

        return null;
    }

    /** Listing'in varyantı SKU taşıyor mu? SKU'suz ürün meşrudur. */
    private function hadSku(string $externalId): bool
    {
        return TenantContext::runAsSystem(fn (): bool => Listing::query()
            ->where('channel_connection_id', $this->connection->id)
            ->where('external_id', $externalId)
            ->whereHas('variant', static fn ($q) => $q->whereNotNull('sku')->where('sku', '!=', ''))
            ->exists());
    }

    /**
     * Uzak ürünler `ids` ile. Kimliksiz listing sorulmaz; hiç yoksa çağrı
     * yok (süzgeçsiz sorgu bütün kataloğu getirirdi).
     *
     * @param  list<Listing>  $listings
     * @return array<string, array<string, mixed>>
     */
    private function remoteProducts(array $listings): array
    {
        $ids = array_values(array_unique(array_filter(array_map(
            static fn (Listing $l): string => (string) $l->external_id,
            $listings,
        ), ctype_digit(...))));

        $products = [];

        foreach (array_chunk($ids, self::PAGE_SIZE) as $chunk) {
            foreach ($this->rows($this->get('products', ['ids' => implode(',', $chunk), 'limit' => self::PAGE_SIZE])) as $row) {
                $id = (string) (int) ($row['id'] ?? 0);

                // Süzgeç yok sayılırsa başka ürünün stoğu karışmasın.
                if (in_array($id, $chunk, true)) {
                    $products[$id] = $row;
                }
            }
        }

        return $products;
    }

    // ------------------------------------------------------------- siparişler

    /**
     * Yoklama — `startUpdatedAt`.
     *
     * ⚠️ SÜZGEÇ YALNIZ GÜN ALIR (`yyyy-mm-dd`), saat almaz. Pencere Türkiye
     * gününün başına iner; gün içinde aynı siparişler yeniden gelir ve olay
     * kimliğiyle elenir. Bir saatlik pay gece yarısı sınırı içindir.
     * Sıralama `id`'dir: `updatedAt`'e göre sıralansaydı tur sürerken
     * güncellenen sipariş sayfaları kaydırırdı.
     */
    public function fetchOrders(CarbonInterface $since, ?string $cursor = null): OrderPage
    {
        $page = $cursor === null ? 1 : max(1, (int) $cursor);

        $orders = $this->rows($this->get('orders', [
            'startUpdatedAt' => $since->copy()->subHour()->setTimezone(self::CHANNEL_TIMEZONE)->format('Y-m-d'),
            'limit' => self::PAGE_SIZE,
            'page' => $page,
            'sort' => 'id',
        ]));

        $records = [];

        foreach ($orders as $order) {
            $record = $this->recordFor($order);

            if ($record !== null) {
                $records[] = $record;
            }
        }

        $hasMore = count($orders) >= self::PAGE_SIZE;

        return new OrderPage(
            orders: $records,
            nextCursor: $hasMore ? (string) ($page + 1) : null,
            hasMore: $hasMore,
        );
    }

    /**
     * Siparişin o anki hâli → en fazla bir kayıt.
     *
     * - Silinmiş sipariş hiçbir şey üretmez.
     * - Bağlantıdan ÖNCE verilmiş ve bizde olmayan sipariş ALINMAZ: satışı
     *   içe aktarılan açılış stoğuna zaten yansımıştır. Gün bazlı pencere
     *   eski siparişi de getirir (bugün kargolanan dünkü sipariş) ve
     *   alınsaydı stok ikinci kez düşerdi.
     * - Ödemesi başarısız ya da henüz işlemdeki ONAYSIZ sipariş alınmaz:
     *   yarım kalan kart ödemesi stok düşürmemeli. Ödeme sonradan geçerse
     *   `updatedAt` değişir ve sipariş o zaman alınır.
     * - İptal (ve alındıktan sonra başarısız olan ödeme): yalnız sipariş
     *   daha önce alındıysa. Alınmadıysa net etki sıfırdır.
     * - Alınmış siparişin sonraki durumu `updated`'dır; stok hareketi
     *   üretmez. `refunded` da buradadır: para iadesi malın döndüğünü
     *   SÖYLEMEZ, stok satıcının kararıyla eklenir.
     *
     * @param  array<string, mixed>  $order
     * @return array<string, mixed>|null
     */
    private function recordFor(array $order): ?array
    {
        $id = (int) ($order['id'] ?? 0);
        $status = (string) ($order['status'] ?? '');
        $payment = (string) ($order['paymentStatus'] ?? '');

        if ($id <= 0 || $status === 'deleted') {
            return null;
        }

        $known = $this->alreadyIngested("{$id}:created");

        if ($status === 'cancelled' || $payment === 'failed') {
            return $known ? ['_kind' => 'cancelled', ...self::withoutPersonalData($order)] : null;
        }

        if ($known) {
            return ['_kind' => 'updated', ...self::withoutPersonalData($order)];
        }

        // İlk kez iade edilmiş hâlde görülen sipariş de net sıfır sayılır.
        if ($status === 'refunded' || ($payment === 'in_transaction' && in_array($status, ['', 'waiting_for_approval'], true))) {
            return null;
        }

        $placedAt = self::channelDate($order['createdAt'] ?? null);
        $connectedAt = $this->connection->connected_at;

        if ($placedAt !== null && $connectedAt !== null && $placedAt < $connectedAt->toDateTimeImmutable()) {
            return null;
        }

        return ['_kind' => 'created', ...self::withoutPersonalData($order)];
    }

    /**
     * `{id}:created` · `{id}:cancelled` · `{id}:updated:{durum}`.
     *
     * @param  array<string, mixed>  $order
     */
    public function pollingEventIdFor(array $order): ?string
    {
        $id = (int) ($order['id'] ?? 0);

        if ($id <= 0) {
            return null;
        }

        return match ($order['_kind'] ?? null) {
            'created' => "{$id}:created",
            'cancelled' => "{$id}:cancelled",
            'updated' => "{$id}:updated:".($order['status'] ?? ''),
            default => null,
        };
    }

    public function parseOrderEvent(InboxMessage $message): ?NormalizedOrderEvent
    {
        /** @var array<string, mixed> $payload */
        $payload = is_array($message->payload) ? $message->payload : [];
        $eventId = $this->pollingEventIdFor($payload);

        if ($eventId === null) {
            return null;
        }

        $id = (string) (int) $payload['id'];
        $kind = (string) $payload['_kind'];
        $status = (string) ($payload['status'] ?? '');
        $financial = match ($payload['paymentStatus'] ?? null) {
            'success' => $status === 'refunded' ? 'refunded' : 'paid',
            'failed' => 'failed',
            'in_transaction' => 'pending',
            default => null,
        };
        $ref = $message->external_event_id ?? $eventId;
        $updatedAt = self::channelDate($payload['updatedAt'] ?? null);

        if ($kind === 'updated') {
            return new NormalizedOrderEvent(
                type: 'updated',
                externalOrderId: $id,
                externalRef: $ref,
                payload: array_filter(['status' => $status, 'financial_status' => $financial], static fn (mixed $v): bool => $v !== null && $v !== ''),
                occurredAt: $updatedAt,
            );
        }

        $lines = [];

        foreach ((array) ($payload['orderItems'] ?? []) as $line) {
            if (! is_array($line)) {
                continue;
            }

            $quantity = (int) round((float) ($line['productQuantity'] ?? 0));
            // ⚠️ `productPrice` KDV dahil mi belgesiz (DOĞRULANMADI).
            $unit = (float) ($line['productPrice'] ?? 0);

            $lines[] = array_filter([
                'external_line_id' => isset($line['id']) ? (string) (int) $line['id'] : null,
                'sku' => trim((string) ($line['productSku'] ?? '')),
                'external_variant_id' => isset($line['product']['id']) ? (string) (int) $line['product']['id'] : null,
                'title' => (string) ($line['productName'] ?? ''),
                'quantity' => $quantity,
                'unit_price' => self::money($unit),
                'line_total' => self::money($unit * $quantity),
            ], static fn (mixed $v): bool => $v !== null);
        }

        if ($kind === 'cancelled') {
            return new NormalizedOrderEvent(
                type: 'cancelled',
                externalOrderId: $id,
                externalRef: $ref,
                payload: ['status' => 'cancelled', 'lines' => $lines],
                occurredAt: $updatedAt,
            );
        }

        $placedAt = self::channelDate($payload['createdAt'] ?? null);

        return new NormalizedOrderEvent(
            type: 'created',
            externalOrderId: $id,
            externalRef: $ref,
            payload: [
                'type' => 'created',
                'external_number' => (string) ($payload['transactionId'] ?? '') ?: $id,
                'status' => $status !== '' ? $status : 'waiting_for_approval',
                'financial_status' => $financial,
                'currency' => self::currencyCode($payload['currency'] ?? null) ?? $this->channelCurrency(),
                // `amount` KDV hariç toplamdır (şema açıklaması).
                'subtotal' => self::money((float) ($payload['amount'] ?? 0) + (float) ($payload['taxAmount'] ?? 0)),
                'shipping_total' => self::money($payload['shippingAmount'] ?? 0),
                'grand_total' => self::money($payload['finalAmount'] ?? $payload['generalAmount'] ?? 0),
                'lines' => $lines,
                'customer_ref' => [],
            ],
            occurredAt: $placedAt,
            placedAt: $placedAt,
        );
    }

    /** Onay adımı yok — satıcının IdeaSoft'taki onayına dokunulmaz. */
    public function acknowledgeOrder(Order $order): AdapterResult
    {
        return AdapterResult::success(['acknowledged' => true]);
    }

    // -------------------------------------------------------------- kargo

    /**
     * Takip kodu + durum tek `PUT` ile (`shippingTrackingCode`, `fulfilled`).
     *
     * ÖNCE OKUNUR: kod zaten yazılıysa istek atılmaz (müşteri ikinci kez
     * bilgilendirilmesin), iptal/iade edilmiş sipariş yeniden açılmaz,
     * teslim edilmiş siparişin durumu geri çekilmez.
     *
     * Kargo FİRMASI yazılmaz: siparişteki firma alanları salt okunurdur.
     */
    public function pushFulfillment(Fulfillment $fulfillment): AdapterResult
    {
        $orderId = (string) $fulfillment->order?->external_id;
        $tracking = trim((string) $fulfillment->tracking_number);

        if (! ctype_digit($orderId)) {
            return AdapterResult::failure(ErrorClass::VALIDATION, 'Kargo bildirimi için siparişin kanal kimliği yok.');
        }

        if ($tracking === '') {
            return AdapterResult::failure(ErrorClass::VALIDATION, 'IdeaSoft için takip numarası boş olamaz.');
        }

        try {
            $order = $this->get("orders/{$orderId}")->json();

            if (! is_array($order) || (int) ($order['id'] ?? 0) !== (int) $orderId) {
                return AdapterResult::failure(ErrorClass::NOT_FOUND, 'Sipariş IdeaSoft\'ta bulunamadı.');
            }

            $status = (string) ($order['status'] ?? '');

            if (in_array($status, ['cancelled', 'refunded', 'deleted'], true)) {
                return AdapterResult::failure(ErrorClass::VALIDATION, 'Sipariş IdeaSoft\'ta iptal, iade ya da silinmiş durumda; kargo bildirilmedi.');
            }

            $written = self::trackingKey((string) ($order['shippingTrackingCode'] ?? '')) === self::trackingKey($tracking);
            $shipped = in_array($status, ['fulfilled', 'delivered'], true);

            if ($written && $shipped) {
                return AdapterResult::success(['already_shipped' => true]);
            }

            $this->send('PUT', "orders/{$orderId}", array_filter([
                'id' => (int) $orderId,
                'shippingTrackingCode' => $tracking,
                'status' => $shipped ? null : 'fulfilled',
            ], static fn (mixed $v): bool => $v !== null));
        } catch (RequestException $e) {
            if ($e->response->status() === 404) {
                return AdapterResult::failure(ErrorClass::NOT_FOUND, 'Sipariş IdeaSoft\'ta bulunamadı.');
            }

            if (! self::isPermissionDenied($e->response)) {
                throw $e;
            }

            return AdapterResult::failure(
                ErrorClass::VALIDATION,
                'IdeaSoft API kaydının sipariş güncelleme izni yok. IdeaSoft panelinde izni verin veya takip numarasını IdeaSoft panelinden girin.',
            );
        }

        return AdapterResult::success(['tracking_written' => true]);
    }

    /** @return array<string, string> */
    public function fetchCarriers(): array
    {
        $carriers = [];

        foreach ($this->rows($this->get('shipping_companies', ['status' => 'active', 'limit' => self::PAGE_SIZE])) as $company) {
            if (isset($company['id'], $company['name'])) {
                $carriers[(string) $company['id']] = (string) $company['name'];
            }
        }

        return $carriers;
    }

    // ------------------------------------------------------------------- iç

    /** @param array<string, mixed> $query */
    private function get(string $resource, array $query = []): Response
    {
        return $this->send('GET', $resource, query: $query);
    }

    /**
     * Anahtar yoksa istek ATILMAZ: kimliksiz giden istek 401 alır ve satıcı
     * "anahtarın yanlış" görürdü — oysa mağaza hiç yetkilendirilmemiştir.
     *
     * @param  array<string, mixed>|null  $body
     * @param  array<string, mixed>  $query
     */
    private function send(string $method, string $resource, ?array $body = null, array $query = []): Response
    {
        if ((string) ($this->secrets()['access_token'] ?? '') === '') {
            throw new RuntimeException('IdeaSoft erişim anahtarı yok; mağazayı yetkilendir.');
        }

        $response = $this->client->request(
            $method,
            IdeasoftAuth::baseUrl($this->connection).'/admin-api/'.$resource,
            body: $body,
            query: $query,
        );

        $response->throw();

        // 3xx `throw()` ile yükselmez ve yönlendirme izlenmez: alan adı
        // değişmiş mağazada yazma "başarılı" görünürdü.
        if (! $response->successful()) {
            throw new RequestException($response);
        }

        return $response;
    }

    /**
     * Liste gövdesi. Dizi değilse İSTİSNA: boş liste sanılsaydı ürünler
     * "kanalda yok", siparişler "yok" görünürdü.
     *
     * @return list<array<string, mixed>>
     */
    private function rows(Response $response): array
    {
        $body = $response->json();

        if (! is_array($body) || ! array_is_list($body)) {
            throw new RuntimeException('IdeaSoft beklenen listeyi döndürmedi.');
        }

        return array_values(array_filter($body, 'is_array'));
    }

    /** 403 ya da uygulama biçimli 401 (sınıflandırma notu). */
    private static function isPermissionDenied(Response $response): bool
    {
        $body = $response->json();

        return $response->status() === 403
            || ($response->status() === 401 && is_array($body) && isset($body['errorMessage']) && ! isset($body['error']));
    }

    private function alreadyIngested(string $eventId): bool
    {
        return TenantContext::runAsSystem(fn (): bool => InboxMessage::query()
            ->where('channel_connection_id', $this->connection->id)
            ->where('external_event_id', $eventId)
            ->exists());
    }

    /**
     * Inbox'a yalnız gereken alanlar yazılır — ad, adres, telefon, IP girmez.
     *
     * @param  array<string, mixed>  $order
     * @return array<string, mixed>
     */
    private static function withoutPersonalData(array $order): array
    {
        $kept = array_intersect_key($order, array_flip([
            'id', 'transactionId', 'status', 'paymentStatus', 'currency', 'amount', 'taxAmount',
            'generalAmount', 'finalAmount', 'shippingAmount', 'createdAt', 'updatedAt',
        ]));

        $kept['orderItems'] = [];

        foreach ((array) ($order['orderItems'] ?? []) as $line) {
            if (is_array($line)) {
                $kept['orderItems'][] = [
                    ...array_intersect_key($line, array_flip([
                        'id', 'productName', 'productSku', 'productPrice', 'productCurrency', 'productQuantity', 'productTax',
                    ])),
                    'product' => isset($line['product']['id']) ? ['id' => $line['product']['id']] : null,
                ];
            }
        }

        return $kept;
    }

    /** Kesirli stok AŞAĞI yuvarlanır: 2,5 metre 3 adet satılamaz. @param array<string, mixed> $row */
    private static function stock(array $row): int
    {
        return (int) floor((float) ($row['stockAmount'] ?? 0));
    }

    /** `price1` → KDV dahil. @param array<string, mixed> $row */
    private static function gross(array $row): float
    {
        $price = (float) ($row['price1'] ?? 0);

        return (int) ($row['taxIncluded'] ?? 1) === 1 ? $price : $price * (1 + (float) ($row['tax'] ?? 0) / 100);
    }

    /** KDV dahil fiyat → ürünün kendi biçimi. @param array<string, mixed> $row */
    private static function net(float $gross, array $row): float
    {
        return (int) ($row['taxIncluded'] ?? 1) === 1 ? round($gross, 2) : round($gross / (1 + (float) ($row['tax'] ?? 0) / 100), 4);
    }

    private static function money(mixed $value): string
    {
        return number_format(round((float) $value, 2), 2, '.', '');
    }

    /** IdeaSoft Türk lirasını `TL` yazar; ISO karşılığı `TRY`. */
    private static function currencyCode(mixed $raw): ?string
    {
        $code = is_string($raw) ? strtoupper(trim($raw)) : '';

        return match ($code) {
            '' => null,
            'TL', 'YTL' => 'TRY',
            default => $code,
        };
    }

    private static function trackingKey(string $tracking): string
    {
        return mb_strtoupper((string) preg_replace('/\s+/u', '', $tracking));
    }

    /** Ofsetsiz tarih Türkiye saati sayılır. */
    private static function channelDate(mixed $raw): ?DateTimeImmutable
    {
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        try {
            return new DateTimeImmutable(trim($raw), new DateTimeZone(self::CHANNEL_TIMEZONE));
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array<string, mixed> */
    private function secrets(): array
    {
        try {
            return TenantContext::runAsSystem(fn (): array => app(CredentialVault::class)->read($this->connection));
        } catch (Throwable) {
            return [];
        }
    }
}
