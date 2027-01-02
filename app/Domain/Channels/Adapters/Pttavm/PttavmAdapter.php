<?php

declare(strict_types=1);

namespace App\Domain\Channels\Adapters\Pttavm;

use App\Domain\Channels\Contracts\AdapterResult;
use App\Domain\Channels\Contracts\ChannelAdapter;
use App\Domain\Channels\Contracts\DeclaresChannelCurrency;
use App\Domain\Channels\Contracts\DeclaresRequestQuota;
use App\Domain\Channels\Contracts\HealthResult;
use App\Domain\Channels\Contracts\RateLimitProfile;
use App\Domain\Channels\Contracts\SupportsBatchStatus;
use App\Domain\Channels\Contracts\SupportsCatalogImport;
use App\Domain\Channels\Contracts\SupportsInventory;
use App\Domain\Channels\Contracts\SupportsPricing;
use App\Domain\Channels\Models\ChannelConnection;
use App\Domain\Channels\Support\ChannelHttpClient;
use App\Domain\Channels\Support\CredentialVault;
use App\Domain\Sync\Enums\ErrorClass;
use App\Domain\Sync\Enums\SyncDomain;
use App\Domain\Sync\Models\Listing;
use App\Domain\Sync\Models\SyncOperation;
use App\Domain\Sync\Support\BatchItemFailure;
use App\Domain\Sync\Support\BatchStatus;
use App\Domain\Sync\Support\InventoryPushBatch;
use App\Domain\Sync\Support\PricePushBatch;
use App\Domain\Sync\Support\RemoteInventorySnapshot;
use App\Domain\Sync\Support\RemotePriceSnapshot;
use App\Domain\Sync\Support\RemoteProduct;
use App\Domain\Sync\Support\RemoteProductPage;
use App\Support\Tenancy\TenantContext;
use DateTimeImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * PttAVM (ePttAVM) adaptörü — SOAP servisi üzerinden.
 *
 * Belge ve kaynaklar: `docs/PTTAVM-API-NOTLARI.md`. Gerçek hesapla denenmedi;
 * kanal seeder'da KAPALI doğar.
 *
 * YAZILMAYANLAR (belge doğrulamadı, tahmin edilmedi):
 *  - Sipariş: uç nokta var, durum değerleri belgelenmemiş. Yanlış yorumlanan
 *    bir iptal stoğu kalıcı bozardı.
 *  - Kargo bildirimi: takip numarası bildiren bir uç bulunamadı.
 *  - Ürün yayınlama: `UpdateProductsV3`'ün yeni ürün açıp açmadığı okunabilir
 *    bir belgede yazmıyor.
 *
 * STOK VE FİYAT AYNI UÇTA, AYNI KALEMDE gider ve alanların boş bırakılınca
 * korunup korunmadığı belgelenmemiştir. Bu yüzden akış OKU-BİRLEŞTİR-YAZ'dır:
 * stok turu kanaldaki fiyatı, fiyat turu kanaldaki stoğu aynen geri gönderir.
 */
final class PttavmAdapter implements ChannelAdapter, DeclaresChannelCurrency, SupportsBatchStatus, SupportsCatalogImport, SupportsInventory, SupportsPricing
{
    use DeclaresRequestQuota;

    public const SERVICE_URL = 'https://ws.pttavm.com:93/service.svc';

    /** Kimlik (sır değil) — `settings`. */
    public const USERNAME_KEY = 'pttavm_username';

    /** Sır — kasa. */
    public const PASSWORD_SECRET = 'pttavm_password';

    /** Parti sınırı belgede yok; okuma ve yazma tek turda küçük tutulur. */
    private const MAX_ITEMS_PER_REQUEST = 50;

