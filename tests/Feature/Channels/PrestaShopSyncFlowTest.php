<?php

declare(strict_types=1);

namespace Tests\Feature\Channels;

use App\Domain\Catalog\Actions\ImportProductsFromChannel;
use App\Domain\Catalog\Models\Variant;
use App\Domain\Channels\Adapters\PrestaShop\PrestaShopAdapter;
use App\Domain\Channels\Models\ChannelConnection;
use App\Domain\Channels\Models\ChannelType;
use App\Domain\Channels\Registry\AdapterRegistry;
use App\Domain\Channels\Support\ChannelConnectForm;
use App\Domain\Inventory\Enums\MovementType;
use App\Domain\Reconciliation\Enums\ReconciliationScope;
use App\Domain\Reconciliation\Models\ReconciliationItem;
use App\Domain\Reconciliation\Support\ReconcileActiveConnections;
use App\Domain\Sync\Actions\OpenSyncOperation;
use App\Domain\Sync\Enums\SyncDomain;
use App\Domain\Sync\Enums\SyncOperationStatus;
use App\Domain\Sync\Jobs\PushInventory;
use App\Domain\Sync\Jobs\PushPrices;
use App\Domain\Sync\Models\Listing;
use App\Domain\Sync\Models\ListingSyncState;
use App\Domain\Sync\Models\SyncOperation;
use App\Domain\Sync\Support\InventoryBatchBuilder;
use App\Domain\Sync\Support\PriceBatchBuilder;
use App\Domain\Sync\Support\SyncResultRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\BuildsPrestaShopConnection;
use Tests\Support\Channels\FakePrestaShop;
use Tests\TestCase;

