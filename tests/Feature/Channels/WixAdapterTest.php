<?php

declare(strict_types=1);

namespace Tests\Feature\Channels;

use App\Domain\Channels\Actions\ConnectChannel;
use App\Domain\Channels\Adapters\Wix\WixAdapter;
use App\Domain\Channels\Contracts\SupportsApprovalWorkflow;
use App\Domain\Channels\Contracts\SupportsCatalog;
use App\Domain\Channels\Contracts\SupportsTokenRefresh;
use App\Domain\Channels\Models\ChannelConnection;
use App\Domain\Channels\Models\ChannelType;
use App\Domain\Channels\Support\ChannelConnectForm;
use App\Domain\Channels\Support\ChannelHttpClient;
use App\Domain\Channels\Support\CredentialVault;
use App\Domain\Identity\Actions\CreateTenant;
use App\Domain\Identity\Models\User;
use App\Domain\Orders\Models\Fulfillment;
use App\Domain\Orders\Models\Order;
use App\Domain\Sync\Enums\ErrorClass;
use App\Domain\Sync\Models\Listing;
use App\Domain\Sync\Models\SyncOperation;
use App\Domain\Sync\Support\InventoryPushBatch;
use App\Domain\Sync\Support\InventoryPushItem;
use App\Domain\Sync\Support\PricePushBatch;
use App\Support\Logging\PayloadRedactor;
use Database\Seeders\ChannelTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Wix Stores (Catalog V3): kimlik, içe aktarma, stok, fiyat, kargo, bağlanma.
 *
 * Gerçek mağazayla SINANMADI; gövdeler resmî belgedeki şemalardan kuruldu.
 */
