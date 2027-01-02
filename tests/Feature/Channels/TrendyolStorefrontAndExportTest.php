<?php

declare(strict_types=1);

namespace Tests\Feature\Channels;

use App\Domain\Catalog\Actions\ImportProductsFromChannel;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\Variant;
use App\Domain\Channels\Adapters\Trendyol\TrendyolAdapter;
use App\Domain\Channels\Adapters\Trendyol\TrendyolStorefront;
use App\Domain\Channels\Exceptions\ListingNotPublishable;
use App\Domain\Channels\Models\ChannelConnection;
use App\Domain\Channels\Registry\AdapterRegistry;
use App\Domain\Channels\Support\ChannelConnectForm;
use App\Domain\Fulfillment\Enums\FulfillmentReason;
use App\Domain\Fulfillment\Support\InvoiceDocuments;
use App\Domain\Identity\Models\Tenant;
use App\Domain\Identity\Models\User;
use App\Domain\Invoicing\Actions\MaybeAutoInvoice;
use App\Domain\Invoicing\Exceptions\InvoiceDataUnavailable;
use App\Domain\Invoicing\Models\Invoice;
use App\Domain\Invoicing\Models\InvoiceAccount;
use App\Domain\Messaging\Jobs\ProcessInboxMessage;
use App\Domain\Messaging\Models\InboxMessage;
use App\Domain\Orders\Enums\ExportType;
use App\Domain\Orders\Enums\OrderState;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Routing\OrderEventRouter;
use App\Domain\Orders\Support\PollChannelOrders;
use App\Domain\Sync\Models\Listing;
use App\Domain\Sync\Support\ChannelCurrency;
use App\Domain\Sync\Support\InventoryPushBatch;
use App\Domain\Sync\Support\InventoryPushItem;
use App\Domain\Sync\Support\ListingPayload;
use App\Domain\Sync\Support\PricePushBatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Invoicing\InvoicingFixtures;
use Tests\TestCase;

/**
 * Trendyol yurt dışı satış — docs/TRENDYOL-YURTDISI-NOTLARI.md.
 *
 * İki ayrı özellik, iki ayrı anahtar; ikisi de KAPALI doğar:
 *   · `services.trendyol.export_orders`: Türkiye hesabındaki mikro ihracat /
 *     aracılık siparişi tanınır ve yurt içi faturası kesilmez.
 *   · `services.trendyol.storefronts`: bağlanma formunda ülke mağazası.
 *
 * Dosyanın ilk bölümü MEVCUT BAĞLANTILARIN DEĞİŞMEDİĞİNİ kanıtlar.
 */
final class TrendyolStorefrontAndExportTest extends TestCase
{
    use InvoicingFixtures;
    use RefreshDatabase;

    // ─────────────────────────────── mevcut bağlantı değişmez (kapalı hâl)

    #[Test]
    public function both_features_are_born_closed(): void
    {
        // `.env` ikinci savunma olarak mutasyonu gizlemesin: dosya okunur.
        $source = (string) file_get_contents(config_path('services.php'));

        $this->assertStringContainsString("env('TRENDYOL_EXPORT_ORDERS', false)", $source);
        $this->assertStringContainsString("env('TRENDYOL_STOREFRONTS', false)", $source);
    }

    /** Bayraklı paketin kanonik yükü, bayraksızınkiyle BİREBİR aynı. */
    #[Test]
    public function with_the_switch_off_an_export_package_is_parsed_exactly_as_before(): void
    {
        [$tenant] = $this->trendyolOrder();

        $plain = $this->parse($tenant, $this->trendyolPackage());
        $export = $this->parse($tenant, $this->exportPackage(['micro' => true, 'is4P' => true, '3pByTrendyol' => true]));

        $this->assertSame($plain, $export);
        $this->assertSame([
            'type', 'external_number', 'status', 'financial_status', 'returns_restocked_via_claims',
            'currency', 'subtotal', 'shipping_total', 'tax_total', 'grand_total', 'lines', 'customer_ref',
        ], array_keys($export));
    }