/** "Yazıldı" ≠ "çağrılıyor": gövdeler gerçek iş, mutabakat ve panel yolundan sürülür. */
final class PrestaShopSyncFlowTest extends TestCase
{
    use BuildsPrestaShopConnection;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPrestaShop();
    }

    #[Test]
    public function the_real_jobs_send_stock_and_price(): void
    {
        $variant = $this->variant('KUPA', '119.90');
        $this->move($variant, MovementType::IMPORT, 17);
        $listing = $this->listing($variant, '20');
        $this->shop->product(20, 'KUPA', 50, 99);

        $stock = $this->open($listing, SyncDomain::INVENTORY);
        (new PushInventory($stock->id, $this->tenant->id))->handle(app(InventoryBatchBuilder::class), app(SyncResultRecorder::class), app(AdapterRegistry::class));
        $price = $this->open($listing, SyncDomain::PRICE);
        (new PushPrices($price->id, $this->tenant->id))->handle(app(PriceBatchBuilder::class), app(SyncResultRecorder::class), app(AdapterRegistry::class));

        $this->assertSame('17', $this->shop->tables['stock_availables'][1020]['quantity']);
        $this->assertSame('99.916667', $this->shop->tables['products'][20]['price']);

        foreach ([$stock, $price] as $operation) {
            $this->assertSame(SyncOperationStatus::COMPLETED, $this->asTenant($this->tenant, fn () => $operation->fresh()->status));
        }
    }

    /** Mağazanın para birimi bizimkinden farklıysa rakam olduğu gibi gitmez. */
    #[Test]
    public function a_price_in_another_currency_is_not_sent(): void
    {
        $listing = $this->listing($this->variant('KUPA', '119.90'), '20');
        $this->shop->product(20, 'KUPA', 50);
        $this->shop->tables['currencies'][1]['iso_code'] = 'EUR';

        $price = $this->open($listing, SyncDomain::PRICE);
        (new PushPrices($price->id, $this->tenant->id))->handle(app(PriceBatchBuilder::class), app(SyncResultRecorder::class), app(AdapterRegistry::class));

        $this->assertSame([], $this->shop->writes);
    }

    #[Test]
    public function reconciliation_reads_both_stock_and_price(): void
    {
        $variant = $this->variant('KUPA', '119.90');
        $this->move($variant, MovementType::IMPORT, 18);
        $this->move($variant, MovementType::SALE, 1);
        $listing = $this->listing($variant, '20');
        $this->shop->product(20, 'KUPA', 50, 99);

        $this->asTenant($this->tenant, fn () => ListingSyncState::query()->updateOrCreate(
            ['listing_id' => $listing->id, 'domain' => SyncDomain::PRICE->value],
            ['desired_version' => 2, 'synced_version' => 1, 'status' => 'pending', 'last_requested_at' => now()->subHours(3)],
        ));

        foreach ([SyncDomain::INVENTORY, SyncDomain::PRICE] as $domain) {
            $this->assertSame(1, $this->asSystem(fn (): int => app(ReconcileActiveConnections::class)->sweep(ReconciliationScope::HOT, 50, $domain)));
        }

        $items = $this->asTenant($this->tenant, fn () => ReconciliationItem::query()->where('listing_id', $listing->id)->get());
        $this->assertCount(2, $items);
        $this->assertSame(99, (int) $items->pluck('remote_value.quantity')->filter()->first());
        $this->assertStringContainsString('60.00', (string) json_encode($items->pluck('remote_value')));
    }

    /** Aynı referanslı iki ürün iki ayrı varyanta bağlanır. */
    #[Test]
    public function import_binds_twins_to_separate_variants(): void
    {
        $this->shop->product(1, 'IKIZ', 10, 4);
        $this->shop->product(2, 'IKIZ', 10, 6);

        $this->asTenant($this->tenant, fn () => app(ImportProductsFromChannel::class)->run($this->connection->fresh(), $this->warehouseId()));

        $bound = $this->asTenant($this->tenant, fn () => Listing::query()->with('variant')->orderBy('external_id')->get());
        $this->assertSame(['1' => 'PRE-U1', '2' => 'PRE-U2'], $bound->pluck('variant.sku', 'external_id')->all());
        $this->assertSame([4, 6], $bound->map(fn (Listing $l): int => $this->available(Variant::query()->withoutGlobalScopes()->findOrFail($l->variant_id)))->all());
    }

    /** Form: adres `/api` köküne çevrilir, sonda `/api` yazılsa da tek hesap açılır. */
    #[Test]
    public function the_panel_connects_the_store_and_rebinds_the_same_account(): void
    {
        $this->asSystem(fn () => ChannelType::query()->where('code', 'prestashop')->update(['is_active' => true]));
        $this->asTenant($this->tenant, fn () => ChannelConnection::query()->delete());
        $user = $this->asSystem(fn () => $this->tenant->users()->firstOrFail());

        foreach (['https://Magaza.ornek.com/', 'magaza.ornek.com/api/'] as $url) {
            $this->actingAs($user)->post('/channels', [
                'channel_type_code' => 'prestashop', 'label' => 'PrestaShop', 'store_url' => $url,
                PrestaShopAdapter::KEY_SECRET => FakePrestaShop::KEY, PrestaShopAdapter::CANCEL_STATES_KEY => '15, 18',
            ])->assertSessionHasNoErrors();
        }

        $connections = $this->asTenant($this->tenant, fn () => ChannelConnection::query()->get());
        $this->assertCount(1, $connections);
        $this->assertSame(['magaza.ornek.com', 'active', 'https://magaza.ornek.com/api'],
            [$connections[0]->external_account_id, $connections[0]->status, $connections[0]->settings['base_url']]);
        $this->assertStringNotContainsString(FakePrestaShop::KEY, (string) json_encode($connections[0]->settings));
    }

    /** İç ağ adresi ve bozuk durum listesi form hatasıdır; öteki kanalların kökü değişmez. */
    #[Test]
    public function the_form_rejects_internal_addresses_and_malformed_lists(): void
    {
        $this->asSystem(fn () => ChannelType::query()->where('code', 'prestashop')->update(['is_active' => true]));
        $user = $this->asSystem(fn () => $this->tenant->users()->firstOrFail());
        $form = ['channel_type_code' => 'prestashop', 'label' => 'P', PrestaShopAdapter::KEY_SECRET => 'x'];

        $this->actingAs($user)->post('/channels', [...$form, 'store_url' => 'http://127.0.0.1/magaza'])->assertSessionHasErrors('store_url');
        $this->actingAs($user)->post('/channels', [...$form, 'store_url' => 'baska.ornek.com', PrestaShopAdapter::CANCEL_STATES_KEY => '15;DROP'])
            ->assertSessionHasErrors(PrestaShopAdapter::CANCEL_STATES_KEY);

        $this->assertSame('/wp-json/wc/v3', ChannelConnectForm::apiPath('woocommerce'));
        $this->assertSame([], $this->shop->calls);
    }

    private function open(Listing $listing, SyncDomain $domain): SyncOperation
    {
        return $this->asTenant($this->tenant, fn (): SyncOperation => app(OpenSyncOperation::class)->run($listing, $domain, eventVersion: 2));
    }
}
