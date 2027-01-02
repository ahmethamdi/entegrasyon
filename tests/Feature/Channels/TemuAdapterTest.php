<?php

declare(strict_types=1);

namespace Tests\Feature\Channels;

use App\Domain\Channels\Adapters\Temu\TemuAdapter;
use App\Domain\Channels\Adapters\Temu\TemuApiError;
use App\Domain\Channels\Adapters\Temu\TemuCountry;
use App\Domain\Channels\Adapters\Temu\TemuSignature;
use App\Domain\Channels\Contracts\SupportsBatchStatus;
use App\Domain\Channels\Contracts\SupportsTaxonomy;
use App\Domain\Channels\Models\ChannelConnection;
use App\Domain\Channels\Models\ChannelType;
use App\Domain\Channels\Support\ChannelConnectForm;
use App\Domain\Identity\Actions\CreateTenant;
use App\Domain\Identity\Models\Tenant;
use App\Domain\Identity\Models\User;
use App\Domain\Sync\Enums\ErrorClass;
use App\Domain\Sync\Models\Listing;
use App\Domain\Sync\Models\SyncOperation;
use App\Domain\Sync\Support\InventoryPushBatch;
use App\Domain\Sync\Support\InventoryPushItem;
use App\Domain\Sync\Support\PricePushBatch;
use Database\Seeders\ChannelTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\FakesTemu;
use Tests\TestCase;

/**
 * Temu: imza, sağlık, içe aktarma, stok, fiyat.
 *
 * Gerçek hesapla SINANMADI; gövdeler `partner-eu.temu.com` belgesinden
 * (2 Oca 2027, `docs/TEMU-API-NOTLARI.md`).
 */
final class TemuAdapterTest extends TestCase
{
    use FakesTemu;
    use RefreshDatabase;

    private const GOODS = '603050097881935';

    private const SKU_A = '51481625557677';

    private const SKU_B = '51481625557678';

    private Tenant $tenant;