    #[Test]
    public function with_the_switch_off_the_polled_body_and_invoice_draft_are_unchanged(): void
    {
        [$tenant, , $order] = $this->trendyolOrder();
        $package = $this->exportPackage(['micro' => true]);
        $this->fakeApis(['package' => $package]);

        $this->withAdapter($tenant, function (TrendyolAdapter $adapter) use ($package, $order): void {
            $this->assertEquals([$package], $adapter->fetchOrders(now()->subDay())->orders);
            $this->assertSame('TRY', $adapter->fetchInvoiceDraft($order)->currency);
        });
    }

    #[Test]
    public function an_existing_connection_sends_no_storefront_header_and_stays_in_lira(): void
    {
        config(['services.trendyol.storefronts' => true, 'services.trendyol.export_orders' => true]);
        [$tenant] = $this->trendyolOrder();
        $this->fakeTrendyol();

        $this->withAdapter($tenant, function (TrendyolAdapter $adapter): void {
            $this->assertSame('TRY', $adapter->channelCurrency());
            $adapter->healthCheck();
            $adapter->fetchOrders(now()->subDay());
            $adapter->pushInventory(new InventoryPushBatch('c', [new InventoryPushItem('l', 'B-1', 'S-1', 3, 1)]));

            $product = $adapter->fetchProductPage()->products[0];
            $this->assertSame('TRY', $product->currency);
            $this->assertTrue($product->overwritesExisting);
        });

        $this->assertCount(4, $this->sent);

        foreach ($this->sent as $request) {
            $this->assertFalse($request->hasHeader('storeFrontCode'), $request->url());
            $this->assertSame('777 - SelfIntegration', $request->header('User-Agent')[0]);
        }
    }

    #[Test]
    public function with_the_switch_off_the_form_neither_shows_nor_accepts_a_storefront(): void
    {
        $this->assertNotContains(TrendyolAdapter::STOREFRONT_KEY, array_column(ChannelConnectForm::present('trendyol')['identityFields'], 'name'));

        $connection = $this->connectFromPanel(['storefront_code' => 'SA']);

        $this->assertSame('123456', $connection->external_account_id);
        $this->assertArrayNotHasKey(TrendyolAdapter::STOREFRONT_KEY, $connection->settings);
    }

    // ─────────────────────────────────────────── yurt dışı siparişi tanıma

    /** @return array<string, array{0: array<string, mixed>, 1: ExportType|null}> */
    public static function exportFlags(): array
    {
        return [
            'mikro ihracat' => [['micro' => true], ExportType::MICRO_EXPORT],
            'yurt dışı aracılığı' => [['is4P' => true], ExportType::CHANNEL_INTERMEDIARY],
            'ihracat ortaklığı' => [['3pByTrendyol' => true, 'micro' => false], ExportType::EXPORT_PARTNER],
            'aracılık mikrodan önce' => [['is4P' => true, 'micro' => true], ExportType::CHANNEL_INTERMEDIARY],
            // Belge: micro, ülke kodundan BAĞIMSIZDIR.
            'yabancı ülke ama bayrak yok' => [['micro' => false], null],
            'bayraklar hiç yok' => [[], null],
        ];
    }

    /** @param array<string, mixed> $flags */
    #[Test]
    #[DataProvider('exportFlags')]
    public function the_export_type_comes_only_from_the_channel_flags(array $flags, ?ExportType $expected): void
    {
        config(['services.trendyol.export_orders' => true]);
        [$tenant] = $this->trendyolOrder();

        $payload = $this->parse($tenant, $this->exportPackage($flags));

        $this->assertSame($expected?->value, $payload['export_type'] ?? null);
        $this->assertSame('SA', $payload['destination_country']);
    }