final class WixAdapterTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://www.wixapis.com';

    private const SITE = 'aaaaaaaa-0000-4000-8000-000000000001';

    private const PRODUCT = 'bbbbbbbb-0000-4000-8000-000000000001';

    private const RED = 'cccccccc-0000-4000-8000-000000000001';

    private const BLUE = 'cccccccc-0000-4000-8000-000000000002';

    private const LOCATION = 'dddddddd-0000-4000-8000-000000000001';

    /** @var array<string, mixed> adres parçası → yanıt ya da yanıt listesi */
    private array $routes = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->routes = [
            '/provision/version' => ['catalogVersion' => 'V3_CATALOG'],
            '/locations/query' => ['storesLocations' => [
                ['id' => 'dddddddd-0000-4000-8000-000000000009', 'defaultLocation' => false],
                ['id' => self::LOCATION, 'defaultLocation' => true],
            ]],
            '/query-variants' => ['variants' => [$this->variant(self::RED, 'TSH-K', 'Kırmızı')], 'pagingMetadata' => ['hasNext' => false]],
            '/orders/search' => ['orders' => [], 'metadata' => ['hasNext' => false]],
        ];

        Http::fake(function (Request $request) {
            foreach ($this->routes as $fragment => $response) {
                if (! str_contains($request->url(), $fragment)) {
                    continue;
                }

                if (is_array($response) && array_is_list($response) && $response !== []) {
                    $next = count($response) > 1 ? array_shift($this->routes[$fragment]) : $response[0];
                } else {
                    $next = $response;
                }

                return is_array($next) ? Http::response($next) : $next;
            }

            return Http::response(['message' => 'beklenmeyen adres: '.$request->url()], 500);
        });
    }

    // ---------------------------------------------------------------- kimlik

    /** Anahtar Bearer'sız gider ve site kimliği her istekte vardır. */
    #[Test]
    public function requests_carry_the_raw_key_and_the_site_id(): void
    {
        $this->assertTrue($this->adapter()->healthCheck()->healthy);

        $this->assertCount(4, Http::recorded());
        foreach (Http::recorded() as [$request]) {
            $this->assertSame(['IST.anahtar'], $request->header('Authorization'));
            $this->assertSame([self::SITE], $request->header('wix-site-id'));
            $this->assertFalse($request->hasHeader('wix-account-id'));
        }
    }

    /** V1 kataloğa V3 çağrısı hata verir; mağaza hiç bağlanmaz. */
    #[Test]
    public function a_catalog_v1_store_is_rejected_with_a_reason(): void
    {
        $this->routes['/provision/version'] = ['catalogVersion' => 'V1_CATALOG'];

        $health = $this->adapter()->healthCheck();

        $this->assertFalse($health->healthy);
        $this->assertStringContainsString('Catalog V1', (string) $health->message);
        $this->assertCount(1, Http::recorded());
    }

    #[Test]
    public function a_currency_mismatch_blocks_the_connection(): void
    {
        $health = $this->adapter(currency: 'TRY')->healthCheck();

        $this->assertFalse($health->healthy);
        $this->assertStringContainsString('EUR', (string) $health->message);
    }

    #[Test]
    public function a_missing_permission_is_explained_not_dumped(): void
    {
        $this->routes['/orders/search'] = Http::response(['message' => 'forbidden'], 403);

        $health = $this->adapter()->healthCheck();

        $this->assertFalse($health->healthy);
        $this->assertStringContainsString('izin', (string) $health->message);
    }

    // ------------------------------------------------------------ içe aktarma

    #[Test]
    public function variants_are_imported_with_a_product_scoped_identity(): void
    {
        $this->routes['/query-variants'] = [
            ['variants' => [
                $this->variant(self::RED, 'TSH-K', 'Kırmızı'),
                $this->variant(self::BLUE, '', 'Mavi'),
            ], 'pagingMetadata' => ['cursors' => ['next' => 'imlec-2'], 'hasNext' => true]],
            ['variants' => [], 'pagingMetadata' => ['hasNext' => false]],
        ];
        $this->routes['/inventory-items/query'] = ['inventoryItems' => [
            $this->stock('i-1', self::RED, 7),
            // Takip kapalı: adet bilinmiyor.
            ['id' => 'i-2', 'revision' => '1', 'productId' => self::PRODUCT, 'variantId' => self::BLUE, 'locationId' => self::LOCATION, 'trackQuantity' => false, 'inStock' => true],
            // Başka konumun stoğu sayılmaz.
            [...$this->stock('i-3', self::RED, 90), 'locationId' => 'dddddddd-0000-4000-8000-000000000009'],
        ], 'pagingMetadata' => ['hasNext' => false]];

        $adapter = $this->adapter();
        $page = $adapter->fetchProductPage();
        [$red, $blue] = $page->products;

        $this->assertSame(self::PRODUCT.':'.self::RED, $red->externalId);
        $this->assertSame(self::PRODUCT, $red->groupId());
        $this->assertSame('TSH-K', $red->sku);
        $this->assertSame('19.90', $red->price);
        $this->assertSame('EUR', $red->currency);
        $this->assertSame(7, $red->quantity);
        $this->assertSame(['Renk' => 'Kırmızı'], $red->options);
        $this->assertStringStartsWith('WIX-', (string) $blue->sku);
        $this->assertNull($blue->quantity);
        $this->assertSame('imlec-2', $page->nextCursor);

        $this->assertFalse($adapter->fetchProductPage('imlec-2')->hasMore);
        $last = collect(Http::recorded())->last()[0];
        $this->assertSame('imlec-2', $last['query']['cursorPaging']['cursor']);
    }

    /** Aynı SKU iki varyanttaysa hangisi olduğu bilinemez; ikisine de üretilir. */
    #[Test]
    public function a_repeated_sku_is_never_shared_between_variants(): void
    {
        $this->routes['/query-variants'] = ['variants' => [
            $this->variant(self::RED, 'AYNI', 'Kırmızı'), $this->variant(self::BLUE, 'AYNI', 'Mavi'),
        ], 'pagingMetadata' => ['hasNext' => false]];
        $this->routes['/inventory-items/query'] = ['inventoryItems' => []];

        $skus = array_map(static fn ($p) => $p->sku, $this->adapter()->fetchProductPage()->products);

        $this->assertCount(2, array_unique($skus));
        $this->assertNotContains('AYNI', $skus);
    }

    // ------------------------------------------------------------------ stok

    #[Test]
    public function stock_is_written_absolutely_with_the_current_revision(): void
    {
        $this->routes['/inventory-items/query'] = ['inventoryItems' => [$this->stock('i-1', self::RED, 7, '5')]];
        $this->routes['/bulk/inventory-items/update'] = $this->bulk(['i-1' => true]);

        $result = $this->pushInventory([self::RED => 3]);

        $this->assertTrue($result->successful);
        $this->assertFalse($result->hasFailedOperations());
        $this->assertSame([['inventoryItem' => ['id' => 'i-1', 'revision' => '5', 'quantity' => 3]]], $this->sent('/bulk/inventory-items/update')[0]['inventoryItems']);
        $this->assertSame(self::LOCATION, $this->sent('/inventory-items/query')[0]['query']['filter']['locationId']['$eq']);
    }

    /** Takibi kapalı ya da kaydı olmayan varyanta yazılmaz, öteki kalem gider. */
    #[Test]
    public function untracked_and_unknown_variants_fail_alone(): void
    {
        $this->routes['/inventory-items/query'] = ['inventoryItems' => [
            $this->stock('i-1', self::RED, 7),
            [...$this->stock('i-2', self::BLUE, 0), 'trackQuantity' => false, 'inStock' => true],
        ]];
        $this->routes['/bulk/inventory-items/update'] = $this->bulk(['i-1' => true]);

        $unknown = 'cccccccc-0000-4000-8000-000000000009';
        $result = $this->pushInventory([self::RED => 3, self::BLUE => 4, $unknown => 5]);

        $this->assertSame(['op-1', 'op-2'], array_keys($result->failedOperations));
        $this->assertStringContainsString('takibi kapalı', $result->failedOperations['op-1']);
        $this->assertSame(ErrorClass::VALIDATION, $result->errorClass);
        $this->assertSame(['i-1'], array_column(array_column($this->sent('/bulk/inventory-items/update')[0]['inventoryItems'], 'inventoryItem'), 'id'));
    }

    /** Okuma ile yazma arasında satış olduysa güncel revision ile yeniden yazılır. */
    #[Test]
    public function a_revision_conflict_is_reread_once(): void
    {
        $this->routes['/inventory-items/query'] = [
            ['inventoryItems' => [$this->stock('i-1', self::RED, 7, '5')]],
            ['inventoryItems' => [$this->stock('i-1', self::RED, 6, '6')]],
        ];
        $this->routes['/bulk/inventory-items/update'] = [$this->bulk(['i-1' => false]), $this->bulk(['i-1' => true])];

        $this->assertFalse($this->pushInventory([self::RED => 3])->hasFailedOperations());

        $revisions = array_map(static fn (Request $r) => $r['inventoryItems'][0]['inventoryItem']['revision'], $this->sent('/bulk/inventory-items/update'));
        $this->assertSame(['5', '6'], $revisions);
    }

    /** Çakışma sürerse kalem GEÇİCİ hatayla düşer; mutabakat onu yeniden alır. */
    #[Test]
    public function a_lasting_conflict_stays_reconcilable(): void
    {
        $this->routes['/inventory-items/query'] = ['inventoryItems' => [$this->stock('i-1', self::RED, 7)]];
        $this->routes['/bulk/inventory-items/update'] = $this->bulk(['i-1' => false]);

        $result = $this->pushInventory([self::RED => 3]);

        $this->assertSame(['op-0'], array_keys($result->failedOperations));
        $this->assertSame(ErrorClass::CONFLICT, $result->errorClass);
        $this->assertCount(2, $this->sent('/bulk/inventory-items/update'));
    }

    /** Yanıtta adı geçmeyen kalem başarılı SAYILMAZ. */
    #[Test]
    public function an_item_missing_from_the_response_is_not_a_success(): void
    {
        $this->routes['/inventory-items/query'] = ['inventoryItems' => [$this->stock('i-1', self::RED, 7)]];
        $this->routes['/bulk/inventory-items/update'] = ['results' => []];

        $this->assertTrue($this->pushInventory([self::RED => 3])->hasFailedOperations());
    }

    #[Test]
    public function remote_stock_skips_untracked_items(): void
    {
        $this->routes['/inventory-items/query'] = ['inventoryItems' => [
            $this->stock('i-1', self::RED, 7),
            [...$this->stock('i-2', self::BLUE, 0), 'trackQuantity' => false, 'inStock' => true],
        ]];

        $snapshot = $this->adapter()->fetchInventory([$this->listing(self::RED), $this->listing(self::BLUE)]);

        $this->assertSame(7, $snapshot->quantityFor(self::PRODUCT.':'.self::RED));
        $this->assertNull($snapshot->quantityFor(self::PRODUCT.':'.self::BLUE));
    }

    // ----------------------------------------------------------------- fiyat

    /** Tek varyantın fiyatı değişir; ötekiler ve kampanya olduğu gibi geri yazılır. */
    #[Test]
    public function a_price_write_returns_every_variant_and_keeps_the_campaign(): void
    {
        $this->routes['/stores/v3/products/'.self::PRODUCT] = ['product' => $this->product()];

        $result = $this->pushPrices([self::RED => '24.90']);

        $this->assertFalse($result->hasFailedOperations());
        [$get, $patch] = $this->sent('/stores/v3/products/'.self::PRODUCT);
        $this->assertStringContainsString('fields=MERCHANT_DATA&fields=VARIANT_OPTION_CHOICE_NAMES', $get->url());
        $this->assertSame('PATCH', $patch->method());

        $product = $patch['product'];
        $this->assertSame('12', $product['revision']);
        $this->assertSame('Renk', $product['options'][0]['name']);
        $this->assertArrayNotHasKey('inStock', $product['options'][0]['choicesSettings']['choices'][0]);

        [$red, $blue] = $product['variantsInfo']['variants'];
        $this->assertSame(['actualPrice' => ['amount' => '24.90'], 'compareAtPrice' => ['amount' => '30.00']], $red['price']);
        $this->assertSame(['cost' => ['amount' => '8.50']], $red['revenueDetails']);
        $this->assertSame(['weight' => 0.4], $red['physicalProperties']);
        $this->assertSame('Kırmızı', $red['choices'][0]['optionChoiceNames']['choiceName']);
        $this->assertArrayNotHasKey('inventoryStatus', $red);
        $this->assertSame(self::BLUE, $blue['id']);
        $this->assertSame(['actualPrice' => ['amount' => '21.5']], $blue['price']);
        $this->assertFalse($blue['visible']);
        $this->assertStringContainsString('"physicalProperties":{}', $patch->body());
    }

    /** Üstü çizili fiyatın üstüne çıkan fiyat kampanyayı silmeden reddedilir. */
    #[Test]
    public function a_price_above_the_strikethrough_is_refused_without_writing(): void
    {
        $this->routes['/stores/v3/products/'.self::PRODUCT] = ['product' => $this->product()];

        $result = $this->pushPrices([self::RED => '35.00']);

        $this->assertStringContainsString('üstü çizili', $result->failedOperations['op-0']);
        $this->assertCount(1, $this->sent('/stores/v3/products/'.self::PRODUCT));
    }

    /** Eksik okunan varyant listesi geri yazılsaydı kalanlar silinirdi. */
    #[Test]
    public function a_partial_variant_list_is_never_written_back(): void
    {
        $this->routes['/stores/v3/products/'.self::PRODUCT] = ['product' => [...$this->product(), 'variantSummary' => ['variantCount' => 3]]];

        try {
            $this->pushPrices([self::RED => '24.90']);
            $this->fail('Eksik liste geri yazıldı.');
        } catch (\RuntimeException) {
            $this->assertCount(1, $this->sent('/stores/v3/products/'.self::PRODUCT));
        }
    }

    #[Test]
    public function a_price_is_not_written_in_another_currency(): void
    {
        $this->routes['/stores/v3/products/'.self::PRODUCT] = ['product' => [...$this->product(), 'currency' => 'USD']];

        $this->assertTrue($this->pushPrices([self::RED => '24.90'])->hasFailedOperations());
        $this->assertCount(1, $this->sent('/stores/v3/products/'.self::PRODUCT));
    }

    /** Maliyet okunamıyorsa yazmak onu silerdi; bağlantı da kapatılmaz. */
    #[Test]
    public function a_key_without_cost_access_cannot_write_prices(): void
    {
        $this->routes['/stores/v3/products/'.self::PRODUCT] = Http::response([
            'message' => '', 'details' => ['applicationError' => ['code' => 'NO_PERMISSION_TO_READ_MERCHANT_DATA']],
        ], 403);

        $result = $this->pushPrices([self::RED => '24.90']);

        $this->assertStringContainsString('maliyet', $result->failedOperations['op-0']);
    }

    /** Revision çakışması yükselir (iş baştan okur); "zaten var" kalıcıdır. */
    #[Test]
    public function conflicts_are_told_apart(): void
    {
        $url = '/stores/v3/products/'.self::PRODUCT;
        $this->routes[$url] = [['product' => $this->product()], Http::response(['details' => ['applicationError' => ['code' => 'SKU_ALREADY_EXIST_ERROR']]], 409)];
        $this->assertTrue($this->pushPrices([self::RED => '24.90'])->hasFailedOperations());

        $this->routes[$url] = [['product' => $this->product()], Http::response(['message' => 'revision'], 409)];
        try {
            $this->pushPrices([self::RED => '24.90']);
            $this->fail('Revision çakışması yutuldu.');
        } catch (RequestException $e) {
            $this->assertSame(ErrorClass::CONFLICT, $this->adapter()->classifyError($e));
        }
    }

    #[Test]
    public function remote_prices_are_read_per_variant(): void
    {
        $blue = $this->variant(self::BLUE, 'TSH-M', 'Mavi');
        $blue['price']['actualPrice']['amount'] = '21.5';
        $this->routes['/query-variants'] = ['variants' => [$this->variant(self::RED, 'TSH-K', 'Kırmızı'), $blue]];

        $snapshot = $this->adapter()->fetchPrices([$this->listing(self::BLUE)]);

        $this->assertSame('21.50', $snapshot->priceFor(self::PRODUCT.':'.self::BLUE));
        $this->assertNull($snapshot->priceFor(self::PRODUCT.':'.self::RED));
    }

    // --------------------------------------------------------------- sipariş

    /** Pencere güncelleme zamanına bakar; imleçli istek süzgeci yeniden göndermez. */
    #[Test]
    public function orders_and_cancellations_are_polled_by_update_time(): void
    {
        $order = ['id' => 'o-1', 'createdDate' => '2099-01-01T10:00:00Z', 'status' => 'CANCELED', 'paymentStatus' => 'PAID', 'fulfillmentStatus' => 'NOT_FULFILLED'];
        $this->routes['/orders/search'] = [
            ['orders' => [$order], 'metadata' => ['cursors' => ['next' => 'imlec-2'], 'hasNext' => true]],
            ['orders' => [[...$order, 'id' => 'o-2', 'status' => 'APPROVED']], 'metadata' => ['cursors' => ['next' => 'x'], 'hasNext' => false]],
        ];

        $adapter = $this->adapter();
        $since = Carbon::parse('2027-01-02T12:00:00+03:00');
        $first = $adapter->fetchOrders($since);
        $last = $adapter->fetchOrders($since, $first->nextCursor);

        $this->assertSame(['o-1:created', 'o-1:CANCELED'], array_map($adapter->pollingEventIdFor(...), $first->orders));
        $this->assertSame(['o-2:created', 'o-2:APPROVED:PAID:NOT_FULFILLED'], array_map($adapter->pollingEventIdFor(...), $last->orders));
        $this->assertFalse($last->hasMore);

        [$one, $two] = $this->sent('/orders/search');
        $this->assertSame(['updatedDate' => ['$gte' => '2027-01-02T09:00:00.000Z']], $one['search']['filter']);
        $this->assertSame(['cursorPaging' => ['limit' => 100, 'cursor' => 'imlec-2']], $two['search']);
    }

    #[Test]
    public function a_rate_limit_answer_is_temporary(): void
    {
        $this->routes['/orders/search'] = Http::response([], 429);

        try {
            $this->adapter()->fetchOrders(now());
            $this->fail('429 yutuldu.');
        } catch (RequestException $e) {
            $this->assertSame(ErrorClass::RATE_LIMITED, $this->adapter()->classifyError($e));
        }
    }

    // ----------------------------------------------------------------- kargo

    #[Test]
    public function only_the_remaining_quantities_are_fulfilled(): void
    {
        $this->routes['/create-fulfillment'] = ['fulfillmentId' => 'f-9'];
        $this->routes['/fulfillments/orders/o-1'] = ['orderWithFulfillments' => ['fulfillments' => [
            ['id' => 'f-1', 'trackingInfo' => ['trackingNumber' => 'ESKI'], 'lineItems' => [['id' => 'l-1', 'quantity' => 1], ['id' => 'l-2', 'quantity' => 1]]],
        ]]];
        $this->routes['/ecom/v1/orders/o-1'] = ['order' => ['status' => 'APPROVED', 'fulfillmentStatus' => 'PARTIALLY_FULFILLED', 'lineItems' => [
            ['id' => 'l-1', 'quantity' => 3], ['id' => 'l-2', 'quantity' => 1],
        ]]];

        $result = $this->adapter()->pushFulfillment($this->fulfillment('0034 0434', 'DHL'));

        $this->assertSame('f-9', $result->data['external_id']);
        $this->assertSame([
            'lineItems' => [['id' => 'l-1', 'quantity' => 2]],
            'trackingInfo' => ['trackingNumber' => '0034 0434', 'shippingProvider' => 'dhl'],
        ], $this->sent('/create-fulfillment')[0]['fulfillment']);

        // Aynı takip numarası ikinci gönderi açmaz.
        $again = $this->adapter()->pushFulfillment($this->fulfillment('eski', 'Yurtiçi Kargo'));
        $this->assertTrue($again->data['already_shipped']);
        $this->assertCount(1, $this->sent('/create-fulfillment'));
    }

    #[Test]
    public function a_manually_fulfilled_order_is_not_fulfilled_again(): void
    {
        $this->routes['/ecom/v1/orders/o-1'] = ['order' => ['status' => 'APPROVED', 'fulfillmentStatus' => 'FULFILLED', 'lineItems' => [['id' => 'l-1', 'quantity' => 3]]]];

        $this->assertTrue($this->adapter()->pushFulfillment($this->fulfillment('X1', 'DHL'))->data['already_fulfilled']);
        $this->assertCount(1, Http::recorded());
    }

    #[Test]
    public function a_missing_order_permission_does_not_kill_the_connection(): void
    {
        $this->routes['/ecom/v1/orders/o-1'] = Http::response([], 403);

        $this->assertSame(ErrorClass::VALIDATION, $this->adapter()->pushFulfillment($this->fulfillment('X1', 'DHL'))->errorClass);
    }

    // -------------------------------------------------------------- bağlanma

    /** Uzun anahtar kesilmeden kasaya girer, ayarlarda ve günlükte görünmez. */
    #[Test]
    public function the_form_stores_a_long_key_only_in_the_vault(): void
    {
        $this->seed(ChannelTypeSeeder::class);
        $this->asSystem(fn () => ChannelType::query()->where('code', 'wix')->update(['is_active' => true]));

        $key = 'IST.'.str_repeat('a', 700);
        $rules = ChannelConnectForm::validationRules('wix');
        $this->assertTrue(validator(['wix_api_key' => $key, 'wix_site_id' => self::SITE, 'wix_currency' => 'EUR'], $rules)->passes());
        $this->assertTrue(validator(['wix_api_key' => $key, 'wix_site_id' => 'site', 'wix_currency' => 'euro'], $rules)->fails());
        // Öteki kanalların sınırı değişmedi.
        $this->assertSame(['required', 'string', 'max:255'], ChannelConnectForm::validationRules('trendyol')['api_key']);
        $this->assertArrayNotHasKey('max', ChannelConnectForm::present('wix')['secretFields'][0]);

        $tenant = (new CreateTenant)->run(name: 'Wix '.uniqid(), owner: User::factory()->create());
        $connection = $this->asTenant($tenant, fn (): ChannelConnection => app(ConnectChannel::class)->run(
            channelTypeCode: 'wix', label: 'Wix mağazam', storeUrl: null,
            secrets: ['wix_api_key' => $key],
            settings: ['wix_site_id' => self::SITE, 'wix_currency' => 'EUR'],
            accountId: self::SITE,
        ));

        $this->assertSame('active', $connection->status);
        $this->assertSame(self::SITE, $connection->external_account_id);
        $this->assertStringNotContainsString('IST.', (string) json_encode($connection->settings));
        $this->assertSame($key, $this->asTenant($tenant, fn () => app(CredentialVault::class)->read($connection))['wix_api_key']);
        $this->assertGreaterThan(0, DB::table('api_calls')->count());
        $this->assertStringNotContainsString($key, (string) json_encode(DB::table('api_calls')->get()));
    }

    #[Test]
    public function a_failed_form_does_not_flash_the_key_to_the_session(): void
    {
        $this->seed(ChannelTypeSeeder::class);
        $this->asSystem(fn () => ChannelType::query()->where('code', 'wix')->update(['is_active' => true]));

        $user = User::factory()->create();
        $tenant = (new CreateTenant)->run(name: 'Wix '.uniqid(), owner: $user);

        $this->actingAs($user)->withSession(['tenant_id' => $tenant->id])
            ->post('/channels', ['channel_type_code' => 'wix', 'label' => 'Wix', 'wix_api_key' => 'IST.gizli', 'wix_site_id' => 'bozuk', 'wix_currency' => 'EUR'])
            ->assertSessionHasErrors('wix_site_id');

        $this->assertSame('bozuk', session()->getOldInput('wix_site_id'));
        $this->assertNull(session()->getOldInput('wix_api_key'));
    }

    /** Kanal KAPALI doğar; yazılmamış yetenek ilan edilmez. */
    #[Test]
    public function the_channel_is_born_closed_and_declares_only_what_exists(): void
    {
        $this->seed(ChannelTypeSeeder::class);

        $type = ChannelType::query()->where('code', 'wix')->firstOrFail();
        $this->assertFalse((bool) $type->is_active);
        $this->assertFalse((bool) $type->supports_webhooks);
        $this->assertSame(2, $type->rate_limit_profile['requests_per_second']);

        $adapter = $this->adapter();
        $this->assertNotInstanceOf(SupportsCatalog::class, $adapter);
        $this->assertNotInstanceOf(SupportsApprovalWorkflow::class, $adapter);
        $this->assertNotInstanceOf(SupportsTokenRefresh::class, $adapter);
        $this->assertFalse($adapter->verifyWebhookSignature('{}', ['x' => 'y']));
    }

    // ------------------------------------------------------------- yardımcılar

    /** @return list<Request> */
    private function sent(string $fragment): array
    {
        return collect(Http::recorded())->map(fn (array $pair): Request => $pair[0])
            ->filter(fn (Request $r): bool => str_contains($r->url(), $fragment))->values()->all();
    }

    /** @param array<string, int> $quantities */
    private function pushInventory(array $quantities)
    {
        $items = $operations = [];

        foreach ($quantities as $variant => $quantity) {
            $operations[] = $this->operation(count($operations));
            $items[] = new InventoryPushItem('l', self::PRODUCT.':'.$variant, 'SKU', $quantity, 1);
        }

        return $this->adapter()->pushInventory(new InventoryPushBatch('c', $items, $operations));
    }

    /** @param array<string, string> $prices */
    private function pushPrices(array $prices)
    {
        $items = $operations = [];

        foreach ($prices as $variant => $price) {
            $operations[] = $this->operation(count($operations));
            $items[] = ['listing_id' => 'l', 'external_id' => self::PRODUCT.':'.$variant, 'price' => $price, 'compare_at_price' => null, 'version' => 1];
        }

        return $this->adapter()->pushPrices(new PricePushBatch('c', $items, $operations));
    }

    private function operation(int $index): SyncOperation
    {
        return (new SyncOperation)->forceFill(['id' => 'op-'.$index]);
    }

    private function listing(string $variant): Listing
    {
        return (new Listing)->forceFill(['external_id' => self::PRODUCT.':'.$variant]);
    }

    private function fulfillment(string $tracking, string $carrier): Fulfillment
    {
        $fulfillment = (new Fulfillment)->forceFill(['tracking_number' => $tracking, 'carrier' => $carrier]);

        return $fulfillment->setRelation('order', (new Order)->forceFill(['external_id' => 'o-1']));
    }

    /** @return array<string, mixed> */
    private function stock(string $id, string $variant, int $quantity, string $revision = '1'): array
    {
        return ['id' => $id, 'revision' => $revision, 'productId' => self::PRODUCT, 'variantId' => $variant, 'locationId' => self::LOCATION, 'trackQuantity' => true, 'quantity' => $quantity];
    }

    /**
     * @param  array<string, bool>  $outcome
     * @return array<string, mixed>
     */
    private function bulk(array $outcome): array
    {
        $results = [];

        foreach ($outcome as $id => $success) {
            $results[] = ['itemMetadata' => ['id' => $id, 'success' => $success, ...($success ? [] : ['error' => ['code' => 'REVISION_MISMATCH', 'description' => 'changed']])]];
        }

        return ['results' => $results];
    }

    /** @return array<string, mixed> */
    private function variant(string $id, string $sku, string $color): array
    {
        return [
            'variantId' => $id, 'sku' => $sku, 'visible' => true,
            'optionChoices' => [['optionChoiceNames' => ['optionName' => 'Renk', 'choiceName' => $color]]],
            'price' => ['actualPrice' => ['amount' => '19.9']],
            'productData' => ['productId' => self::PRODUCT, 'name' => 'Tişört', 'visible' => true, 'currency' => 'EUR'],
        ];
    }

    /** @return array<string, mixed> */
    private function product(): array
    {
        $choice = static fn (string $name): array => [['optionChoiceIds' => ['optionId' => 'opt-1', 'choiceId' => 'ch-'.$name], 'optionChoiceNames' => ['optionName' => 'Renk', 'choiceName' => $name, 'renderType' => 'TEXT_CHOICES']]];

        return [
            'id' => self::PRODUCT, 'revision' => '12', 'currency' => 'EUR', 'variantSummary' => ['variantCount' => 2],
            'options' => [['id' => 'opt-1', 'name' => 'Renk', 'key' => 'Renk', 'optionRenderType' => 'TEXT_CHOICES', 'choicesSettings' => ['choices' => [
                ['choiceId' => 'ch-Kırmızı', 'choiceType' => 'CHOICE_TEXT', 'key' => 'Kırmızı', 'name' => 'Kırmızı', 'inStock' => true, 'visible' => true, 'linkedMedia' => []],
                ['choiceId' => 'ch-Mavi', 'choiceType' => 'CHOICE_TEXT', 'key' => 'Mavi', 'name' => 'Mavi', 'inStock' => true, 'visible' => true, 'linkedMedia' => []],
            ]]]],
            'variantsInfo' => ['variants' => [
                ['id' => self::RED, 'visible' => true, 'sku' => 'TSH-K', 'choices' => $choice('Kırmızı'), 'price' => ['actualPrice' => ['amount' => '19.9'], 'compareAtPrice' => ['amount' => '30.00']], 'revenueDetails' => ['cost' => ['amount' => '8.50'], 'profit' => ['amount' => '11.40']], 'physicalProperties' => ['weight' => 0.4], 'inventoryStatus' => ['inStock' => true]],
                ['id' => self::BLUE, 'visible' => false, 'sku' => 'TSH-M', 'choices' => $choice('Mavi'), 'price' => ['actualPrice' => ['amount' => '21.5']], 'physicalProperties' => []],
            ]],
        ];
    }

    private function adapter(string $currency = 'EUR'): WixAdapter
    {
        $this->asSystem(fn (): ChannelType => ChannelType::query()->firstOrCreate(
            ['code' => 'wix'],
            ['name' => 'Wix', 'kind' => 'storefront', 'adapter_class' => WixAdapter::class, 'supports_webhooks' => false, 'is_active' => true],
        ));

        $tenant = (new CreateTenant)->run(name: 'Wix '.uniqid(), owner: User::factory()->create());

        return $this->asTenant($tenant, function () use ($currency): WixAdapter {
            $connection = ChannelConnection::factory()->create([
                'channel_type_code' => 'wix', 'external_account_id' => 'wix-'.uniqid(), 'status' => 'active',
                'settings' => [WixAdapter::SITE_ID_KEY => self::SITE, WixAdapter::CURRENCY_KEY => $currency],
            ]);

            app(CredentialVault::class)->store($connection, [WixAdapter::API_KEY_SECRET => 'IST.anahtar']);

            return new WixAdapter($connection, new ChannelHttpClient($connection, app(CredentialVault::class), app(PayloadRedactor::class)));
        });
    }
}
