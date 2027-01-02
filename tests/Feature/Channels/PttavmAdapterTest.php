<?php

declare(strict_types=1);

namespace Tests\Feature\Channels;

use App\Domain\Channels\Adapters\Pttavm\PttavmAdapter;
use App\Domain\Channels\Adapters\Pttavm\PttavmSoapFault;
use App\Domain\Channels\Contracts\SupportsCatalog;
use App\Domain\Channels\Contracts\SupportsFulfillment;
use App\Domain\Channels\Contracts\SupportsOrders;
use App\Domain\Channels\Exceptions\BlockedDestinationException;
use App\Domain\Channels\Models\ChannelConnection;
use App\Domain\Channels\Models\ChannelType;
use App\Domain\Channels\Support\ChannelConnectForm;
use App\Domain\Channels\Support\ChannelHttpClient;
use App\Domain\Channels\Support\CredentialVault;
use App\Domain\Channels\Support\OutboundUrlGuard;
use App\Domain\Identity\Actions\CreateTenant;
use App\Domain\Identity\Models\User;
use App\Domain\Sync\Enums\ErrorClass;
use App\Domain\Sync\Enums\SyncDomain;
use App\Domain\Sync\Models\Listing;
use App\Domain\Sync\Models\SyncOperation;
use App\Domain\Sync\Support\InventoryPushBatch;
use App\Domain\Sync\Support\InventoryPushItem;
use App\Domain\Sync\Support\PricePushBatch;
use App\Support\Logging\PayloadRedactor;
use Database\Seeders\ChannelTypeSeeder;
use DOMDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * PttAVM SOAP servisi: kimlik, içe aktarma, stok/fiyat, işlem sonucu.
 *
 * Gerçek hesapla SINANMADI. İstek ve yanıt biçimleri resmi WSDL şemasından
 * (`https://ws.pttavm.com:93/service.svc?singleWsdl`, 2 Oca 2027) kuruldu;
 * belgede örnek gövde yok.
 */