    /**
     * Gerçek zincir: yoklama → gelen kutusu (adres MASKELENİR) → sipariş.
     * Ülke yalnız adresteyse maskelemeden önce dışarı kopyalanmış olmalı.
     */
    #[Test]
    public function a_polled_micro_export_order_keeps_type_country_and_currency(): void
    {
        config(['services.trendyol.export_orders' => true]);
        [$tenant] = $this->trendyolOrder();

        $package = [
            ...$this->exportPackage(['micro' => true, 'currencyCode' => 'SAR']),
            'shipmentPackageId' => 9100,
            'shipmentAddress' => ['fullAddress' => 'King Fahd Rd 1 Riyadh', 'countryCode' => 'sa'],
        ];
        unset($package['orderCountryCode']);

        $this->pollAndProcess($tenant, [$package]);

        $order = $this->order($tenant, '9100');

        $this->assertSame(ExportType::MICRO_EXPORT, $order->exportType());
        $this->assertSame('SA', $order->destination_country);
        $this->assertSame('SAR', $order->currency);

        $inbox = $this->asTenant($tenant, fn (): InboxMessage => InboxMessage::query()->sole());
        $this->assertStringNotContainsString('King Fahd', (string) json_encode($inbox->payload));
    }

    /** Ülke ilk olayda boş gelebilir; sonraki doldurur, boş olay SİLMEZ. */
    #[Test]
    public function a_later_event_fills_the_country_and_an_empty_one_does_not_erase_it(): void
    {
        config(['services.trendyol.export_orders' => true]);
        [$tenant] = $this->trendyolOrder();
        $base = ['shipmentPackageId' => 9100];

        $this->pollAndProcess($tenant, [[...$this->trendyolPackage(), ...$base]]);
        $this->assertFalse($this->order($tenant, '9100')->isExport());

        $this->pollAndProcess($tenant, [[...$this->exportPackage(['micro' => true]), ...$base, 'shipmentPackageStatus' => 'Picking']]);
        $this->assertSame('SA', $this->order($tenant, '9100')->destination_country);
        $this->assertTrue($this->order($tenant, '9100')->isExport());

        $this->pollAndProcess($tenant, [[...$this->trendyolPackage(), ...$base, 'shipmentPackageStatus' => 'Invoiced']]);
        $order = $this->order($tenant, '9100');
        $this->assertSame('Invoiced', $order->status);
        $this->assertSame('SA', $order->destination_country);
        $this->assertTrue($order->isExport());
    }

    // ─────────────────────────────────────────────────── fatura koruması

    /** Sipariş kaydı bayraksız olsa da (ayar sonradan açıldı) canlı paket durdurur. */
    #[Test]
    public function the_invoice_draft_is_refused_for_a_live_export_package(): void
    {
        config(['services.trendyol.export_orders' => true]);
        [$tenant, , $order] = $this->trendyolOrder();
        $this->fakeApis(['package' => $this->exportPackage(['micro' => true])]);

        $this->expectException(InvoiceDataUnavailable::class);
        $this->expectExceptionMessage('301');

        $this->withAdapter($tenant, fn (TrendyolAdapter $adapter) => $adapter->fetchInvoiceDraft($order));
    }

    #[Test]
    public function a_domestic_package_is_still_invoiced_with_the_switch_on(): void
    {
        config(['services.trendyol.export_orders' => true]);
        [$tenant, , $order] = $this->trendyolOrder();
        $this->fakeApis();

        $draft = $this->withAdapter($tenant, fn (TrendyolAdapter $adapter) => $adapter->fetchInvoiceDraft($order));

        $this->assertSame('Ayşe Yılmaz', $draft->buyer->name);
    }

