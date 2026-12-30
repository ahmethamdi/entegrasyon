<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Identity\Enums\Permission;
use App\Domain\Inventory\Support\StockForecast;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Stok bitiş tahmini — kaç gün sonra biter, ne kadar sipariş verilmeli.
 * Salt okunur; hesap StockForecast'ta. `?format=csv` tedarikçiye
 * gönderilecek sipariş listesini indirir (yalnız önerisi olan satırlar).
 */
final class StockForecastController extends Controller
{
    public function index(Request $request, StockForecast $forecast): InertiaResponse|StreamedResponse
    {
        $days = (int) $request->integer('days', 30);
        $days = in_array($days, StockForecast::WINDOWS, true) ? $days : 30;
        $lead = max(0, min(180, (int) $request->integer('lead', 7)));
        $cover = max(1, min(365, (int) $request->integer('cover', 30)));

        $report = $forecast->build($days, $lead, $cover);

        // Alış maliyeti finans bilgisidir: depo rolü tahmini görür, maliyeti görmez.
        $finance = $request->attributes->get('tenant_role')?->allows(Permission::FINANCE_VIEW) ?? false;

        if (! $finance) {
            $report['order_value'] = null;
            $report['items'] = array_map(fn (array $i): array => ['cost' => null, 'suggest_cost' => null] + $i, $report['items']);
        }

        if ($request->string('format')->toString() === 'csv') {
            return $this->csv($report);
        }

        return Inertia::render('Reports/StockForecast', [
            'filters' => ['days' => $days, 'lead' => $lead, 'cover' => $cover],
            'windows' => StockForecast::WINDOWS,
            'report' => $report,
            'maxRows' => StockForecast::MAX_ROWS,
            'showCost' => $finance,
        ]);
    }

    /** @param  array<string, mixed>  $report */
    private function csv(array $report): StreamedResponse
    {
        $name = 'stok-siparis-'.$report['to'].'.csv';

        return response()->streamDownload(function () use ($report): void {
            $out = fopen('php://output', 'wb');
            fwrite($out, "\xEF\xBB\xBF");   // Excel Türkçe karakterleri doğru açsın
            fputcsv($out, [__('Ürün'), 'SKU', __('Barkod'), __('Eldeki stok'), __('Günlük satış'), __('Kalan gün'), __('Önerilen sipariş'), __('Birim maliyet')], ';');

            foreach ($report['items'] as $item) {
                if ($item['suggest'] <= 0) {
                    continue;
                }

                fputcsv($out, [
                    $item['title'], $item['sku'], $item['barcode'], $item['available'],
                    str_replace('.', ',', (string) $item['daily']), $item['days_left'], $item['suggest'],
                    $item['cost'] !== null ? str_replace('.', ',', $item['cost']) : '',
                ], ';');
            }

            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
