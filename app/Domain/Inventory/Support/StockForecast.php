<?php

declare(strict_types=1);

namespace App\Domain\Inventory\Support;

use App\Domain\Inventory\Actions\ApplyMovement;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Stok bitiş tahmini — "bu ürün kaç gün sonra biter, ne kadar sipariş
 * vermeliyim". SALT OKUNUR: stok, ilan ya da kanal değişmez.
 *
 * Satış hızı stok HAREKETLERİNDEN okunur, sipariş satırından değil:
 *   net satış = −Σ on_hand_delta (SALE + CANCELLATION + RETURN), pencere içinde
 * Satışın zamanı bağlı siparişin `placed_at`'idir (yoksa hareket zamanı).
 * Böylece set (bundle) satışı bileşenlerin hızına girer (IngestChannelOrder
 * set satışını bileşen hareketi olarak yazar), iptal ve iade satıştan düşer.
 * Set varyantının kendi stoğu yoktur; listede yalnız standart varyant vardır.
 *
 * Gün sayısı pencereden kısa ömürlü varyantta varyantın yaşıdır (eklenme ya
 * da ilk satış, hangisi önceyse): 5 günlük ürünün 10 satışı günde 2'dir.
 *
 * Eldeki stok aktif depoların `available` toplamıdır (rezerve düşülmüş).
 */
final class StockForecast
{
    public const WINDOWS = [14, 30, 60, 90];

    public const MAX_ROWS = 500;

    /** Kritik eşiğin üstünde "yakında" sayılan ek gün. */
    public const SOON_MARGIN_DAYS = 14;

    public const STATUS_OUT = 'out';

    public const STATUS_CRITICAL = 'critical';

    public const STATUS_SOON = 'soon';

    public const STATUS_OK = 'ok';

    /**
     * @param  int  $days  satış hızının ölçüldüğü pencere (WINDOWS)
     * @param  int  $leadDays  tedarik süresi: siparişten stoğa giriş
     * @param  int  $coverDays  sipariş gelince stoğun kaç gün yetmesi isteniyor
     * @return array<string, mixed>
     */
    public function build(int $days, int $leadDays, int $coverDays, ?CarbonImmutable $now = null): array
    {
        $tenant = TenantContext::idOrFail();
        $now ??= CarbonImmutable::now('Europe/Istanbul');
        $from = $now->subDays($days);

        $tz = config('app.timezone');   // kolonlar uygulama saat diliminde saklanır

        $rows = DB::select(
            "WITH ev AS (
                -- Satışın zamanı SİPARİŞİN tarihidir, içe alınma anı değil: yeni
                -- bağlanan mağazanın eski siparişleri aynı gün içe alınır ve
                -- hareket zamanıyla sayılsaydı hız bir güne yığılırdı.
                SELECT m.variant_id, m.type, m.on_hand_delta,
                       CASE WHEN m.type = 'SALE' THEN COALESCE(o.placed_at, m.occurred_at) ELSE m.occurred_at END AS at
                  FROM inventory_movements m
                  LEFT JOIN order_lines ol
                         ON m.type = 'SALE' AND m.source_type IN ('order_line', ?) AND ol.id = m.source_id
                  LEFT JOIN orders o ON o.id = ol.order_id
                 WHERE m.tenant_id = ?
                   AND m.type IN ('SALE', 'CANCELLATION', 'RETURN')
            ), sold AS (
                SELECT variant_id,
                       -SUM(on_hand_delta) FILTER (WHERE at >= ? AND at <= ?) AS units,
                       MIN(at) FILTER (WHERE type = 'SALE') AS first_sale
                  FROM ev
                 GROUP BY variant_id
            ), stock AS (
                SELECT il.variant_id, SUM(il.available) AS available
                  FROM inventory_levels il
                  JOIN warehouses w ON w.id = il.warehouse_id AND w.is_active
                 WHERE il.tenant_id = ?
                 GROUP BY il.variant_id
            )
            SELECT v.id, v.sku, v.barcode, v.cost_price, v.created_at, p.title,
                   s.units, s.first_sale, COALESCE(st.available, 0) AS available
              FROM sold s
              JOIN variants v ON v.id = s.variant_id AND v.tenant_id = ? AND v.kind = 'standard'
              JOIN products p ON p.id = v.product_id
              LEFT JOIN stock st ON st.variant_id = v.id
             WHERE s.units > 0",
            [ApplyMovement::SOURCE_BUNDLE_COMPONENT, $tenant, $from->setTimezone($tz), $now->setTimezone($tz), $tenant, $tenant],
        );

        $items = [];

        foreach ($rows as $row) {
            // Gözlem başlangıcı: ürünün eklenmesi ya da ilk satışı, hangisi önceyse
            // (içe aktarılan üründe eski satışlar ürünün kaydından öncedir).
            $start = CarbonImmutable::parse($row->created_at, $tz);
            if ($row->first_sale !== null) {
                $start = $start->min(CarbonImmutable::parse($row->first_sale, $tz));
            }
            $observed = max(1, min($days, (int) ceil($start->diffInDays($now, true))));
            $rate = (int) $row->units / $observed;
            $available = (int) $row->available;
            $daysLeft = $available <= 0 ? 0.0 : $available / $rate;
            $suggest = max(0, (int) ceil($rate * ($leadDays + $coverDays) - max(0, $available)));

            $items[] = [
                'variant_id' => $row->id,
                'title' => $row->title,
                'sku' => $row->sku,
                'barcode' => $row->barcode,
                'sold' => (int) $row->units,
                'observed_days' => $observed,
                'daily' => round($rate, 2),
                'available' => $available,
                'days_left' => $available <= 0 ? 0 : (int) floor($daysLeft),
                'stockout_on' => $available <= 0 ? null : $now->addDays((int) floor($daysLeft))->toDateString(),
                'status' => $this->status($available, $daysLeft, $leadDays),
                'suggest' => $suggest,
                'cost' => $row->cost_price !== null ? (string) $row->cost_price : null,
                'suggest_cost' => $row->cost_price !== null ? round($suggest * (float) $row->cost_price, 2) : null,
            ];
        }

        usort($items, fn (array $a, array $b): int => [$a['available'] > 0, $a['days_left'], -$a['daily']] <=> [$b['available'] > 0, $b['days_left'], -$b['daily']]);

        $counts = array_fill_keys([self::STATUS_OUT, self::STATUS_CRITICAL, self::STATUS_SOON, self::STATUS_OK], 0);
        $orderValue = 0.0;
        $missingCost = 0;

        foreach ($items as $item) {
            $counts[$item['status']]++;

            if ($item['suggest'] > 0 && $item['status'] !== self::STATUS_OK) {
                $item['suggest_cost'] === null ? $missingCost++ : $orderValue += $item['suggest_cost'];
            }
        }

        return [
            'from' => $from->toDateString(),
            'to' => $now->toDateString(),
            'counts' => $counts,
            'total' => count($items),
            'order_value' => round($orderValue, 2),
            'order_value_missing_cost' => $missingCost,
            'truncated' => count($items) > self::MAX_ROWS,
            'items' => array_slice($items, 0, self::MAX_ROWS),
        ];
    }

    private function status(int $available, float $daysLeft, int $leadDays): string
    {
        return match (true) {
            $available <= 0 => self::STATUS_OUT,
            $daysLeft <= $leadDays => self::STATUS_CRITICAL,
            $daysLeft <= $leadDays + self::SOON_MARGIN_DAYS => self::STATUS_SOON,
            default => self::STATUS_OK,
        };
    }
}