    #[Test]
    public function automatic_invoicing_skips_only_the_export_order(): void
    {
        Queue::fake();
        [$tenant, , $order] = $this->trendyolOrder();
        $this->parasutAccount($tenant, ['settings' => [
            'companies' => [['id' => self::COMPANY, 'name' => 'Örnek Ticaret']],
            InvoiceAccount::SETTING_AUTO_ISSUE => InvoiceAccount::AUTO_SHIPPED,
            InvoiceAccount::SETTING_AUTO_ISSUE_SINCE => now()->subYears(2)->toIso8601String(),
        ]]);

        $run = fn () => $this->asTenant($tenant, fn () => app(MaybeAutoInvoice::class)->run(
            Order::query()->findOrFail($order->id),
            MaybeAutoInvoice::STAGE_SHIPPED,
        ));

        $this->markExport($tenant, $order, ExportType::MICRO_EXPORT->value);
        $this->assertNull($run());
        $this->assertSame(0, $this->invoiceCount($tenant));

        // Ön koşul kanıtı: engel kalkınca AYNI sipariş faturalanır.
        $this->markExport($tenant, $order, null);
        $this->assertNotNull($run());
        $this->assertSame(1, $this->invoiceCount($tenant));
    }

    #[Test]
    public function the_invoice_button_and_bulk_action_refuse_an_export_order(): void
    {
        Queue::fake();
        [$tenant, $user, $order] = $this->trendyolOrder();
        $account = $this->parasutAccount($tenant);
        $this->markExport($tenant, $order, ExportType::CHANNEL_INTERMEDIARY->value);

        $this->actingAs($user)->post("/orders/{$order->id}/invoice")
            ->assertSessionHasErrors(['invoice' => ExportType::CHANNEL_INTERMEDIARY->invoiceNotice()]);

        $this->asTenant($tenant, fn () => $order->forceFill(['state' => OrderState::AWAITING_SHIPMENT->value])->save());
        $decision = $this->asTenant($tenant, fn () => app(InvoiceDocuments::class)->issue(
            Order::query()->with('connection.channelType')->findOrFail($order->id),
            $account,
            null,
        ));

        $this->assertSame(FulfillmentReason::EXPORT_INVOICE_MANUAL, $decision->reason);
        $this->assertSame(0, $this->invoiceCount($tenant));
    }

    #[Test]
    public function the_order_screens_show_the_export_badge_and_invoice_warning(): void
    {
        [$tenant, $user, $order] = $this->trendyolOrder();

        $this->actingAs($user)->get("/orders/{$order->id}")
            ->assertInertia(fn ($page) => $page->where('order.export', null));

        $this->markExport($tenant, $order, ExportType::MICRO_EXPORT->value, 'SA');

        $expected = ['label' => 'Mikro ihracat', 'country' => 'SA', 'notice' => ExportType::MICRO_EXPORT->invoiceNotice()];

        $this->actingAs($user)->get("/orders/{$order->id}")
            ->assertInertia(fn ($page) => $page->where('order.export', $expected));
        $this->actingAs($user)->get('/orders')
            ->assertInertia(fn ($page) => $page->where('rows.0.export', $expected));
    }

    // ───────────────────────────────────────────────────── ülke mağazası

    #[Test]
    public function the_form_rule_lists_exactly_the_supported_storefronts(): void
    {
        $this->assertSame(TrendyolStorefront::RULE, 'in:'.implode(',', array_column(TrendyolStorefront::cases(), 'value')));
        // Para birimi belgede yazmayan ülke sunulmaz.
        $this->assertNull(TrendyolStorefront::tryFrom('BG'));
    }

    #[Test]
    public function the_same_seller_connects_turkey_and_a_storefront_side_by_side(): void
    {
        config(['services.trendyol.storefronts' => true]);

        $field = collect(ChannelConnectForm::present('trendyol')['identityFields'])->firstWhere('name', TrendyolAdapter::STOREFRONT_KEY);
        $this->assertNotNull($field);
        $this->assertArrayNotHasKey('enabled_by', $field);

        $turkey = $this->connectFromPanel();
        $saudi = $this->connectFromPanel(['storefront_code' => 'SA', 'api_key' => 'anahtar-sa']);

        $this->assertSame('123456', $turkey->external_account_id);
        $this->assertSame('123456:SA', $saudi->external_account_id);
        $this->assertSame('123456', $saudi->settings[TrendyolAdapter::SELLER_ID_KEY]);
        $this->assertSame('SA', $saudi->settings[TrendyolAdapter::STOREFRONT_KEY]);
        $this->assertArrayNotHasKey(TrendyolAdapter::STOREFRONT_KEY, $turkey->refresh()->settings);
    }