    /** Takip kaydının saklanma süresi belgede yok. */
    private const BATCH_RETENTION_SECONDS = 86_400;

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
        return 'TRY';
    }

    public function healthCheck(): HealthResult
    {
        $startedAt = hrtime(true);

        try {
            $seller = $this->call('KullaniciTedarikciBilgisiGetir', PttavmSoap::sellerInfo());
        } catch (Throwable $e) {
            return HealthResult::unhealthy($e->getMessage());
        }

        // Kimlik kabul edildi ama hesap bir mağazaya bağlı değilse hiçbir
        // ürün işlemi sonuç vermez; sağlıklı denseydi bağlantı açılırdı.
        if ((int) ($seller['TedarikciId'] ?? 0) <= 0) {
            return HealthResult::unhealthy('PttAVM bu kullanıcı için mağaza bilgisi dönmedi. Kullanıcı adının mağazanıza ait olduğunu kontrol edin.');
        }

        return HealthResult::healthy((int) round((hrtime(true) - $startedAt) / 1_000_000));
    }

    public function rateLimitProfile(): RateLimitProfile
    {
        $profile = $this->connection->channelType?->rate_limit_profile;

        return is_array($profile) && $profile !== []
            ? RateLimitProfile::fromArray($profile)
            : new RateLimitProfile(requestsPerSecond: 2, burstCapacity: 2, maxConcurrent: 1);
    }

    public function classifyError(Throwable $e): ErrorClass
    {
        if ($e instanceof PttavmSoapFault) {
            return $e->isAuthentication() ? ErrorClass::AUTHENTICATION : ErrorClass::SERVER_ERROR;
        }

        if ($e instanceof ConnectionException || ! $e instanceof RequestException) {
            return ErrorClass::NETWORK;
        }

        $status = $e->response->status();

        return match (true) {
            $status === 429 => ErrorClass::RATE_LIMITED,
            $status === 401, $status === 403 => ErrorClass::AUTHENTICATION,
            $status === 404 => ErrorClass::NOT_FOUND,
            $status === 408 => ErrorClass::TIMEOUT,
            $status === 409 => ErrorClass::CONFLICT,
            $status >= 500 => ErrorClass::SERVER_ERROR,
            $status >= 400 => ErrorClass::VALIDATION,
            default => ErrorClass::SERVER_ERROR,
        };
    }

    /** PttAVM webhook göndermez; `true` imzasız sipariş enjeksiyonuna kapı açardı. */
    public function verifyWebhookSignature(string $raw, array $headers): bool
    {
        return false;
    }

    public function extractEventId(array $headers): ?string
    {
        return null;
    }

    public function extractEventType(array $headers): string
    {
        return 'unknown';
    }

    // ─── Ürün içe aktarma ────────────────────────────────────────────────

    /**
     * İmleç `{sayfa}:{önceki sayfanın imzası}` biçimindedir.
     *
     * Sayfanın 0'dan mı 1'den mi başladığı ve son sayfada ne döndüğü belgede
     * yok. Servis 0 ile 1'i aynı sayabilir ya da son sayfayı tekrarlayabilir:
     * tekrar eden sayfa ürün üretmez; yalnız 0→1 geçişindeki tekrar turu
     * bitirmez. İmza olmasaydı tekrarlayan servis turu üst sınıra kadar sürerdi.
     */
    public function fetchProductPage(?string $cursor = null): RemoteProductPage
    {
        [$page, $previous] = $cursor !== null && preg_match('/^(\d+):([0-9a-f]*)$/', $cursor, $m) === 1
            ? [(int) $m[1], $m[2]]
            : [0, ''];

        $rows = PttavmSoap::rows($this->call('StokKontrolListesi', PttavmSoap::productList($page)), 'StokKontrolDetay');

        if ($rows === []) {
            // Sayfa 1'den başlıyorsa 0 boş döner; tek boş sayfa son sayılmaz.
            return $page === 0
                ? new RemoteProductPage(products: [], nextCursor: '1:', hasMore: true)
                : new RemoteProductPage(products: []);
        }

        $signature = substr(sha1(implode('|', array_map(static fn (array $row): string => self::text($row, 'Barkod'), $rows))), 0, 16);

        if ($signature === $previous) {
            return $page === 1
                ? new RemoteProductPage(products: [], nextCursor: '2:'.$signature, hasMore: true)
                : new RemoteProductPage(products: []);
        }

        $products = [];
        $passive = 0;
        $skipped = ['barkodsuz' => 0, 'varyantli' => 0];

        foreach ($rows as $row) {
            if (self::text($row, 'Barkod') === '') {
                $skipped['barkodsuz']++;
            } elseif (self::hasVariants($row)) {
                // Varyantın stok/fiyatı barkodla güncellenemiyor; içe alınsaydı
                // satıcı senkronlandığını sanır, kanaldaki stok hiç değişmezdi.
                $skipped['varyantli']++;
            } elseif (! self::isActive($row)) {
                $passive++;
            } else {
                $products[] = self::toRemoteProduct($row);
            }
        }

        if (array_sum($skipped) > 0) {
            Log::warning('pttavm.products_skipped', ['connection' => $this->connection->id, 'page' => $page] + $skipped);
        }

        return new RemoteProductPage(
            products: $products,
            nextCursor: ($page + 1).':'.$signature,
            hasMore: true,
            archived: $passive,
        );
    }

    public function maxImportPages(): int
    {
        return 500;
    }

    /** @param array<string, mixed> $row */
    private static function toRemoteProduct(array $row): RemoteProduct
    {
        $barcode = self::text($row, 'Barkod');
        $code = self::text($row, 'UrunKodu');
        $price = self::decimal($row, 'KDVli');
        $quantity = self::text($row, 'Miktar');

        $images = PttavmSoap::rows($row['ResimListesi'] ?? null, 'UrunResim');
        usort($images, static fn (array $a, array $b): int => (int) ($a['Sira'] ?? 0) <=> (int) ($b['Sira'] ?? 0));
        $urls = [
            ...array_map(static fn (array $image): string => self::text($image, 'Url'), $images),
            self::text($row, 'Resim1Url'), self::text($row, 'Resim2Url'), self::text($row, 'Resim3Url'),
        ];

        return new RemoteProduct(
            externalId: $barcode,
            sku: $code !== '' ? $code : $barcode,
            title: self::text($row, 'UrunAdi') ?: $barcode,
            price: $price !== null && $price > 0 ? self::money($price) : null,
            quantity: is_numeric($quantity) ? (int) $quantity : null,
            description: self::text($row, 'UzunAciklama') ?: (self::text($row, 'Aciklama') ?: null),
            barcode: $barcode,
            status: 'active',
            images: array_values(array_unique(array_filter($urls, static fn (string $url): bool => str_starts_with($url, 'https://')))),
            raw: $row,
            listingIdentity: array_filter([
                'external_id' => $barcode,
                'external_url' => self::text($row, 'UrunUrl') ?: null,
                'channel_metadata' => array_filter([
                    'pttavm_product_id' => self::text($row, 'UrunId') ?: null,
                    'stock_code' => $code !== '' ? $code : null,
                ]),
            ]),
            currency: 'TRY',
        );
    }

    // ─── Stok ve fiyat ───────────────────────────────────────────────────

    public function pushInventory(InventoryPushBatch $batch): AdapterResult
    {
        $changes = [];

        foreach ($batch->items as $index => $item) {
            $changes[$index] = [$item->externalId, ['Quantity' => max(0, $item->quantity)]];
        }

        return $this->pushMerged($changes, $batch->operations());
    }

    public function maxInventoryBatchSize(): int
    {
        return self::MAX_ITEMS_PER_REQUEST;
    }

    /** @param list<Listing> $listings */
    public function fetchInventory(array $listings): RemoteInventorySnapshot
    {
        $quantities = [];

        foreach ($this->remoteRows(self::barcodesOf($listings)) as $barcode => $row) {
            if (is_numeric($row['Miktar'] ?? null) && ! self::hasVariants($row)) {
                $quantities[$barcode] = (int) $row['Miktar'];
            }
        }

        return new RemoteInventorySnapshot($quantities, new DateTimeImmutable);
    }

    public function pushPrices(PricePushBatch $batch): AdapterResult
    {
        $changes = [];

        foreach ($batch->items as $index => $item) {
            $changes[$index] = [(string) $item['external_id'], ['PriceWithVAT' => (string) $item['price']]];
        }

        return $this->pushMerged($changes, $batch->operations());
    }

    public function maxPriceBatchSize(): int
    {
        return self::MAX_ITEMS_PER_REQUEST;
    }

    /** @param list<Listing> $listings */
    public function fetchPrices(array $listings): RemotePriceSnapshot
    {
        $prices = [];

        foreach ($this->remoteRows(self::barcodesOf($listings)) as $barcode => $row) {
            $price = self::decimal($row, 'KDVli');

            if ($price !== null && $price > 0 && ! self::hasVariants($row)) {
                $prices[$barcode] = self::money($price);
            }
        }

        return new RemotePriceSnapshot($prices, new DateTimeImmutable);
    }

    /**
     * Kanaldaki satırı okur, değişen alanı üstüne yazar, tamamını gönderir.
     *
     * Okuma başarısızsa istisna yükselir ve HİÇ yazılmaz: bilinmeyen fiyatla
     * yazmak ürünü 0 TL'ye düşürürdü.
     *
     * @param  array<int, array{0: string, 1: array<string, int|string>}>  $changes  Kalem sırası → [barkod, değişen alan]
     * @param  list<SyncOperation>  $operations  Kalemlerle aynı sırada
     */
    private function pushMerged(array $changes, array $operations): AdapterResult
    {
        if ($changes === []) {
            return AdapterResult::success(['pushed' => 0]);
        }

        $remote = $this->remoteRows(array_map(static fn (array $change): string => $change[0], $changes));
        $items = [];
        $errors = [];

        foreach ($changes as $index => [$barcode, $change]) {
            $merged = self::merge($barcode, $remote[$barcode] ?? null, $change);

            if (is_string($merged)) {
                $errors[$index] = $merged;
            } else {
                $items[] = $merged;
            }
        }

        $failed = [];

        foreach ($errors as $index => $message) {
            $operation = $operations[$index] ?? null;

            if ($operation === null) {
                return AdapterResult::failure(ErrorClass::VALIDATION, $message);
            }

            $failed[$operation->id] = $message;
        }

        if ($items === []) {
            return AdapterResult::partial($failed, ['pushed' => 0], ErrorClass::VALIDATION);
        }

        $data = ['pushed' => count($items), 'batch_id' => $this->sendStockPrice($items)];

        return $failed === []
            ? AdapterResult::success($data)
            : AdapterResult::partial($failed, $data, ErrorClass::VALIDATION);
    }

    /**
     * @param  array<string, mixed>|null  $row
     * @param  array<string, int|string>  $change
     * @return array<string, string|int|bool>|string Gönderilecek kalem ya da satıcıya gösterilecek engel
     */
    private static function merge(string $barcode, ?array $row, array $change): array|string
    {
        if ($row === null) {
            return "PttAVM'de {$barcode} barkodlu ürün bulunamadı.";
        }

        if (self::hasVariants($row)) {
            return "PttAVM'de {$barcode} varyantlı bir ürün. Varyantın stok ve fiyatı bu bağlantıdan güncellenemiyor.";
        }

        $rate = self::decimal($row, 'KDVOran');
        $discount = self::decimal($row, 'Iskonto') ?? 0.0;
        $price = isset($change['PriceWithVAT']) ? round((float) $change['PriceWithVAT'], 2) : self::decimal($row, 'KDVli');
        $quantity = $change['Quantity'] ?? $row['Miktar'] ?? null;

        if ($rate === null) {
            return "PttAVM {$barcode} için KDV oranı dönmedi; fiyat bozulmasın diye gönderilmedi.";
        }

        if ($price === null || $price <= 0) {
            return "PttAVM'de {$barcode} için geçerli bir fiyat yok; önce PttAVM panelinden fiyat girin.";
        }

        if (! is_numeric($quantity)) {
            return "PttAVM {$barcode} için stok bilgisi dönmedi; stok sıfırlanmasın diye gönderilmedi.";
        }

        // İskontonun fiyata nasıl uygulandığı belgede yok. Kampanyanın üstüne
        // tahminle fiyat yazmak satıcıyı yanlış fiyattan sattırırdı.
        if (isset($change['PriceWithVAT']) && $discount != 0.0) {
            return "PttAVM'de {$barcode} için iskonto tanımlı. Fiyatı buradan göndermek için önce PttAVM panelinden iskontoyu kaldırın.";
        }

        // Fiyat değişmiyorsa kanalın kendi KDV'siz değeri aynen yankılanır.
        $net = isset($change['PriceWithVAT']) ? null : self::decimal($row, 'KDVsiz');
        $net = $net !== null && $net > 0 ? $net : $price / (1 + self::rateFraction($rate));

        return [
            'Active' => self::isActive($row),
            'Barcode' => $barcode,
            'Discount' => self::plain($row, 'Iskonto', '0'),
            'IsCargoFromSupplier' => self::bool($row, 'IsCargoFromSupplier'),
            'PriceWithVAT' => self::money($price),
            'PriceWithoutVAT' => self::money($net),
            'Quantity' => max(0, (int) $quantity),
            'VATRate' => self::plain($row, 'KDVOran', '0'),
        ];
    }

    /** Oran `20` ya da `0.20` gelebilir; biçim belgede yok, ikisi de tanınır. */
    private static function rateFraction(float $rate): float
    {
        return $rate >= 1 ? $rate / 100 : max(0.0, $rate);
    }

    /** @param list<array<string, string|int|bool>> $items */
    private function sendStockPrice(array $items): string
    {
        $result = $this->call('UpdateProductsStockPrice', PttavmSoap::updateStockPrice($items)) ?? [];

        // Kabul HTTP 200 içinde reddedilebilir.
        if (! self::bool($result, 'Success')) {
            throw new PttavmSoapFault('PttAVM stok/fiyat isteğini reddetti: '.(self::text($result, 'Message') ?: 'sebep belirtilmedi').'.', 'Rejected');
        }

        $trackingId = self::text($result, 'TrackingId');

        if ($trackingId === '') {
            throw new PttavmSoapFault('PttAVM işlem takip numarası (TrackingId) dönmedi.', PttavmSoapFault::UNREADABLE);
        }

        return $trackingId;
    }

    // ─── Toplu iş sonucu ─────────────────────────────────────────────────

    public function batchIdFrom(AdapterResult $result): ?string
    {
        $id = $result->data['batch_id'] ?? null;

        return is_string($id) && $id !== '' ? $id : null;
    }

    public function batchRetentionSeconds(SyncDomain $domain): int
    {
        return self::BATCH_RETENTION_SECONDS;
    }

    /**
     * Karar `Status` METNİNE değil sayaçlara ve sebeplere dayanır: durum
     * metinlerinin değerleri belgede yok ve tahmin edilseydi tanınmayan bir
     * metin başarı sayılabilirdi.
     */
    public function fetchBatchStatus(string $batchId, SyncDomain $domain): BatchStatus
    {
        $result = $this->call('GetProductsTrackingResult', PttavmSoap::trackingResult($batchId));

        if ($result === null) {
            return BatchStatus::expired();
        }

        $sub = is_array($result['ProductsSubTrackingResult'] ?? null) ? $result['ProductsSubTrackingResult'] : [];
        $total = (int) ($sub['CountOfTotalProducts'] ?? 0);
        $completed = (int) ($sub['CountOfCompletedProducts'] ?? 0);
        $cancelled = (int) ($sub['CountOfCancelledProducts'] ?? 0);

        if ($total <= 0 || $completed + $cancelled < $total) {
            return BatchStatus::pending();
        }

        $failed = [];
        $clean = [];

        foreach (PttavmSoap::rows($sub['ProductBasedInfos'] ?? null, 'ProductBasedInfo') as $row) {
            $barcode = self::text($row, 'Barcode');
            $reasons = PttavmSoap::strings($row['FailureReasons'] ?? null);

            if ($barcode === '') {
                continue;
            }

            if ($reasons !== []) {
                $failed[$barcode] = new BatchItemFailure('PttAVM: '.mb_substr(implode(' · ', $reasons), 0, 900));
            } else {
                $clean[] = $barcode;
            }
        }

        // İptal edilenlerin hepsi sebebiyle listelenmediyse hangisinin iptal
        // olduğu bilinmez; "başarılı" denmez, sonucu mutabakat ortaya çıkarır.
        $certain = count($failed) >= $cancelled;

        return BatchStatus::completed(
            failed: $failed,
            succeeded: $certain ? $clean : [],
            unlistedSucceeded: $certain && $cancelled === 0,
        );
    }

    // ─── Yardımcılar ─────────────────────────────────────────────────────

    /**
     * Barkod → kanaldaki satır. Yalnız BİREBİR eşleşen barkod döner.
     *
     * @param  list<string>  $barcodes
     * @return array<string, array<string, mixed>>
     */
    private function remoteRows(array $barcodes): array
    {
        $wanted = array_values(array_unique(array_filter(array_map('trim', $barcodes), static fn (string $b): bool => $b !== '')));
        $found = [];

        foreach (array_chunk($wanted, self::MAX_ITEMS_PER_REQUEST) as $chunk) {
            foreach (PttavmSoap::rows($this->call('BarkodKontrolBulk', PttavmSoap::barcodeCheck($chunk)), 'StokKontrolDetay') as $row) {
                $barcode = self::text($row, 'Barkod');

                if (in_array($barcode, $chunk, true)) {
                    $found[$barcode] = $row;
                }
            }
        }

        return $found;
    }

    /**
     * @param  list<Listing>  $listings
     * @return list<string>
     */
    private static function barcodesOf(array $listings): array
    {
        return array_values(array_map(static fn (Listing $listing): string => (string) $listing->external_id, $listings));
    }

    /** @return array<string, mixed>|null */
    private function call(string $operation, string $body): ?array
    {
        $settings = (array) ($this->connection->settings ?? []);
        $username = trim((string) ($settings[self::USERNAME_KEY] ?? ''));
        $password = $this->readSecrets()[self::PASSWORD_SECRET] ?? null;

        // Kimliksiz istek atılsaydı kanal 401 döner ve satıcı şifresinin
        // yanlış olduğunu sanırdı; oysa hiç gönderilmemiştir.
        if ($username === '' || ! is_string($password) || $password === '') {
            throw new RuntimeException('PttAVM kullanıcı adı ya da şifresi eksik. Kanalı yeniden bağlayın.');
        }

        $response = $this->client->postRaw(
            self::SERVICE_URL,
            PttavmSoap::envelope($body, $username, $password, new DateTimeImmutable),
            'text/xml; charset=utf-8',
            ['SOAPAction' => PttavmSoap::action($operation), 'Accept' => 'text/xml'],
        );

        // Önce gövde: WCF Fault'u HTTP 500 ile gelir ve sebebi yalnız gövdededir.
        try {
            $result = PttavmSoap::result($response->body(), $operation);
        } catch (PttavmSoapFault $fault) {
            if ($fault->faultCode === PttavmSoapFault::UNREADABLE) {
                $response->throw();
            }

            throw $fault;
        }

        $response->throw();

        return $result;
    }

    /** @return array<string, mixed> */
    private function readSecrets(): array
    {
        return TenantContext::runAsSystem(fn (): array => app(CredentialVault::class)->read($this->connection));
    }

    /** @param array<string, mixed> $row */
    private static function hasVariants(array $row): bool
    {
        return PttavmSoap::rows($row['VariantListesi'] ?? null, 'Variants') !== [];
    }

    /** @param array<string, mixed> $row */
    private static function isActive(array $row): bool
    {
        return self::bool($row, 'Aktif');
    }

    /** @param array<string, mixed> $row */
    private static function bool(array $row, string $key): bool
    {
        return in_array(strtolower(self::text($row, $key)), ['true', '1'], true);
    }

    /** @param array<string, mixed> $row */
    private static function text(array $row, string $key): string
    {
        $value = $row[$key] ?? null;

        return is_string($value) ? trim($value) : '';
    }

    /** @param array<string, mixed> $row */
    private static function decimal(array $row, string $key): ?float
    {
        $value = self::text($row, $key);

        return is_numeric($value) ? (float) $value : null;
    }

    /** @param array<string, mixed> $row */
    private static function plain(array $row, string $key, string $default): string
    {
        $value = self::text($row, $key);

        return is_numeric($value) ? $value : $default;
    }

    private static function money(float $value): string
    {
        return number_format(round($value, 2), 2, '.', '');
    }
}
