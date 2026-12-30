<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Domain\Catalog\Models\Variant;
use App\Domain\Channels\Models\ChannelConnection;
use App\Domain\Identity\Actions\CreateTenant;
use App\Domain\Identity\Enums\TenantRole;
use App\Domain\Identity\Models\Tenant;
use App\Domain\Identity\Models\User;
use App\Domain\Inventory\Models\Warehouse;
use Carbon\CarbonImmutable;
use Database\Seeders\ChannelTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Stok bitiş tahmini — satış hızı hareketlerden, iptal/iade düşülür,
 * genç üründe gün sayısı ürünün yaşıdır, maliyet yalnız finans yetkisine.
 */
final class StockForecastTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $owner;

    private string $warehouse;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-30 12:00:00', 'Europe/Istanbul'));
        $this->seed(ChannelTypeSeeder::class);
        $this->owner = User::factory()->create();
        $this->tenant = (new CreateTenant)->run(name: 'Tahmin '.uniqid(), owner: $this->owner);
        $this->warehouse = $this->asTenant($this->tenant, fn (): string => Warehouse::factory()->create()->id);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /**
     * 30 günde 36 satış, 6 iade → net 30 = günde 1. Elde 5 → 5 gün kalır;
     * tedarik 7 gün olduğu için KRİTİK. Öneri: 1 × (7 + 30) − 5 = 32.
     */
    #[Test]
    public function rate_days_left_and_suggestion_follow_net_sales(): void
    {
        $v = $this->variant(createdDaysAgo: 120, cost: '12.50');
        $this->move($v, 'SALE', -36, daysAgo: 10);
        $this->move($v, 'RETURN', 6, daysAgo: 5);
        $this->move($v, 'SALE', -50, daysAgo: 45);       // pencere dışı
        $this->stock($v, 5);

        $item = $this->only($this->report());

        $this->assertSame(30, $item['sold']);
        $this->assertSame(1.0, (float) $item['daily']);
        $this->assertSame(5, $item['days_left']);
        $this->assertSame('critical', $item['status']);
        $this->assertSame(32, $item['suggest']);
        $this->assertSame(400.0, (float) $item['suggest_cost']);
    }

    /** 5 günlük üründe 10 satış günde 2'dir; 30 güne bölünmez. */
    #[Test]
    public function a_young_variant_is_measured_over_its_own_age(): void
    {
        $v = $this->variant(createdDaysAgo: 5);
        $this->move($v, 'SALE', -10, daysAgo: 2);
        $this->stock($v, 100);

        $item = $this->only($this->report());

        $this->assertSame(5, $item['observed_days']);
        $this->assertSame(2.0, (float) $item['daily']);
        $this->assertSame(50, $item['days_left']);
        $this->assertSame('ok', $item['status']);
    }

    /**
     * Yeni bağlanan mağaza: ürün bugün eklendi, 20 gün önceki siparişler
     * bugün içe alındı. Hız siparişin tarihinden ölçülür: 20 satış / 20 gün.
     */
    #[Test]
    public function imported_history_is_spread_over_order_dates_not_import_day(): void
    {
        $v = $this->variant(createdDaysAgo: 0);
        $connection = $this->asTenant($this->tenant, fn (): string => ChannelConnection::factory()->create(['status' => 'active'])->id);
        $order = (string) Str::uuid();
        DB::table('orders')->insert([
            'id' => $order, 'tenant_id' => $this->tenant->id, 'channel_connection_id' => $connection, 'external_id' => 'eski-1',
            'placed_at' => CarbonImmutable::now()->subDays(20), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $line = (string) Str::uuid();
        DB::table('order_lines')->insert([
            'id' => $line, 'tenant_id' => $this->tenant->id, 'order_id' => $order, 'external_line_id' => 'l1',
            'sku' => $v->sku, 'title' => 'x', 'quantity' => 20, 'variant_id' => $v->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('inventory_movements')->insert(['source_type' => 'order_line', 'source_id' => $line] + $this->row($this->tenant->id, $this->warehouse, $v->id, 'SALE', -20, 0));
        $this->stock($v, 10);

        $item = $this->only($this->report());

        $this->assertSame(20, $item['observed_days']);
        $this->assertSame(1.0, (float) $item['daily']);
        $this->assertSame(10, $item['days_left']);
    }

    /** Stoğu biten ürün en üstte, iptal edilen satışlar hıza girmez. */
    #[Test]
    public function out_of_stock_comes_first_and_cancellations_are_deducted(): void
    {
        $out = $this->variant(createdDaysAgo: 90);
        $this->move($out, 'SALE', -3, daysAgo: 3);
        $this->stock($out, 0);

        $cancelled = $this->variant(createdDaysAgo: 90);
        $this->move($cancelled, 'SALE', -4, daysAgo: 3);
        $this->move($cancelled, 'CANCELLATION', 4, daysAgo: 2);
        $this->stock($cancelled, 1);

        $report = $this->report();

        $this->assertSame(1, $report['total']);
        $this->assertSame('out', $report['items'][0]['status']);
        $this->assertSame($out->id, $report['items'][0]['variant_id']);
    }

    /** Başka kiracının hareketi görünmez. */
    #[Test]
    public function another_tenants_sales_are_invisible(): void
    {
        $stranger = (new CreateTenant)->run(name: 'Yabancı '.uniqid(), owner: User::factory()->create());
        $this->asTenant($stranger, function () use ($stranger): void {
            $v = Variant::factory()->create();
            $w = Warehouse::factory()->create()->id;
            DB::table('inventory_movements')->insert($this->row($stranger->id, $w, $v->id, 'SALE', -5, 1));
        });

        $this->assertSame(0, $this->report()['total']);
    }

    /** Depo üyesi tahmini görür ama alış maliyetini görmez; CSV yalnız önerisi olanı yazar. */
    #[Test]
    public function warehouse_sees_the_forecast_without_costs_and_csv_lists_orders(): void
    {
        $v = $this->variant(createdDaysAgo: 120, cost: '10.00');
        $this->move($v, 'SALE', -30, daysAgo: 3);
        $this->stock($v, 2);

        $member = User::factory()->create();
        $this->tenant->users()->attach($member->id, ['id' => (string) Str::uuid(), 'role' => TenantRole::WAREHOUSE->value, 'accepted_at' => now()]);

        $page = $this->actingAs($member)->get('/reports/stock-forecast')->assertOk()->viewData('page')['props'];
        $this->assertFalse($page['showCost']);
        $this->assertNull($page['report']['order_value']);
        $this->assertNull($page['report']['items'][0]['cost']);

        $csv = $this->actingAs($this->owner)->get('/reports/stock-forecast?format=csv')->assertOk()->streamedContent();
        $this->assertStringContainsString($v->sku, $csv);
        $this->assertStringContainsString(';2;1;2;35;10,00', $csv);   // stok 2, günde 1, 2 gün, 1 × (7 + 30) − 2 = 35
    }

    // ───────────────────────────────────────────── kurulum

    /** @return array<string, mixed> */
    private function report(): array
    {
        return $this->actingAs($this->owner)->get('/reports/stock-forecast')->assertOk()->viewData('page')['props']['report'];
    }

    /** @param  array<string, mixed>  $report */
    private function only(array $report): array
    {
        $this->assertSame(1, $report['total']);

        return $report['items'][0];
    }

    private function variant(int $createdDaysAgo, ?string $cost = null): Variant
    {
        return $this->asTenant($this->tenant, fn (): Variant => Variant::factory()->create([
            'cost_price' => $cost,
            'created_at' => CarbonImmutable::now()->subDays($createdDaysAgo),
        ]));
    }

    private function move(Variant $v, string $type, int $delta, int $daysAgo): void
    {
        DB::table('inventory_movements')->insert($this->row($this->tenant->id, $this->warehouse, $v->id, $type, $delta, $daysAgo));
    }

    /** @return array<string, mixed> */
    private function row(string $tenant, string $warehouse, string $variant, string $type, int $delta, int $daysAgo): array
    {
        $at = CarbonImmutable::now()->subDays($daysAgo);

        return [
            'id' => (string) Str::uuid(), 'tenant_id' => $tenant, 'warehouse_id' => $warehouse, 'variant_id' => $variant,
            'type' => $type, 'on_hand_delta' => $delta, 'reserved_delta' => 0, 'on_hand_after' => 0, 'reserved_after' => 0,
            'source_type' => 'test', 'idempotency_key' => 'k-'.Str::uuid(), 'occurred_at' => $at, 'created_at' => $at, 'updated_at' => $at,
        ];
    }

    private function stock(Variant $v, int $onHand): void
    {
        DB::table('inventory_levels')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'warehouse_id' => $this->warehouse,
            'variant_id' => $v->id, 'on_hand' => $onHand, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