    #[Test]
    public function an_unsupported_storefront_is_refused_by_the_form(): void
    {
        config(['services.trendyol.storefronts' => true]);
        [, $user] = $this->trendyolOrder();

        $this->actingAs($user)->post('/channels', [...$this->form(), 'storefront_code' => 'BG'])
            ->assertSessionHasErrors('storefront_code');
    }

    #[Test]
    public function every_storefront_request_carries_the_header_except_the_shared_taxonomy(): void
    {
        [$tenant] = $this->trendyolOrder();
        $this->useStorefront($tenant, 'SA');
        $this->fakeTrendyol();

        $this->withAdapter($tenant, function (TrendyolAdapter $adapter): void {
            $this->assertTrue($adapter->healthCheck()->healthy);
            $adapter->fetchOrders(now()->subDay());
            $adapter->pushInventory(new InventoryPushBatch('c', [new InventoryPushItem('l', 'B-1', 'S-1', 3, 1)]));
            $adapter->pushPrices(new PricePushBatch('c', [['external_id' => 'B-1', 'price' => '99.00']]));
            $adapter->fetchProductPage();
        });

        $this->assertCount(5, $this->sent);

        foreach ($this->sent as $request) {
            $this->assertSame(['SA'], $request->header('storeFrontCode'), $request->url());
            $this->assertSame('777 - SelfIntegration', $request->header('User-Agent')[0]);
        }

        $this->sent = [];
        $this->withAdapter($tenant, fn (TrendyolAdapter $adapter) => $adapter->fetchCategoryTree());

        $this->assertCount(1, $this->sent);
        $this->assertFalse($this->sent[0]->hasHeader('storeFrontCode'), 'Ortak kategori ağacı ülke başlığıyla çekildi.');
        $this->assertTrue($this->sent[0]->hasHeader('User-Agent'));
    }

    /** Başlıksız istek TR sayılır: tanınmayan kodda istek HİÇ atılmaz. */
    #[Test]
    public function an_unknown_stored_code_never_falls_back_to_turkey(): void
    {
        [$tenant] = $this->trendyolOrder();
        $this->useStorefront($tenant, 'XX');
        $this->fakeTrendyol();

        $this->withAdapter($tenant, function (TrendyolAdapter $adapter): void {
            $this->assertFalse($adapter->healthCheck()->healthy);

            try {
                $adapter->pushPrices(new PricePushBatch('c', [['external_id' => 'B-1', 'price' => '99.00']]));
                $this->fail('Tanınmayan ülke koduyla fiyat gönderildi.');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('XX', $e->getMessage());
            }
        });

        $this->assertSame([], $this->sent);
    }

    #[Test]
    public function a_lira_price_is_blocked_for_a_storefront_and_its_own_currency_passes(): void
    {
        [$tenant] = $this->trendyolOrder();
        $this->useStorefront($tenant, 'SA');

        $this->withAdapter($tenant, function (TrendyolAdapter $adapter): void {
            $this->assertSame('SAR', ChannelCurrency::of($adapter));

            $listing = Listing::factory()->create([
                'channel_connection_id' => ChannelConnection::query()->sole()->id,
                'variant_id' => Variant::query()->sole()->id,
            ]);

            $listing->variant->forceFill(['currency' => 'TRY'])->save();
            $this->assertNotNull($listing->refresh()->currencyMismatch(ChannelCurrency::of($adapter)));

            $listing->variant->forceFill(['currency' => 'SAR'])->save();
            $this->assertNull($listing->refresh()->currencyMismatch(ChannelCurrency::of($adapter)));
        });
    }