final class PttavmAdapterTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://ws.pttavm.com:93/service.svc';

    /** `&`, `<` ve `]]>` bilinçli: kaçış ve günlük maskesi bununla sınanır. */
    private const PASSWORD = 'p&s<w]]>ord-99';

    /** @var list<string> */
    private array $requests = [];

    #[Test]
    public function requests_carry_ws_security_credentials_and_the_soap_action(): void
    {
        $this->fakeService(['KullaniciTedarikciBilgisiGetir' => '<a:TedarikciAdi>Mağaza</a:TedarikciAdi><a:TedarikciId>77</a:TedarikciId>']);

        $this->assertTrue($this->adapter()->healthCheck()->healthy);

        Http::assertSent(function (HttpRequest $r): bool {
            $xml = new DOMDocument;
            $xml->loadXML($r->body());

            return $r->url() === self::URL
                && $r->header('SOAPAction')[0] === '"http://tempuri.org/IService/KullaniciTedarikciBilgisiGetir"'
                && ! $r->hasHeader('Authorization')
                && $xml->getElementsByTagNameNS('*', 'Username')->item(0)?->textContent === 'magaza-api'
                && $xml->getElementsByTagNameNS('*', 'Password')->item(0)?->textContent === self::PASSWORD
                && $xml->getElementsByTagNameNS('*', 'Expires')->length === 1;
        });
    }

    /** Şifre istek günlüğüne düşmez (özel karakterli olsa da). */
    #[Test]
    public function the_password_never_reaches_the_request_log(): void
    {
        $this->fakeService(['KullaniciTedarikciBilgisiGetir' => '<a:TedarikciId>77</a:TedarikciId>']);
        $adapter = $this->adapter('plain&secret<99');
        $adapter->healthCheck();

        $log = json_encode(DB::table('api_calls')->get(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $this->assertStringContainsString('KullaniciTedarikciBilgisiGetir', (string) $log);
        $this->assertStringNotContainsString('plain&', (string) $log);
        $this->assertStringNotContainsString('secret<99', (string) $log);
    }

    #[Test]
    public function a_user_without_a_store_is_not_healthy(): void
    {
        $this->fakeService(['KullaniciTedarikciBilgisiGetir' => '<a:TedarikciId>0</a:TedarikciId>']);

        $this->assertFalse($this->adapter()->healthCheck()->healthy);
    }

    /** Eksik şifre: istek HİÇ atılmaz. */
    #[Test]
    public function missing_credentials_send_nothing(): void
    {
        $this->fakeService([]);

        $this->assertFalse($this->adapter(password: '')->healthCheck()->healthy);
        Http::assertNothingSent();
    }

    /** WCF kimlik reddi HTTP 500 + Fault gelir; 500 sayılsaydı sonsuza kadar denenirdi. */
    #[Test]
    public function an_authentication_fault_is_permanent_even_with_http_500(): void
    {
        Http::fake([self::URL => Http::sequence()
            ->push($this->fault('a:FailedAuthentication', 'At least one security token could not be validated.'), 500)
            ->push($this->fault('a:InternalServiceFault', 'Sunucu hatası'), 500)
            ->push('<html>Bad gateway</html>', 502)]);

        $adapter = $this->adapter();

        $this->assertSame(ErrorClass::AUTHENTICATION, $adapter->classifyError($this->thrownBy($adapter)));
        $this->assertSame(ErrorClass::SERVER_ERROR, $adapter->classifyError($this->thrownBy($adapter)));

        $html = $this->thrownBy($adapter);
        $this->assertInstanceOf(RequestException::class, $html);
        $this->assertSame(ErrorClass::SERVER_ERROR, $adapter->classifyError($html));
        $this->assertSame(ErrorClass::NETWORK, $adapter->classifyError(new ConnectionException('timeout')));
    }

    /** Stok turu kanaldaki fiyatı, KDV'yi, iskontoyu ve aktifliği aynen geri yollar. */
    #[Test]
    public function a_stock_push_echoes_the_remote_price_fields(): void
    {
        $this->fakeService([
            'BarkodKontrolBulk' => $this->row('8690000000011', ['KDVli' => '120.50', 'KDVsiz' => '100.42', 'Iskonto' => '5', 'Miktar' => '3', 'IsCargoFromSupplier' => 'true']),
            'UpdateProductsStockPrice' => $this->accepted('T-1'),
        ]);

        $adapter = $this->adapter();
        $result = $adapter->pushInventory(new InventoryPushBatch('c', [new InventoryPushItem('l1', '8690000000011', 'SKU-1', 9, 1)]));

        $this->assertTrue($result->successful);
        $this->assertSame('T-1', $adapter->batchIdFrom($result));
        // Sıra da iddiadır: DataContract alanları alfabetik ister.
        $this->assertSame([[
            'Active' => 'true', 'Barcode' => '8690000000011', 'Discount' => '5', 'IsCargoFromSupplier' => 'true',
            'PriceWithVAT' => '120.50', 'PriceWithoutVAT' => '100.42', 'Quantity' => '9', 'VATRate' => '20',
        ]], $this->sentItems());
    }

    /** Fiyat turu kanaldaki stoğu aynen geri yollar; KDV'siz fiyat orandan hesaplanır. */
    #[Test]
    public function a_price_push_echoes_the_remote_quantity(): void
    {
        $this->fakeService([
            'BarkodKontrolBulk' => $this->row('8690000000011', ['Miktar' => '42', 'Aktif' => 'false']),
            'UpdateProductsStockPrice' => $this->accepted('T-2'),
        ]);

        $this->adapter()->pushPrices($this->prices(['8690000000011' => '240.00']));

        $item = $this->sentItems()[0];
        $this->assertSame('42', $item['Quantity']);
        $this->assertSame('240.00', $item['PriceWithVAT']);
        $this->assertSame('200.00', $item['PriceWithoutVAT']);
        $this->assertSame('false', $item['Active'], 'Satıcının kapattığı ürün fiyat turuyla yeniden açılmamalı.');
    }

    /** KDV oranı kesir de gelebilir (0.20). */
    #[Test]
    public function a_fractional_vat_rate_is_understood(): void
    {
        $this->fakeService([
            'BarkodKontrolBulk' => $this->row('8690000000011', ['KDVOran' => '0.10']),
            'UpdateProductsStockPrice' => $this->accepted('T-2'),
        ]);

        $this->adapter()->pushPrices($this->prices(['8690000000011' => '110.00']));

        $this->assertSame('100.00', $this->sentItems()[0]['PriceWithoutVAT']);
    }

    /** Okuma başarısızsa yazma yok. */
    #[Test]
    public function nothing_is_written_when_the_read_fails(): void
    {
        Http::fake([self::URL => function (HttpRequest $r) {
            $this->requests[] = $r->body();

            return Http::response($this->fault('a:InternalServiceFault', 'hata'), 500);
        }]);

        try {
            $this->adapter()->pushInventory(new InventoryPushBatch('c', [new InventoryPushItem('l1', '8690000000011', 'SKU-1', 9, 1)]));
            $this->fail('İstisna bekleniyordu.');
        } catch (PttavmSoapFault) {
            $this->assertCount(1, $this->requests);
            $this->assertStringNotContainsString('UpdateProductsStockPrice', $this->requests[0]);
        }
    }

    /** Kalem hatası kendi operasyonuna yazılır, kalanlar gider. */
    #[Test]
    public function unsafe_items_fail_alone_and_the_rest_is_sent(): void
    {
        $variant = '<b:VariantListesi><b:Variants><b:VariantBarkod>V-1</b:VariantBarkod></b:Variants></b:VariantListesi>';
        $this->fakeService([
            'BarkodKontrolBulk' => $this->row('A-1')
                .$this->row('A-2', [], $variant)
                .$this->row('A-3', ['KDVli' => '0'])
                .$this->row('A-4', ['KDVOran' => null])
                .$this->row('baska-barkod'),
            'UpdateProductsStockPrice' => $this->accepted('T-3'),
        ]);

        $items = [];
        $operations = [];

        foreach (['A-1', 'A-2', 'A-3', 'A-4', 'A-5'] as $i => $barcode) {
            $items[] = new InventoryPushItem('l'.$i, $barcode, 'SKU-'.$i, 4, 1);
            $operations[] = (new SyncOperation)->forceFill(['id' => 'op-'.$barcode]);
        }

        $result = $this->adapter()->pushInventory(new InventoryPushBatch('c', $items, $operations));

        $this->assertTrue($result->successful);
        $this->assertSame(['op-A-2', 'op-A-3', 'op-A-4', 'op-A-5'], array_keys($result->failedOperations));
        $this->assertSame(['A-1'], array_column($this->sentItems(), 'Barcode'));
        $this->assertSame('T-3', $result->data['batch_id']);
    }

    /** İskonto varken fiyat yazılmaz; stok yazılır (iskonto aynen yankılanır). */
    #[Test]
    public function a_discounted_product_blocks_price_but_not_stock(): void
    {
        $this->fakeService(['BarkodKontrolBulk' => $this->row('A-1', ['Iskonto' => '10.00'])]);

        $result = $this->adapter()->pushPrices($this->prices(['A-1' => '90.00']));

        $this->assertStringContainsString('iskonto', $result->failedOperations['op-A-1']);
        $this->assertSame([], $this->sentItems());
        $this->assertNull($this->adapter()->batchIdFrom($result));
    }

    /** HTTP 200 içindeki red ve takip numarasız kabul başarı değildir. */
    #[Test]
    public function a_rejected_or_untracked_acceptance_is_not_a_success(): void
    {
        foreach (['<c:Message>Çok sık istek</c:Message><c:Success>false</c:Success><c:TrackingId>T-9</c:TrackingId>', '<c:Success>true</c:Success>'] as $answer) {
            $adapter = $this->adapter();
            Http::swap(new Factory);
            $this->fakeService(['BarkodKontrolBulk' => $this->row('A-1'), 'UpdateProductsStockPrice' => $answer]);

            try {
                $adapter->pushInventory(new InventoryPushBatch('c', [new InventoryPushItem('l1', 'A-1', 'S', 1, 1)]));
                $this->fail('İstisna bekleniyordu.');
            } catch (PttavmSoapFault $e) {
                $this->assertStringContainsString('PttAVM', $e->getMessage());
            }
        }
    }

    #[Test]
    public function tracking_results_are_read_from_counters_and_reasons(): void
    {
        $info = fn (string $barcode, string $reasons = ''): string => '<c:ProductBasedInfo><c:FailureReasons>'.$reasons.'</c:FailureReasons><c:Status>?</c:Status><c:Barcode>'.$barcode.'</c:Barcode></c:ProductBasedInfo>';
        $sub = fn (int $total, int $completed, int $cancelled, string $infos): string => '<c:ProductsSubTrackingResult><c:CountOfCancelledProducts>'.$cancelled.'</c:CountOfCancelledProducts><c:CountOfCompletedProducts>'.$completed.'</c:CountOfCompletedProducts><c:CountOfTotalProducts>'.$total.'</c:CountOfTotalProducts><c:ProductBasedInfos>'.$infos.'</c:ProductBasedInfos></c:ProductsSubTrackingResult>';
        $reason = '<d:string>Ürün kilitli</d:string>';

        Http::fake([self::URL => Http::sequence()
            ->push($this->envelope('GetProductsTrackingResult', $sub(2, 1, 0, $info('A-1'))))
            ->push($this->envelope('GetProductsTrackingResult', $sub(2, 1, 1, $info('A-1').$info('A-2', $reason))))
            ->push($this->envelope('GetProductsTrackingResult', $sub(2, 1, 1, $info('A-1').$info('A-2'))))
            ->push($this->envelope('GetProductsTrackingResult', $sub(2, 2, 0, '')))
            ->push($this->envelope('GetProductsTrackingResult', null))]);

        $adapter = $this->adapter();
        $read = fn () => $adapter->fetchBatchStatus('T-1', SyncDomain::INVENTORY);

        $this->assertTrue($read()->isPending(), 'Sayaç dolmadan iş bitmiş sayılmaz.');

        $done = $read();
        $this->assertSame('succeeded', $done->outcomeFor('A-1')[0]);
        $this->assertSame('failed', $done->outcomeFor('A-2')[0]);
        $this->assertStringContainsString('Ürün kilitli', $done->outcomeFor('A-2')[1]->reason);

        $unclear = $read();
        $this->assertSame('unknown', $unclear->outcomeFor('A-1')[0], 'İptalin hangi üründe olduğu belli değilken başarı denmez.');

        $this->assertSame('succeeded', $read()->outcomeFor('A-1')[0]);
        $this->assertTrue($read()->isExpired());
    }

    /** Sayfa tabanı belirsiz: 0 boş dönebilir, 0 ve 1 aynı olabilir, son sayfa tekrarlanabilir. */
    #[Test]
    public function import_survives_either_page_base_and_stops_on_a_repeated_page(): void
    {
        foreach ([
            'sıfırdan başlayan' => [['A'], ['B'], []],
            'birden başlayan' => [[], ['A'], ['B'], []],
            '0 ile 1 aynı' => [['A'], ['A'], ['B'], []],
            'son sayfayı tekrarlayan' => [['A'], ['B'], ['B'], ['B'], ['B']],
        ] as $name => $pages) {
            Http::swap(new Factory);
            $sequence = Http::sequence();

            foreach ($pages as $barcodes) {
                $sequence->push($this->envelope('StokKontrolListesi', implode('', array_map(fn (string $b): string => $this->row($b), $barcodes))));
            }

            Http::fake([self::URL => $sequence]);
            $adapter = $this->adapter();
            $found = [];
            $cursor = null;
            $turns = 0;

            do {
                $page = $adapter->fetchProductPage($cursor);
                $found = [...$found, ...array_map(fn ($p): string => $p->externalId, $page->products)];
                $cursor = $page->nextCursor;
                $turns++;
            } while ($page->hasMore && $turns < 5);

            $this->assertSame(['A', 'B'], $found, $name);
            $this->assertFalse($page->hasMore, $name);
        }
    }

    #[Test]
    public function import_maps_fields_and_skips_passive_and_variant_products(): void
    {
        $extra = '<b:ResimListesi><b:UrunResim><b:Sira>2</b:Sira><b:Url>https://cdn.example/2.jpg</b:Url></b:UrunResim>'
            .'<b:UrunResim><b:Sira>1</b:Sira><b:Url>https://cdn.example/1.jpg</b:Url></b:UrunResim></b:ResimListesi>';
        $variant = '<b:VariantListesi><b:Variants><b:VariantBarkod>V-1</b:VariantBarkod></b:Variants></b:VariantListesi>';

        $this->fakeService(['StokKontrolListesi' => $this->row('0012300', ['UrunKodu' => 'KOD-1', 'UrunId' => '555', 'KDVli' => '19.9'], $extra)
            .$this->row('PASIF', ['Aktif' => 'false'])
            .$this->row('VAR', [], $variant)]);

        $page = $this->adapter()->fetchProductPage();

        $this->assertCount(1, $page->products);
        $this->assertSame(1, $page->archived);
        $product = $page->products[0];
        $this->assertSame('0012300', $product->externalId, 'Barkod sayıya çevrilmez.');
        $this->assertSame('KOD-1', $product->sku);
        $this->assertSame('19.90', $product->price);
        $this->assertSame(['https://cdn.example/1.jpg', 'https://cdn.example/2.jpg'], $product->images);
        $this->assertSame('555', $product->listingIdentity['channel_metadata']['pttavm_product_id']);
    }

    #[Test]
    public function reconciliation_reads_only_exact_barcodes(): void
    {
        $this->fakeService(['BarkodKontrolBulk' => $this->row('A-1', ['Miktar' => '6', 'KDVli' => '50']).$this->row('a-2', ['Miktar' => '8'])]);
        $adapter = $this->adapter();
        $listings = [(new Listing)->forceFill(['external_id' => 'A-1']), (new Listing)->forceFill(['external_id' => 'A-2'])];

        $this->assertSame(['A-1' => 6], $adapter->fetchInventory($listings)->quantitiesByExternalId);
        $this->assertSame(['A-1' => '50.00'], $adapter->fetchPrices($listings)->pricesByExternalId);
    }

    /** Belgelenmeyen yetenekler ilan edilmez; kanal kapalı doğar; form sırrı ve kimliği ayırır. */
    #[Test]
    public function the_channel_declares_only_what_is_documented_and_is_born_closed(): void
    {
        $this->seed(ChannelTypeSeeder::class);
        $this->assertFalse((bool) ChannelType::query()->where('code', 'pttavm')->value('is_active'));

        $adapter = $this->adapter();

        $this->assertNotInstanceOf(SupportsOrders::class, $adapter);
        $this->assertNotInstanceOf(SupportsFulfillment::class, $adapter);
        $this->assertNotInstanceOf(SupportsCatalog::class, $adapter);
        $this->assertFalse($adapter->verifyWebhookSignature('{}', []));

        $this->assertSame([PttavmAdapter::PASSWORD_SECRET], array_column(ChannelConnectForm::secretFields('pttavm'), 'name'));
        $this->assertSame([PttavmAdapter::USERNAME_KEY], array_column(ChannelConnectForm::identityFields('pttavm'), 'name'));
        $this->assertSame(PttavmAdapter::USERNAME_KEY, ChannelConnectForm::accountField('pttavm'));
    }

    /** 93 numaralı port YALNIZ PttAVM sunucusuna açılır ve genel IP şartı sürer. */
    #[Test]
    public function the_service_port_is_open_only_for_the_pttavm_host(): void
    {
        $guard = new OutboundUrlGuard(fn (string $host): array => ['93.184.216.34']);
        $this->assertSame('93.184.216.34', $guard->resolve('ws.pttavm.com', 93));

        foreach ([['magaza.example.com', 93], ['ws.pttavm.com', 6379], ['ws.pttavm.com.example.com', 93]] as [$host, $port]) {
            try {
                $guard->resolve($host, $port);
                $this->fail("{$host}:{$port} engellenmeliydi.");
            } catch (BlockedDestinationException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(BlockedDestinationException::class);
        (new OutboundUrlGuard(fn (string $host): array => ['10.0.0.5']))->resolve('ws.pttavm.com', 93);
    }

    // ─── Yardımcılar ─────────────────────────────────────────────────────

    /** @param array<string, string|null> $results İşlem adı → `<XResult>` içeriği */
    private function fakeService(array $results): void
    {
        Http::fake([self::URL => function (HttpRequest $r) use ($results) {
            $this->requests[] = $r->body();
            $operation = (string) preg_replace('#^"http://tempuri.org/IService/(.+)"$#', '$1', $r->header('SOAPAction')[0]);

            return Http::response($this->envelope($operation, $results[$operation] ?? null), 200);
        }]);
    }

    private function envelope(string $operation, ?string $content): string
    {
        $ns = 'http://schemas.datacontract.org/2004/07/ePttAVMService';
        $result = $content === null
            ? "<{$operation}Result i:nil=\"true\" xmlns:i=\"http://www.w3.org/2001/XMLSchema-instance\"/>"
            : "<{$operation}Result xmlns:a=\"{$ns}\" xmlns:b=\"{$ns}\" xmlns:c=\"{$ns}.Model.Responses\" xmlns:d=\"http://schemas.microsoft.com/2003/10/Serialization/Arrays\" xmlns:i=\"http://www.w3.org/2001/XMLSchema-instance\">{$content}</{$operation}Result>";

        return '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/"><s:Body>'
            ."<{$operation}Response xmlns=\"http://tempuri.org/\">{$result}</{$operation}Response></s:Body></s:Envelope>";
    }

    private function fault(string $code, string $text): string
    {
        return '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/"><s:Body><s:Fault>'
            ."<faultcode xmlns:a=\"http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-wssecurity-secext-1.0.xsd\">{$code}</faultcode>"
            ."<faultstring xml:lang=\"tr-TR\">{$text}</faultstring></s:Fault></s:Body></s:Envelope>";
    }

    /** @param array<string, string|null> $fields null = `i:nil` */
    private function row(string $barcode, array $fields = [], string $extra = ''): string
    {
        $fields += ['Aktif' => 'true', 'IsCargoFromSupplier' => 'false', 'Iskonto' => '0', 'KDVOran' => '20', 'KDVli' => '120.00', 'KDVsiz' => '100.00', 'Miktar' => '5', 'UrunAdi' => 'Ürün '.$barcode];
        $xml = '<b:Barkod>'.$barcode.'</b:Barkod>';

        foreach ($fields as $name => $value) {
            $xml .= $value === null ? "<b:{$name} i:nil=\"true\"/>" : "<b:{$name}>{$value}</b:{$name}>";
        }

        return '<b:StokKontrolDetay>'.$xml.$extra.'</b:StokKontrolDetay>';
    }

    private function accepted(string $trackingId): string
    {
        return '<c:Message i:nil="true"/><c:Success>true</c:Success><c:TrackingId>'.$trackingId.'</c:TrackingId><c:CountOfProductsToBeProcessed>1</c:CountOfProductsToBeProcessed>';
    }

    /** @return list<array<string, string>> */
    private function sentItems(): array
    {
        $items = [];

        foreach ($this->requests as $body) {
            $xml = new DOMDocument;
            $xml->loadXML($body);

            foreach ($xml->getElementsByTagNameNS('http://schemas.datacontract.org/2004/07/ePttAVMService.Model.Requests', 'ProductStockPriceRequest') as $node) {
                $item = [];

                foreach ($node->childNodes as $child) {
                    $item[(string) $child->localName] = $child->textContent;
                }

                $items[] = $item;
            }
        }

        return $items;
    }

    /** @param array<string, string> $prices */
    private function prices(array $prices): PricePushBatch
    {
        $items = [];
        $operations = [];

        foreach ($prices as $barcode => $price) {
            $items[] = ['listing_id' => 'l-'.$barcode, 'external_id' => (string) $barcode, 'price' => $price, 'version' => 1];
            $operations[] = (new SyncOperation)->forceFill(['id' => 'op-'.$barcode]);
        }

        return new PricePushBatch('c', $items, $operations);
    }

    private function thrownBy(PttavmAdapter $adapter): \Throwable
    {
        try {
            $adapter->fetchProductPage();
        } catch (\Throwable $e) {
            return $e;
        }

        $this->fail('İstisna bekleniyordu.');
    }

    private function adapter(string $password = self::PASSWORD): PttavmAdapter
    {
        $this->asSystem(fn (): ChannelType => ChannelType::query()->updateOrCreate(
            ['code' => 'pttavm'],
            ['name' => 'PttAVM', 'kind' => 'marketplace', 'adapter_class' => PttavmAdapter::class, 'supports_webhooks' => false, 'is_active' => true],
        ));

        $tenant = (new CreateTenant)->run(name: 'PttAVM '.uniqid(), owner: User::factory()->create());

        return $this->asTenant($tenant, function () use ($password): PttavmAdapter {
            $connection = ChannelConnection::factory()->create([
                'channel_type_code' => 'pttavm',
                'external_account_id' => 'magaza-api-'.uniqid(),
                'status' => 'active',
                'settings' => [PttavmAdapter::USERNAME_KEY => 'magaza-api'],
            ]);

            app(CredentialVault::class)->store($connection, [PttavmAdapter::PASSWORD_SECRET => $password]);

            return new PttavmAdapter(
                $connection,
                new ChannelHttpClient($connection, app(CredentialVault::class), app(PayloadRedactor::class)),
            );
        });
    }
}