    private ChannelConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeTemu();
        $this->tenant = (new CreateTenant)->run(name: 'Temu '.uniqid(), owner: User::factory()->create());
        $this->connection = $this->temuConnection($this->tenant);
    }

    // ─── kimlik ve imza ─────────────────────────────────────────────────

    /** Belgenin KENDİ örneği: kendi kodumuzun ürettiği beklenti hatayı iki tarafta birden yapardı. */
    #[Test]
    public function the_signature_matches_the_official_example(): void
    {
        $params = [
            'type' => 'bg.logistics.shipment.confirm',
            'app_key' => 'f9d5cc9313893a20d5aa85c654e8f503',
            'access_token' => '2nifvmpyymvypwmcms5ct4uqqudrwgpmzbcnmkt1jzjkuaf3x56iixym',
            'timestamp' => 1711009072,
            'data_type' => 'JSON',
            'sendType' => 0,
            'sendRequestList' => [[
                'orderSendInfoList' => [[
                    'quantity' => 1,
                    'orderSn' => '211-21905473070712792',
                    'parentOrderSn' => 'PO-211-21905452099192792',
                    'goodsId' => 601099548666279,
                    'skuId' => 17592352673534,
                ]],
                'carrierId' => '699272611',
                'trackingNumber' => '270324232756',
            ]],
            'sign' => 'yok sayılır',
        ];

        $this->assertSame('4CCF219942D4180C6DDA3CE36C1B838F', TemuSignature::sign($params, 'c7e0a1a63542be4de3cb5488f9fba8149e8fc290'));
    }

    #[Test]
    public function requests_are_signed_and_sent_to_the_eu_router(): void
    {
        $this->temu['bg.open.accesstoken.info.get'] = $this->token();

        $health = $this->adapter()->healthCheck();

        $this->assertTrue($health->healthy, (string) $health->message);
        $sent = $this->temuSent[0];
        $url = $sent['_url'];
        unset($sent['_url']);
        $this->assertSame('https://openapi-b-eu.temu.com/openapi/router', $url);
        $this->assertSame('temu-token-gizli-1', $sent['access_token']);
        $this->assertSame(TemuSignature::sign($sent, 'temu-app-secret-1'), $sent['sign']);
        $this->assertEqualsWithDelta(time(), $sent['timestamp'], 5);
        Http::assertSent(static fn ($r): bool => ! $r->hasHeader('Authorization'));
    }

    /** Token gövdede gider; istek günlüğüne açık düşmez. */
    #[Test]
    public function secrets_never_reach_the_request_log(): void
    {
        $this->temu['bg.open.accesstoken.info.get'] = $this->temuError(3000034, 'token temu-token-gizli-1 expired');
        $this->adapter()->healthCheck();

        $log = (string) json_encode(DB::table('api_calls')->get());

        $this->assertStringContainsString('accesstoken.info.get', $log);
        $this->assertStringNotContainsString('temu-token-gizli-1', $log);
        $this->assertStringNotContainsString('temu-app-key-1', $log);
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1: string}> */
    public static function unhealthyTokens(): iterable
    {
        yield 'yarı yönetilen mağaza' => [['mallType' => 1], 'yerel satıcı'];
        yield 'başka mağaza' => [['mallId' => 987654], '987654'];
        yield 'başka ülke' => [['regionId' => 76], 'ülke'];
        yield 'süresi dolmuş' => [['expiredTime' => 1], 'süresi dolmuş'];
        yield 'eksik izin' => [['apiScopeList' => ['bg.order.list.v2.get']], 'bg.local.goods.stock.edit'];
    }

    /** @param array<string, mixed> $override */
    #[Test]
    #[DataProvider('unhealthyTokens')]
    public function a_token_that_cannot_do_the_job_is_not_healthy(array $override, string $message): void
    {
        $this->temu['bg.open.accesstoken.info.get'] = [...$this->token(), ...$override];

        $health = $this->adapter()->healthCheck();

        $this->assertFalse($health->healthy);
        $this->assertStringContainsString($message, (string) $health->message);
    }

    /** Fiyat izni beyaz listeye bağlıdır; yokluğu bağlantıyı kapatmaz. */
    #[Test]
    public function a_missing_price_scope_does_not_block_the_connection(): void
    {
        $this->temu['bg.open.accesstoken.info.get'] = $this->token();
        $this->assertNotContains('bg.local.goods.priceorder.change.sku.price', $this->token()['apiScopeList']);

        $this->assertTrue($this->adapter()->healthCheck()->healthy);
    }

    #[Test]
    public function an_unknown_country_sends_nothing(): void
    {
        $adapter = $this->temuAdapter($this->temuConnection($this->tenant, [TemuAdapter::COUNTRY_KEY => 'CZ']));

        $this->assertFalse($adapter->healthCheck()->healthy);
        $this->assertSame([], $this->temuSent);
    }

    /** Hata HTTP 200 ile gelir; sınıfı koddan okunur. */
    #[Test]
    public function error_codes_decide_what_happens_next(): void
    {
        $adapter = $this->adapter();
        $class = static fn (int $code): ErrorClass => $adapter->classifyError(new TemuApiError('x', $code));

        $this->assertSame(ErrorClass::AUTHENTICATION, $class(3000001));
        $this->assertSame(ErrorClass::AUTHENTICATION, $class(3000034));
        $this->assertSame(ErrorClass::RATE_LIMITED, $class(4000004));
        $this->assertSame(ErrorClass::SERVER_ERROR, $class(3000011), 'Saat farkı kimlik hatası değil.');
        $this->assertSame(ErrorClass::SERVER_ERROR, $class(150010005));
        $this->assertSame(ErrorClass::VALIDATION, $class(3000021), 'Tek API izni yok diye devre açılmaz.');
        $this->assertSame(ErrorClass::VALIDATION, $class(150013002));
        $this->assertSame(ErrorClass::NETWORK, $adapter->classifyError(new ConnectionException('x')));
    }

    // ─── içe aktarma ────────────────────────────────────────────────────

    #[Test]
    public function import_maps_identity_price_stock_and_options(): void
    {
        $this->temu['bg.local.goods.sku.list.query'] = fn (array $b): array => [
            'pageNo' => $b['pageNo'],
            'total' => 101,
            'skuList' => $b['pageNo'] === 1 ? [
                $this->row(self::SKU_A, ['skuSn' => 'TS-RED-S', 'specList' => [['parentSpecName' => 'Renk', 'specName' => 'Kırmızı'], ['parentSpecName' => 'Beden', 'specName' => 'S']]]),
                $this->row(self::SKU_B, ['skuSn' => '', 'currency' => 'EUR', 'status4VO' => 3]),
            ] : [$this->row('77', ['skuSn' => 'SON'])],
        ];

        $page = $this->adapter()->fetchProductPage();

        $this->assertTrue($page->hasMore);
        $this->assertSame(1, $this->temuSent[0]['skuSearchType'], 'Taslak ve silinmiş ürün istenmez.');
        [$a, $b] = $page->products;
        $this->assertSame(self::SKU_A, $a->externalId);
        $this->assertSame(['external_id' => self::SKU_A, 'external_parent_id' => self::GOODS], $a->listingIdentity);
        $this->assertSame('TS-RED-S', $a->sku);
        $this->assertSame('199.90', $a->price);
        $this->assertSame('TRY', $a->currency);
        $this->assertSame(7, $a->quantity);
        $this->assertSame(['Renk' => 'Kırmızı', 'Beden' => 'S'], $a->options);
        $this->assertSame('active', $a->status);

        $this->assertSame('', $b->sku, 'SKU uydurulmaz; çekirdek atlar ve raporlar.');
        $this->assertNull($b->price, 'Başka para birimi kanonik fiyata yazılmaz.');
        $this->assertSame('inactive', $b->status);

        $last = $this->adapter()->fetchProductPage($page->nextCursor);
        $this->assertSame('SON', $last->products[0]->sku);
        $this->assertFalse($last->hasMore);
    }

    // ─── stok ───────────────────────────────────────────────────────────

    /** Aynı ürünün varyantları tek istekte, MUTLAK hedefle. */
    #[Test]
    public function stock_is_an_absolute_target_grouped_by_product(): void
    {
        $this->temu['bg.local.goods.stock.edit'] = fn (array $b): array => $this->stockOk($b);

        $result = $this->adapter()->pushInventory($this->stock([
            [self::SKU_A, self::GOODS, 10], [self::SKU_B, self::GOODS, 0], ['99', '55', 4],
        ]));

        $this->assertTrue($result->successful);
        $this->assertSame([], $result->failedOperations);
        $calls = $this->temuCalls('bg.local.goods.stock.edit');
        $this->assertCount(2, $calls);
        $this->assertSame((int) self::GOODS, $calls[0]['goodsId']);
        $this->assertSame([
            ['skuId' => (int) self::SKU_A, 'stockTarget' => 10],
            ['skuId' => (int) self::SKU_B, 'stockTarget' => 0],
        ], $calls[0]['skuStockTargetList']);
        $this->assertArrayNotHasKey('skuStockChangeList', $calls[0]);
        $this->assertArrayNotHasKey('requestUniqueKey', $calls[0], 'Zaman aşımından sonraki deneme reddedilirdi.');
    }

    /** Onaylanmayan, yanıtta olmayan, reddedilen ve kimliksiz kalem başarı sayılmaz. */
    #[Test]
    public function items_temu_does_not_confirm_fail_alone(): void
    {
        $this->temu['bg.local.goods.stock.edit'] = fn (array $b): array => match ((string) $b['goodsId']) {
            self::GOODS => ['skuStockEditStatusInfoList' => [
                ['skuId' => (int) self::SKU_A, 'stockEditStatus' => true],
                ['skuId' => (int) self::SKU_B, 'stockEditStatus' => false, 'errorMsg' => 'SKU kilitli'],
            ]],
            '55' => $this->temuError(150010003, 'Invalid Request Parameters'),
            default => $this->stockOk($b),
        };

        $batch = $this->stock([
            [self::SKU_A, self::GOODS, 1], [self::SKU_B, self::GOODS, 1], ['88', self::GOODS, 1],
            ['99', '55', 1], ['66', null, 1], ['77', '44', 1],
        ]);
        $result = $this->adapter()->pushInventory($batch);

        $ids = array_map(static fn (SyncOperation $o): string => $o->id, $batch->operations());
        $this->assertTrue($result->successful);
        $this->assertSame([$ids[1], $ids[2], $ids[3], $ids[4]], $this->inOrder($ids, $result->failedOperations));
        $this->assertStringContainsString('SKU kilitli', $result->failedOperations[$ids[1]]);
        $this->assertStringContainsString('Invalid Request', $result->failedOperations[$ids[3]]);
    }

    /** Geçici ve kimlik hatası kalemi öldürmez; parti yeniden denenir. */
    #[Test]
    public function a_temporary_error_is_raised_for_the_whole_batch(): void
    {
        $this->temu['bg.local.goods.stock.edit'] = $this->temuError(4000004);

        $this->expectException(TemuApiError::class);
        $this->adapter()->pushInventory($this->stock([[self::SKU_A, self::GOODS, 1]]));
    }

    #[Test]
    public function reconciliation_reads_stock_and_price_by_sku_id(): void
    {
        $this->temu['bg.local.goods.sku.list.query'] = [
            'total' => 3,
            'skuList' => [$this->row(self::SKU_A), $this->row(self::SKU_B, ['currency' => 'USD', 'stock' => 0]), $this->row('123')],
        ];
        $listings = [$this->listing(self::SKU_A), $this->listing(self::SKU_B), $this->listing('henuz-sku')];

        $this->assertSame([self::SKU_A => 7, self::SKU_B => 0], $this->adapter()->fetchInventory($listings)->quantitiesByExternalId);
        $this->assertSame([(int) self::SKU_A, (int) self::SKU_B], $this->temuSent[0]['skuIdList']);
        $this->assertSame([self::SKU_A => '199.90'], $this->adapter()->fetchPrices($listings)->pricesByExternalId);
    }

    // ─── fiyat ──────────────────────────────────────────────────────────

    #[Test]
    public function price_is_sent_as_base_price_in_the_store_currency(): void
    {
        $this->temu['bg.local.goods.priceorder.change.sku.price'] = [
            'successSkuList' => [(int) self::SKU_A],
            'failedSkuList' => [(int) self::SKU_B],
            'failedSkuReasonMap' => [self::SKU_B => 'Bekleyen fiyat görevi var'],
        ];

        [$batch, $ids] = $this->prices([self::SKU_A => '149.9', self::SKU_B => '99.00', 'sku-kimliksiz' => '5.00']);
        $result = $this->adapter()->pushPrices($batch);

        $call = $this->temuCalls('bg.local.goods.priceorder.change.sku.price')[0];
        $this->assertSame((int) self::GOODS, $call['goodsId']);
        $this->assertSame([
            ['skuId' => (int) self::SKU_A, 'newSupplierPrice' => ['amount' => '149.90', 'currency' => 'TRY']],
            ['skuId' => (int) self::SKU_B, 'newSupplierPrice' => ['amount' => '99.00', 'currency' => 'TRY']],
        ], $call['changeSkuPriceDTOList'][0]['skuChangePriceBaseDTOList']);
        $this->assertArrayNotHasKey($ids[0], $result->failedOperations);
        $this->assertStringContainsString('Bekleyen fiyat', $result->failedOperations[$ids[1]]);
        $this->assertArrayHasKey($ids[2], $result->failedOperations);
    }

    // ─── kayıt yerleri ──────────────────────────────────────────────────

    #[Test]
    public function the_channel_is_seeded_closed_and_unwritten_abilities_are_not_declared(): void
    {
        $adapter = $this->adapter();
        // Yeni kurulum: satır yokken tohumlanır.
        $this->asSystem(function (): void {
            $this->connection->forceDelete();
            ChannelType::query()->where('code', 'temu')->delete();
            (new ChannelTypeSeeder)->run();
        });

        $type = $this->asSystem(fn () => ChannelType::query()->findOrFail('temu'));
        $this->assertFalse($type->is_active);
        $this->assertNotContains('temu', ChannelType::UNVERIFIED_CODES);

        $this->assertNotInstanceOf(SupportsTaxonomy::class, $adapter);
        $this->assertNotInstanceOf(SupportsBatchStatus::class, $adapter);
        $this->assertFalse($adapter->verifyWebhookSignature('{}', []));
    }

    /** Form ülke listesi adaptörün tablosuyla aynı; her ülkenin birimi ve bölgesi var. */
    #[Test]
    public function the_form_offers_exactly_the_supported_countries(): void
    {
        $identity = collect(ChannelConnectForm::identityFields('temu'))->keyBy('name');

        $this->assertContains('in:'.implode(',', TemuCountry::codes()), $identity[TemuAdapter::COUNTRY_KEY]['rules']);
        $this->assertArrayHasKey(TemuAdapter::MALL_ID_KEY, $identity->all());
        $this->assertSame(['TRY', 203], [TemuCountry::currency('TR'), TemuCountry::regionId('TR')]);
        $this->assertSame(['EUR', 76], [TemuCountry::currency('DE'), TemuCountry::regionId('DE')]);
    }

    // ─── yardımcılar ────────────────────────────────────────────────────

    private function adapter(): TemuAdapter
    {
        return $this->temuAdapter($this->connection);
    }

    /** @return array<string, mixed> */
    private function token(): array
    {
        return [
            'expiredTime' => time() + 86400,
            'mallId' => (int) $this->connection->external_account_id,
            'mallType' => 100,
            'regionId' => 203,
            'apiScopeList' => [
                'bg.local.goods.sku.list.query', 'bg.local.goods.stock.edit', 'bg.order.list.v2.get', 'bg.order.amount.query',
                'bg.aftersales.parentaftersales.list.get', 'temu.aftersales.parentaftersales.detail.get',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function row(string $skuId, array $override = []): array
    {
        return [
            'goodsId' => (int) self::GOODS, 'skuId' => (int) $skuId, 'goodsName' => 'Basic Tişört', 'skuSn' => 'SKU-'.$skuId,
            'stock' => 7, 'price' => '199.9', 'currency' => 'TRY', 'status4VO' => 2, 'thumbUrl' => 'https://img.kwcdn.com/a.jpg', 'specList' => [],
            ...$override,
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function stockOk(array $body): array
    {
        return ['operateResult' => true, 'skuStockEditStatusInfoList' => array_map(
            static fn (array $s): array => ['skuId' => $s['skuId'], 'stockEditStatus' => true],
            $body['skuStockTargetList'],
        )];
    }

    /** @param list<array{0: string, 1: string|null, 2: int}> $rows */
    private function stock(array $rows): InventoryPushBatch
    {
        $items = [];
        $operations = [];

        foreach ($rows as $i => [$sku, $goods, $quantity]) {
            $items[] = new InventoryPushItem('l'.$i, $sku, 'S-'.$i, $quantity, 1, $goods);
            $operations[] = $this->operation();
        }

        return new InventoryPushBatch($this->connection->id, $items, $operations);
    }

    /**
     * @param  array<string, string>  $prices
     * @return array{0: PricePushBatch, 1: list<string>}
     */
    private function prices(array $prices): array
    {
        $items = [];
        $operations = [];

        foreach ($prices as $sku => $price) {
            $items[] = ['listing_id' => $this->listing((string) $sku)->id, 'external_id' => (string) $sku, 'price' => $price, 'compare_at_price' => null, 'version' => 1];
            $operations[] = $this->operation();
        }

        return [new PricePushBatch($this->connection->id, $items, $operations), array_map(static fn (SyncOperation $o): string => $o->id, $operations)];
    }

    private function operation(): SyncOperation
    {
        $operation = new SyncOperation;
        $operation->id = (string) Str::uuid7();

        return $operation;
    }

    private function listing(string $externalId): Listing
    {
        return $this->asTenant($this->tenant, fn () => Listing::factory()->create([
            'channel_connection_id' => $this->connection->id,
            'external_id' => $externalId,
            'external_parent_id' => self::GOODS,
        ]));
    }

    /**
     * @param  list<string>  $ids
     * @param  array<string, string>  $failed
     * @return list<string>
     */
    private function inOrder(array $ids, array $failed): array
    {
        return array_values(array_filter($ids, static fn (string $id): bool => isset($failed[$id])));
    }
}