    #[Test]
    public function content_is_never_sent_to_a_storefront(): void
    {
        [$tenant] = $this->trendyolOrder();
        $this->useStorefront($tenant, 'DE');
        $this->fakeTrendyol();

        $this->withAdapter($tenant, function (TrendyolAdapter $adapter): void {
            $payload = (new \ReflectionClass(ListingPayload::class))->newInstanceWithoutConstructor();

            foreach (['createListing', 'updateListing'] as $method) {
                try {
                    $adapter->{$method}($payload);
                    $this->fail("{$method} ülke mağazasına içerik gönderdi.");
                } catch (ListingNotPublishable $e) {
                    $this->assertStringContainsString('ülke mağazası', $e->getMessage());
                }
            }
        });

        $this->assertSame([], $this->sent);
    }

    #[Test]
    public function a_storefront_order_is_foreign_and_falls_back_to_the_storefront_currency(): void
    {
        [$tenant, , $order] = $this->trendyolOrder();
        $this->useStorefront($tenant, 'SA');

        $package = $this->exportPackage();
        unset($package['currencyCode']);

        $payload = $this->parse($tenant, $package);

        $this->assertSame('SAR', $payload['currency']);
        $this->assertSame(ExportType::FOREIGN_STOREFRONT->value, $payload['export_type']);

        $this->fakeApis(['package' => $package]);
        $this->expectException(InvoiceDataUnavailable::class);
        $this->withAdapter($tenant, fn (TrendyolAdapter $adapter) => $adapter->fetchInvoiceDraft($order));
    }

    /** 99 SAR, TL katalog fiyatının üstüne 99 diye yazılsaydı her kanala yayılırdı. */
    #[Test]
    public function importing_a_storefront_links_an_existing_product_without_overwriting_it(): void
    {
        [$tenant] = $this->trendyolOrder();
        $this->useStorefront($tenant, 'SA');
        $this->fakeTrendyol();

        $this->asTenant($tenant, function () use ($tenant): void {
            $variant = Variant::query()->where('sku', 'KHV-1')->sole();
            $variant->forceFill(['price' => '450.00', 'currency' => 'TRY'])->save();
            $title = Product::query()->findOrFail($variant->product_id)->title;

            app(ImportProductsFromChannel::class)->run(ChannelConnection::query()->sole(), $tenant->defaultWarehouse()->id);

            $variant->refresh();
            $this->assertSame('450.00', (string) $variant->price);
            $this->assertSame($title, Product::query()->findOrFail($variant->product_id)->title);
            $this->assertSame('B-1', Listing::query()->where('variant_id', $variant->id)->sole()->external_id);

            $new = Variant::query()->where('sku', 'YENI-1')->sole();
            $this->assertSame('SAR', $new->currency);
            $this->assertSame('120.00', (string) $new->price);
        });
    }

    // ---------------------------------------------------------------- yardımcılar

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function exportPackage(array $overrides = []): array
    {
        return [
            ...$this->trendyolPackage(),
            'orderCountryCode' => 'SA',
            'shipmentAddress' => ['fullAddress' => 'King Fahd Rd 1 Riyadh', 'countryCode' => 'SA'],
            ...$overrides,
        ];
    }

    /**
     * @param  array<string, mixed>  $package
     * @return array<string, mixed>
     */
    private function parse(Tenant $tenant, array $package): array
    {
        return $this->withAdapter($tenant, fn (TrendyolAdapter $adapter): array => $adapter->parseOrderEvent(
            new InboxMessage(['payload' => $package, 'external_event_id' => '9001:Created']),
        )->payload);
    }

    private function withAdapter(Tenant $tenant, \Closure $callback): mixed
    {
        return $this->asTenant($tenant, function () use ($callback): mixed {
            $adapter = app(AdapterRegistry::class)->for(ChannelConnection::query()->with('channelType')->sole());
            $this->assertInstanceOf(TrendyolAdapter::class, $adapter);

            return $callback($adapter);
        });
    }

    private function useStorefront(Tenant $tenant, string $code): void
    {
        $this->asTenant($tenant, function () use ($code): void {
            $connection = ChannelConnection::query()->sole();
            $connection->forceFill(['settings' => [...$connection->settings, TrendyolAdapter::STOREFRONT_KEY => $code]])->save();
        });
    }

    private function markExport(Tenant $tenant, Order $order, ?string $type, ?string $country = null): void
    {
        $this->asTenant($tenant, fn () => $order->forceFill(['export_type' => $type, 'destination_country' => $country])->save());
    }

    private function invoiceCount(Tenant $tenant): int
    {
        return $this->asTenant($tenant, fn (): int => Invoice::query()->count());
    }

    private function order(Tenant $tenant, string $externalId): Order
    {
        return $this->asTenant($tenant, fn (): Order => Order::query()->where('external_id', $externalId)->sole());
    }

    /** @var list<array<string, mixed>> */
    private array $polled = [];

    private bool $pollFaked = false;

    /** @param list<array<string, mixed>> $packages */
    private function pollAndProcess(Tenant $tenant, array $packages): void
    {
        $this->polled = $packages;

        // `Http::fake` ikinci kez çağrılınca ilki kazanır; gövde istek
        // anında okunur.
        if (! $this->pollFaked) {
            $this->pollFaked = true;
            Http::fake(fn () => Http::response(['content' => $this->polled, 'totalPages' => 1]));
        }

        $this->asTenant($tenant, fn () => ChannelConnection::query()->sole()->forceFill(['status' => 'active', 'connected_at' => now()->setDate(2025, 1, 1)])->save());
        app(PollChannelOrders::class)->run();

        $ids = $this->asTenant($tenant, fn (): array => InboxMessage::query()->where('status', 'pending')->pluck('id')->all());

        foreach ($ids as $id) {
            (new ProcessInboxMessage($tenant->id, $id))->handle(app(OrderEventRouter::class));
        }
    }

    private function fakeTrendyol(): void
    {
        $this->sent = [];

        Http::fake(function (HttpRequest $request) {
            $this->sent[] = $request;

            return Http::response(match (true) {
                str_contains($request->url(), 'products/approved') => ['totalPages' => 1, 'content' => [
                    $this->remoteContent('C-1', 'B-1', 'KHV-1', 99),
                    $this->remoteContent('C-2', 'B-2', 'YENI-1', 120),
                ]],
                str_contains($request->url(), 'product-categories') => ['categories' => [['id' => 1, 'name' => 'Kahve', 'subCategories' => []]]],
                default => ['content' => [], 'totalPages' => 1, 'batchRequestId' => 'b-1'],
            });
        });
    }

    /** @return array<string, mixed> */
    private function remoteContent(string $contentId, string $barcode, string $sku, float $price): array
    {
        return [
            'contentId' => $contentId,
            'title' => 'Arabic Coffee '.$sku,
            'variants' => [[
                'barcode' => $barcode, 'stockCode' => $sku, 'onSale' => true,
                'stock' => ['quantity' => 4], 'price' => ['salePrice' => $price, 'listPrice' => $price],
            ]],
        ];
    }

    /** @return array<string, string> */
    private function form(): array
    {
        return [
            'channel_type_code' => 'trendyol', 'label' => 'Trendyol',
            'api_key' => 'anahtar', 'api_secret' => 'gizli', 'supplier_id' => '123456',
        ];
    }

    /** @var array{0: Tenant, 1: User}|null */
    private ?array $panel = null;

    /** @param array<string, string> $extra */
    private function connectFromPanel(array $extra = []): ChannelConnection
    {
        if ($this->panel === null) {
            [$tenant, $user] = $this->trendyolOrder();
            $this->panel = [$tenant, $user];
            Http::fake(['*' => Http::response([], 200)]);
        }

        [$tenant, $user] = $this->panel;

        $this->actingAs($user)->post('/channels', [...$this->form(), ...$extra])->assertSessionHasNoErrors();

        return $this->asTenant($tenant, fn (): ChannelConnection => ChannelConnection::query()
            ->where('external_account_id', 'like', '123456%')->orderByDesc('id')->firstOrFail());
    }
}
