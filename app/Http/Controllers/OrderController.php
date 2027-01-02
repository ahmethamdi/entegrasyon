<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Billing\Exceptions\QuotaExceededException;
use App\Domain\Channels\Contracts\SupportsFulfillment;
use App\Domain\Channels\Contracts\SupportsInvoiceData;
use App\Domain\Channels\Contracts\SupportsShippingRecipient;
use App\Domain\Fulfillment\Enums\FulfillmentReason;
use App\Domain\Invoicing\Actions\RequestInvoice;
use App\Domain\Invoicing\Actions\RequestInvoiceCorrection;
use App\Domain\Invoicing\Contracts\ProvidesPdfContent;
use App\Domain\Invoicing\Exceptions\InvoiceCorrectionRefused;
use App\Domain\Invoicing\Exceptions\InvoiceDataUnavailable;
use App\Domain\Invoicing\Exceptions\InvoiceProviderException;
use App\Domain\Invoicing\Models\Invoice;
use App\Domain\Invoicing\Models\InvoiceAccount;
use App\Domain\Invoicing\Support\InvoicePdfResponse;
use App\Domain\Invoicing\Support\InvoiceProviders;
use App\Domain\Invoicing\Support\ReturnDraftBuilder;
use App\Domain\Orders\Actions\RecordPanelShipment;
use App\Domain\Orders\Models\Fulfillment;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderEvent;
use App\Domain\Orders\Models\OrderLine;
use App\Domain\Orders\Models\OrderRefund;
use App\Domain\Orders\Models\OrderRefundLine;
use App\Domain\Returns\Models\ReturnRequest;
use App\Domain\Shipping\Models\CarrierAccount;
use App\Domain\Shipping\Models\CarrierShipment;
use App\Support\Money\Money;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sipariş listesi — kullanıcının siparişi göreceği tek yer.
 *
 * Mimari Karar Dokümanı v2.2 · §13 · faz 1.6 · "Panelde sipariş listesi ve
 * fazla satış uyarısı", §17 · P0 · "Fazla satış ekranı".
 *
 * DEĞİŞMEZ KURAL — FAZLA SATIŞ GİZLENMEZ:
 *   OVERSOLD satırlar UYARIYLA listelenir (§4 · order_lines). Sipariş alımı
 *   fazla satışı bilinçli olarak KABUL EDER ve bakiyeyi negatife düşürür;
 *   satıcının bunu göreceği başka yer yoktur. Gizlemek, gönderilemeyecek bir
 *   siparişin kabul edildiğini satıcıdan saklamak demektir.
 *
 * DEĞİŞMEZ KURAL — EŞLEŞMEMİŞ SKU AYRI UYARIDIR:
 *   `variant_id` NULL olan satırın stoğu HİÇ düşülmez ve satır PENDING kalır.
 *   Bu fazla satıştan FARKLI bir sorundur: orada stok düşmüş ve eksik
 *   görünür, burada stoğa hiç dokunulmamıştır ve tablo "her şey yolunda" der.
 *
 * DEĞİŞMEZ KURAL — INERTIA'YA MODEL GÖNDERİLMEZ:
 *   Sipariş `customer_ref` taşır (§11 · maskelenmiş kişisel veri) ve bağlantı
 *   ilişkisi kimlik bilgisine açılır. Yalnızca görünen alanlar gider.
 *
 * SATIR SAYILARI TEK SORGUDA toplanır. Sipariş başına ilişki gezmek 50
 * satırlık bir listede 100 sorgu demekti; bu ekran her gün açılıyor.
 */
final class OrderController extends Controller
{
    private const PER_PAGE = 50;

    public function index(Request $request): InertiaResponse
    {
        $filter = $this->normalizeFilter($request->string('filter')->toString());
        $search = $request->string('search')->trim()->toString();

        $orders = $this->orderQuery($filter, $search)
            // Kanal adı satır başına gösterilir; eager-load olmadan 50
            // satırlık listede 50 ek sorgu olurdu (lazy loading kapalı,
            // istisna fırlatır — bu ekran her gün açılıyor).
            ->with('connection:id,channel_type_code,label')
            // Fatura sütunu (ERP liste görünümü): satış faturasının durumu.
            ->with('invoice:id,order_id,kind,status')
            // Kargo durumu rozeti için: kanal durumu henüz "processing"
            // derken panelden kargo girilmiş olabilir.
            ->withCount('fulfillments')
            // En yeni üstte: satıcı önce bugünün siparişine bakar.
            // `placed_at` NULL olabilir (kanal vermemiş); o satırlar
            // kaybolmasın diye `created_at`'e düşülür.
            ->orderByRaw('coalesce(orders.placed_at, orders.created_at) DESC')
            ->limit(self::PER_PAGE)
            ->get();

        $lineStats = $this->lineStatsFor($orders->pluck('id')->all());
        $tracking = $this->trackingFor($orders->pluck('id')->all());

        return Inertia::render('Orders/Index', [
            'rows' => $orders->map(
                fn (Order $order): array => $this->presentRow($order, $lineStats) + [
                    'tracking' => $tracking[$order->id] ?? null,
                    'invoiceStatus' => $order->invoice?->status,
                ],
            )->all(),
            'summary' => $this->summary(),
            'filters' => ['filter' => $filter, 'search' => $search],
        ]);
    }

    /**
     * Sipariş ayrıntısı — satırlar ve olay geçmişi.
     *
     * KİMLİK ROTA MODEL BAĞLAMASIYLA DEĞİL, KONTROLCÜDE ÇÖZÜLÜR.
     *
     * `SubstituteBindings` `web` grubundadır ve rota seviyesindeki `tenant`
     * ara katmanından ÖNCE çalışır; model bağlaması kullanılsaydı sorgu
     * kiracı bağlamı kurulmadan atılır ve izolasyon istisnası fırlatırdı.
     * Kimliği `string` alıp burada aramak sorguyu kiracı scope'unun ALTINA
     * taşır: başka kiracının siparişi 404 verir ve yetkilendirme kimliğin
     * tahmin edilemezliğine DAYANDIRILMAZ. Panelin diğer ekranları da
     * (`ProductController`, `ProductChannelController`) aynı biçimi izler.
     */
    public function show(string $order): InertiaResponse
    {
        $order = Order::query()->with([
            'lines' => fn ($query) => $query->orderBy('created_at'),
            'lines.variant:id,sku',
            'events' => fn ($query) => $query->orderByDesc('occurred_at'),
            'fulfillments' => fn ($query) => $query->orderBy('created_at'),
            'invoice',
            'invoiceCorrections',
            'connection:id,channel_type_code,label',
            'connection.channelType:code,adapter_class',
        ])->findOrFail($order);

        return Inertia::render('Orders/Show', [
            'order' => [
                'id' => $order->id,
                'externalId' => $order->external_id,
                'externalNumber' => $order->external_number,
                'status' => $order->status,
                'state' => $order->state,
                'state' => $order->state,
                'financialStatus' => $order->financial_status,
                'currency' => $order->currency,
                'subtotal' => $order->subtotal,
                'shippingTotal' => $order->shipping_total,
                'taxTotal' => $order->tax_total,
                'grandTotal' => $order->grand_total,
                'placedAt' => $order->placed_at?->toIso8601String(),
                'channel' => $this->presentChannel($order),
                'export' => $this->presentExport($order),

                'lines' => $order->lines->map(fn (OrderLine $line): array => [
                    'id' => $line->id,
                    'sku' => $line->sku,
                    'title' => $line->title,
                    'quantity' => $line->quantity,
                    'quantityCancelled' => $line->quantity_cancelled,
                    'quantityReturned' => $line->quantity_returned,
                    'quantityFulfilled' => $line->quantity_fulfilled,
                    'effectiveQuantity' => $line->effectiveQuantity(),
                    'unitPrice' => $line->unit_price,
                    'lineTotal' => $line->line_total,

                    'stockStatus' => $line->stock_status->value,
                    'isOversold' => $line->stock_status->isOversold(),
                    // Eşleşmemiş SKU: stoğu HİÇ düşülmedi.
                    'isMatched' => $line->isStockable(),
                    'variantSku' => $line->variant?->sku,
                ])->all(),

                'events' => $order->events->map(fn (OrderEvent $event): array => [
                    'id' => $event->id,
                    // `type` ENUM'a cast edilir; ekrana DEĞERİ gider.
                    // Enum nesnesini olduğu gibi göndermek Inertia'da
                    // nesneye serileşir ve şablon karşılaştırması tutmaz.
                    'type' => $event->type->value,
                    'quantity' => $event->quantity,
                    'occurredAt' => $event->occurred_at?->toIso8601String(),
                    'source' => $event->source,
                ])->all(),

                'fulfillments' => $order->fulfillments->map(fn (Fulfillment $fulfillment): array => [
                    'id' => $fulfillment->id,
                    'carrier' => $fulfillment->carrier,
                    'trackingNumber' => $fulfillment->tracking_number,
                    'status' => $fulfillment->status,
                    'source' => $fulfillment->source,
                    'pushStatus' => $fulfillment->push_status,
                    'pushError' => $fulfillment->push_error,
                    'shippedAt' => $fulfillment->shipped_at?->toIso8601String(),
                    'pushedAt' => $fulfillment->pushed_at?->toIso8601String(),
                ])->all(),

                ...$this->presentRefunds($order),

                'canShip' => $this->channelSupportsFulfillment($order),

                // Fatura: alıcı verisi YOK — yalnız durum, tür ve numara.
                'invoice' => $order->invoice === null ? null : [
                    'status' => $order->invoice->status,
                    'documentType' => $order->invoice->document_type,
                    'number' => $order->invoice->invoice_number,
                    'error' => $order->invoice->error,
                    'issuedAt' => $order->invoice->issued_at?->toIso8601String(),
                    // Kanala yükleme: null = kanal dosya almıyor.
                    'uploadStatus' => $order->invoice->upload_status,
                    'uploadError' => $order->invoice->upload_error,
                    'uploadedAt' => $order->invoice->uploaded_at?->toIso8601String(),
                ],
                'invoiceChannelSupported' => $this->channelSupportsInvoicing($order),
                'invoiceAccountReady' => (bool) InvoiceAccount::query()->first()?->isUsable(),
                'invoiceProvider' => InvoiceAccount::query()->first()?->providerName(),

                // S6 · Kargo II (BETA) — satıcının kendi Yurtiçi/Aras sözleşmesi.
                // Acil kapatma anahtarı kapalıysa bölüm hiç görünmez.
                'carrierShipment' => config('shipping.enabled') ? $this->presentCarrierShipment($order) : null,
                'carrierChannelSupported' => (bool) config('shipping.enabled') && is_subclass_of((string) ($order->connection?->channelType?->adapter_class ?? ''), SupportsShippingRecipient::class),
                'carrierAccounts' => CarrierAccount::query()
                    ->where('status', CarrierAccount::STATUS_CONNECTED)
                    ->get()
                    ->map(fn (CarrierAccount $a): array => ['code' => $a->provider, 'name' => CarrierAccount::displayName($a->provider), 'environment' => $a->environment])
                    ->values()->all(),

                // S6 · düzeltmeler (iptal, iade kaydı) ve açılabilecek olanlar.
                'invoiceCorrections' => $order->invoiceCorrections
                    ->sortBy('created_at')
                    ->map(fn (Invoice $correction): array => [
                        'id' => $correction->id,
                        'kind' => $correction->kind,
                        'status' => $correction->status,
                        'error' => $correction->error,
                        'issuedAt' => $correction->issued_at?->toIso8601String(),
                        'returnRequestId' => $correction->kind === Invoice::KIND_RETURN ? $correction->ref : null,
                    ])->values()->all(),
                'canCancelInvoice' => $this->canCancelInvoice($order),
                'returnInvoiceCandidates' => $this->returnInvoiceCandidates($order),
            ],
        ]);
    }

    /**
     * Kanaldan gelen PARA iadeleri (`order_refunds`; Shopify, Woo, Peaksite).
     * Stoğa dönmeyen (hasarlı/kayıp) iade de burada görünür — yalnız stok
     * sayaçlarına bakılsaydı o iade panelde hiç iz bırakmazdı. Pazaryeri iade
     * TALEPLERİ ayrı ekrandadır (İadeler).
     *
     * @return array{refunds: list<array<string, mixed>>, refundedTotal: ?string}
     */
    private function presentRefunds(Order $order): array
    {
        $refunds = OrderRefund::query()
            ->where('order_id', $order->id)
            ->with(['lines' => fn ($q) => $q->orderBy('created_at')])
            ->orderBy('occurred_at')
            ->get();

        $titles = $order->lines->pluck('title', 'id');
        $known = $refunds->pluck('amount')->filter(static fn (mixed $a): bool => $a !== null)->map(static fn (mixed $a): string => (string) $a)->all();

        return [
            'refunds' => $refunds->map(fn (OrderRefund $refund): array => [
                'id' => $refund->id,
                'amount' => $refund->amount,
                'shippingAmount' => $refund->shipping_amount,
                'currency' => $refund->currency,
                'reason' => $refund->reason,
                'occurredAt' => $refund->occurred_at?->toIso8601String(),
                'lines' => $refund->lines->map(fn (OrderRefundLine $line): array => [
                    'title' => $titles[$line->order_line_id] ?? null,
                    'quantity' => $line->quantity,
                    'restock' => $line->restock,
                ])->values()->all(),
            ])->values()->all(),
            'refundedTotal' => $known === [] ? null : Money::add(...$known),
        ];
    }

    /** @return array<string, mixed>|null */
    private function presentCarrierShipment(Order $order): ?array
    {
        $shipment = CarrierShipment::query()->where('order_id', $order->id)->first();

        if ($shipment === null) {
            return null;
        }

        return [
            'carrier' => $shipment->carrierName(),
            'provider' => $shipment->provider,
            'environment' => $shipment->environment,
            'cargoKey' => $shipment->cargo_key,
            'status' => $shipment->status,
            'reason' => $shipment->reason()?->label(),
            'error' => $shipment->error_detail,
            'carrierStatus' => $shipment->carrier_status_text,
            'trackingNumber' => $shipment->tracking_number,
            'trackingUrl' => $shipment->tracking_url,
            'hasZpl' => $shipment->label_zpl !== null,
            'hasPdf' => $shipment->label_pdf !== null,
            'notified' => $shipment->fulfillment_id !== null,
            'cancellable' => $shipment->isCancellable() && $shipment->fulfillment_id === null,
            'confirmedAt' => $shipment->confirmed_at?->toIso8601String(),
            'shippedAt' => $shipment->shipped_at?->toIso8601String(),
        ];
    }

    /**
     * İptal edilen siparişin kesilmiş faturasını iptal eder (Paraşüt).
     * Ön koşul tutmazsa satır açılmaz, sebep ekranda söylenir.
     */
    public function cancelInvoice(Request $request, string $order, RequestInvoiceCorrection $corrections): RedirectResponse
    {
        $order = Order::query()->findOrFail($order);
        $account = InvoiceAccount::query()->first();

        if ($account === null || ! $account->isUsable()) {
            return back()->withErrors(['invoice' => __('Önce e-fatura ayarlarından entegratör hesabınızı bağlayın.')]);
        }

        try {
            $corrections->cancel($order, $account, $request->user()?->id);
        } catch (InvoiceCorrectionRefused $e) {
            return back()->withErrors(['invoice' => $e->getMessage()]);
        }

        return back()->with('success', __('Fatura iptal ediliyor.'));
    }

    /** Kabul edilen iade talebini satış faturasının carisine kaydeder. */
    public function recordInvoiceReturn(Request $request, string $order, string $returnRequest, RequestInvoiceCorrection $corrections): RedirectResponse
    {
        $claim = ReturnRequest::query()->where('order_id', $order)->findOrFail($returnRequest);
        $account = InvoiceAccount::query()->first();

        if ($account === null || ! $account->isUsable()) {
            return back()->withErrors(['invoice' => __('Önce e-fatura ayarlarından entegratör hesabınızı bağlayın.')]);
        }

        try {
            $corrections->recordReturn($claim, $account, $request->user()?->id);
        } catch (InvoiceCorrectionRefused $e) {
            return back()->withErrors(['invoice' => $e->getMessage()]);
        }

        return back()->with('success', __('İade muhasebeye kaydediliyor.'));
    }

    /** Başarısız iptal/iade kaydını yeniden dener. */
    public function retryInvoiceCorrection(string $order, string $correction, RequestInvoiceCorrection $corrections): RedirectResponse
    {
        $row = Invoice::query()
            ->where('order_id', $order)
            ->where('kind', '!=', Invoice::KIND_SALE)
            ->where('status', Invoice::STATUS_FAILED)
            ->findOrFail($correction);

        $corrections->retry($row);

        return back()->with('success', __('Yeniden deneniyor.'));
    }

    /**
     * Siparişe fatura kes — alıcı kanaldan anlık okunur, entegratöre gider.
     *
     * Ön koşullar istek ANINDA söylenir (kargo kuralı): kanal desteklemiyor
     * ya da Paraşüt bağlı değilse satır açılmaz; açılıp sonra "kesilemedi"
     * denseydi satıcı nedenini bilmeden bir deneme görürdü.
     */
    public function invoice(Request $request, string $order, RequestInvoice $requestInvoice): RedirectResponse
    {
        $order = Order::query()->with('connection.channelType:code,adapter_class')->findOrFail($order);

        if (! $this->channelSupportsInvoicing($order)) {
            return back()->withErrors(['invoice' => __('Bu kanalın siparişine henüz fatura kesilemiyor.')]);
        }

        if ($order->isExport()) {
            return back()->withErrors(['invoice' => $order->exportType()?->invoiceNotice() ?? FulfillmentReason::EXPORT_INVOICE_MANUAL->label()]);
        }

        $account = InvoiceAccount::query()->first();

        if ($account === null || ! $account->isUsable()) {
            return back()->withErrors(['invoice' => __('Önce e-fatura ayarlarından entegratör hesabınızı bağlayın.')]);
        }

        if ($order->invoice()->exists()) {
            return back()->withErrors(['invoice' => __('Bu siparişin faturası zaten var.')]);
        }

        try {
            $requestInvoice->run($order, $account, $request->user()?->id);
        } catch (QuotaExceededException $e) {
            return back()->withErrors(['invoice' => $e->userMessage()]);
        }

        return back()->with('success', __('Fatura kesiliyor.'));
    }

    /** Kesilemeyen faturayı yeniden dener; yalnız BAŞARISIZ olan. */
    public function retryInvoice(string $order, RequestInvoice $requestInvoice): RedirectResponse
    {
        $invoice = Invoice::query()
            ->sales()
            ->where('order_id', $order)
            ->where('status', Invoice::STATUS_FAILED)
            ->firstOrFail();

        $requestInvoice->retry($invoice);

        return back()->with('success', __('Fatura yeniden kesiliyor.'));
    }

    /**
     * Kanala yüklenemeyen fatura dosyasını yeniden gönderir — yalnız
     * KESİLMİŞ faturanın BAŞARISIZ yüklemesi. Kesim yeniden denenmez.
     */
    public function retryInvoiceUpload(string $order, RequestInvoice $requestInvoice): RedirectResponse
    {
        $invoice = Invoice::query()
            ->sales()
            ->where('order_id', $order)
            ->where('status', Invoice::STATUS_ISSUED)
            ->where('upload_status', Invoice::UPLOAD_FAILED)
            ->firstOrFail();

        $requestInvoice->retryUpload($invoice);

        return back()->with('success', __('Fatura kanala yeniden yükleniyor.'));
    }

    /**
     * Fatura PDF'i — entegratörün SÜRELİ bağlantısına yönlendirir.
     *
     * Bağlantı saklanmaz ve sayfaya gömülmez: süresi dolar (Paraşüt ~1 sa)
     * ve ekrandaki eski bağlantı "erişim reddedildi" verirdi. Her tıklamada
     * taze bağlantı istenir.
     *
     * Dosyayı doğrudan veren entegratörde (Nilvera, `ProvidesPdfContent`)
     * PDF bu yanıtta akar; diske yazılmaz.
     */
    public function invoicePdf(string $order, InvoiceProviders $providers): RedirectResponse|Response
    {
        $invoice = Invoice::query()
            ->sales()
            ->where('order_id', $order)
            ->where('status', Invoice::STATUS_ISSUED)
            ->firstOrFail();

        $account = InvoiceAccount::query()->first();

        $provider = $account === null ? null : $providers->for($account);

        try {
            if ($provider instanceof ProvidesPdfContent) {
                $pdf = $provider->pdfContent($invoice, InvoicePdfResponse::MAX_BYTES);

                if ($pdf !== null) {
                    return InvoicePdfResponse::make($pdf, $invoice);
                }
            }

            $url = $provider === null || $provider instanceof ProvidesPdfContent ? null : $provider->pdfUrl($invoice);
        } catch (InvoiceProviderException $e) {
            return back()->withErrors(['invoice' => $e->getMessage()]);
        }

        if ($url === null) {
            return back()->withErrors(['invoice' => __('Fatura PDF\'i henüz hazır değil; birazdan tekrar deneyin.')]);
        }

        return redirect()->away($url);
    }

    /**
     * Panelden kargo bildirimi — takip numarası siparişin kanalına gider.
     *
     * Kanal desteklemiyorsa (Trendyol, Etsy, eBay) kayıt AÇILMAZ: satır
     * yazılıp sonra "gönderilemedi" denseydi satıcı ilk anda neden
     * olmayacağını bilmeden bir deneme görürdü.
     *
     * Gönderilmiş ya da gönderilmekte olan bildirim varken ikincisi
     * reddedilir: Shopify'da sipariş tamamen kargolanmıştır ve ikinci istek
     * hiçbir şey yapmaz; satıcı "değiştirdim" sanırdı.
     */
    public function ship(Request $request, string $order, RecordPanelShipment $record): RedirectResponse
    {
        $order = Order::query()->with('connection.channelType:code,adapter_class')->findOrFail($order);

        $validated = $request->validate([
            'carrier' => ['nullable', 'string', 'max:100'],
            'tracking_number' => ['required', 'string', 'max:100'],
        ]);

        if (! $this->channelSupportsFulfillment($order)) {
            return back()->withErrors([
                'tracking_number' => __('Bu kanal kargo bildirimini desteklemiyor; takip numarasını kanalın kendi panelinden girin.'),
            ]);
        }

        $active = $order->fulfillments()
            ->where('source', Fulfillment::SOURCE_PANEL)
            ->whereIn('push_status', [Fulfillment::PUSH_PENDING, Fulfillment::PUSH_SENT])
            ->exists();

        if ($active) {
            return back()->withErrors([
                'tracking_number' => __('Bu sipariş için kargo bildirimi zaten gönderildi.'),
            ]);
        }

        $record->run(
            $order,
            carrier: $this->blankToNull($validated['carrier'] ?? null),
            trackingNumber: trim($validated['tracking_number']),
            actorId: $request->user()?->id,
        );

        return back()->with('success', __('Kargo bildirimi kanala gönderiliyor.'));
    }

    /**
     * Gönderilemeyen kargo bildirimini yeniden dener; satıcı numarayı
     * düzeltebilir. Yalnız BAŞARISIZ panel satırı denenir.
     */
    public function retryShipment(Request $request, string $order, string $fulfillment, RecordPanelShipment $record): RedirectResponse
    {
        $row = Fulfillment::query()
            ->where('order_id', $order)
            ->where('source', Fulfillment::SOURCE_PANEL)
            ->where('push_status', Fulfillment::PUSH_FAILED)
            ->findOrFail($fulfillment);

        $validated = $request->validate([
            'carrier' => ['nullable', 'string', 'max:100'],
            'tracking_number' => ['nullable', 'string', 'max:100'],
        ]);

        $record->retry(
            $row,
            carrier: $this->blankToNull($validated['carrier'] ?? null),
            trackingNumber: $this->blankToNull($validated['tracking_number'] ?? null),
        );

        return back()->with('success', __('Kargo bildirimi yeniden gönderiliyor.'));
    }

    /**
     * Adapter KURULMADAN sınıftan okunur: ekranı açmak kanal kimlik
     * bilgisini çözmeyi gerektirmemeli ve bozuk bir bağlantı sipariş
     * ayrıntısını 500'e düşürmemeli.
     */
    private function channelSupportsFulfillment(Order $order): bool
    {
        $class = $order->connection?->channelType?->adapter_class;

        return is_string($class) && $class !== '' && is_subclass_of($class, SupportsFulfillment::class);
    }

    /** Kargodaki gibi sınıftan okunur — adapter kurulmaz. */
    private function channelSupportsInvoicing(Order $order): bool
    {
        $class = $order->connection?->channelType?->adapter_class;

        return is_string($class) && $class !== '' && is_subclass_of($class, SupportsInvoiceData::class);
    }

    /**
     * İptal düğmesi yalnız işe yarayacağı yerde görünür: e-arşiv / muhasebe
     * kaydı, sipariş iptal, açık düzeltme yok. Süre (e-arşiv
     * `cancellable_until`) burada SORULMAZ — ekran Paraşüt'e gitmesin;
     * geçtiyse iş sebebiyle "iptal edilemedi" der.
     */
    private function canCancelInvoice(Order $order): bool
    {
        $sale = $order->invoice;

        if ($sale === null || $sale->status !== Invoice::STATUS_ISSUED || $sale->document_type === Invoice::TYPE_E_INVOICE) {
            return false;
        }

        $blocked = $order->invoiceCorrections->contains(static fn (Invoice $c): bool => $c->status !== Invoice::STATUS_FAILED);

        return ! $blocked && RequestInvoiceCorrection::isCancelled($order);
    }

    /**
     * Siparişin iade talepleri — kaydedilebilir olanlar ve neden olamayanlar.
     * Hesap kanonik kayıttan yapılır (`ReturnDraftBuilder`), ağa çıkılmaz.
     *
     * @return list<array{id: string, claim: string, recordable: bool, reason: string|null}>
     */
    private function returnInvoiceCandidates(Order $order): array
    {
        $sale = $order->invoice;

        if ($sale === null || $sale->status !== Invoice::STATUS_ISSUED || $sale->document_type === Invoice::TYPE_E_INVOICE) {
            return [];
        }

        // İade KAYDI muhasebe tutan entegratörün işidir (Paraşüt); Nilvera
        // yalnız e-belge keser — düğme gösterilseydi her tıklama reddedilirdi.
        if ($sale->provider !== InvoiceAccount::PROVIDER_PARASUT) {
            return [];
        }

        if ($order->invoiceCorrections->contains(static fn (Invoice $c): bool => $c->kind === Invoice::KIND_CANCEL && $c->status !== Invoice::STATUS_FAILED)) {
            return [];
        }

        $recorded = $order->invoiceCorrections
            ->filter(static fn (Invoice $c): bool => $c->kind === Invoice::KIND_RETURN)
            ->pluck('ref')
            ->all();

        return ReturnRequest::query()
            ->where('order_id', $order->id)
            ->whereNotIn('id', $recorded)
            ->orderBy('created_at')
            ->get()
            ->map(static function (ReturnRequest $claim): array {
                try {
                    ReturnDraftBuilder::build($claim);
                    $reason = null;
                } catch (InvoiceDataUnavailable $e) {
                    $reason = $e->getMessage();
                }

                return [
                    'id' => $claim->id,
                    'claim' => $claim->external_claim_id,
                    'recordable' => $reason === null,
                    'reason' => $reason,
                ];
            })->values()->all();
    }

    private function blankToNull(?string $value): ?string
    {
        $value = $value === null ? null : trim($value);

        return $value === '' ? null : $value;
    }

    // ─────────────────────────────────────────────────── sorgular

    /**
     * Sipariş satırları — filtre ve arama uygulanmış.
     *
     * Filtreler `order_lines` üzerinde `whereExists` ile kurulur: sipariş
     * başına birden çok satır vardır ve `join` kullanılsaydı çok satırlı
     * sipariş listede TEKRAR ederdi.
     *
     * @return Builder<Order>
     */
    private function orderQuery(string $filter, string $search): Builder
    {
        $query = Order::query();

        if ($filter === 'oversold') {
            $query->whereHas('lines', fn (Builder $lines) => $lines->where('stock_status', 'OVERSOLD'));
        }

        if ($filter === 'unmatched') {
            $query->whereHas('lines', fn (Builder $lines) => $lines->whereNull('variant_id'));
        }

        // Ana sayfadaki "kargolanmayı bekliyor" maddesiyle AYNI tanım
        // (`Order::awaitingShipment`); iki yerde ayrı yazılsaydı sayı ile
        // liste ayrışırdı.
        if ($filter === 'awaiting_shipment') {
            $query->awaitingShipment();
        }

        if ($search !== '') {
            $needle = '%'.$search.'%';

            $query->where(function (Builder $outer) use ($needle): void {
                $outer->whereRaw('orders.external_number ILIKE ?', [$needle])
                    ->orWhereRaw('orders.external_id ILIKE ?', [$needle])
                    // SKU sipariş satırındadır: satıcı çoğu zaman ürünü arar.
                    ->orWhereHas('lines', fn (Builder $lines) => $lines->whereRaw('order_lines.sku ILIKE ?', [$needle]));
            });
        }

        return $query;
    }

    /**
     * Sipariş başına satır sayıları — TEK sorgu.
     *
     * KİRACI FİLTRESİ AÇIKÇA YAZILIR: `DB::table()` Eloquent global
     * scope'una TABİ DEĞİLDİR. Yazılmazsa başka kiracının satırları bu
     * kiracının siparişinde sayılır ve izolasyon ekranın en sessiz
     * köşesinden delinir.
     *
     * @param  list<string>  $orderIds
     * @return array<string, array{lines: int, items: int, oversold: int, unmatched: int, firstTitle?: string|null}>
     */
    private function lineStatsFor(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }

        $rows = DB::table('order_lines')
            ->whereIn('order_id', $orderIds)
            ->where('tenant_id', TenantContext::idOrFail())
            ->groupBy('order_id')
            ->selectRaw('order_id')
            ->selectRaw('count(*) AS line_count')
            ->selectRaw('coalesce(sum(quantity), 0) AS item_count')
            ->selectRaw("count(*) FILTER (WHERE stock_status = 'OVERSOLD') AS oversold")
            ->selectRaw('count(*) FILTER (WHERE variant_id IS NULL) AS unmatched')
            // Listede "Ürünler" sütunu: ilk kalemin adı + kaç kalem daha.
            ->selectRaw('(array_agg(title ORDER BY created_at))[1] AS first_title')
            ->get();

        $stats = [];

        foreach ($rows as $row) {
            $stats[$row->order_id] = [
                'lines' => (int) $row->line_count,
                'items' => (int) $row->item_count,
                'oversold' => (int) $row->oversold,
                'unmatched' => (int) $row->unmatched,
                'firstTitle' => $row->first_title !== null ? (string) $row->first_title : null,
            ];
        }

        return $stats;
    }

    /**
     * Sipariş başına SON kargonun firma + takip numarası — TEK sorgu.
     * Kiracı filtresi `lineStatsFor` ile aynı gerekçeyle açıkça yazılır.
     *
     * @param  list<string>  $orderIds
     * @return array<string, array{carrier: string|null, number: string}>
     */
    private function trackingFor(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }

        $tracking = [];

        DB::table('fulfillments')
            ->whereIn('order_id', $orderIds)
            ->where('tenant_id', TenantContext::idOrFail())
            ->whereNotNull('tracking_number')
            ->orderBy('created_at')
            ->get(['order_id', 'carrier', 'tracking_number'])
            ->each(function (object $row) use (&$tracking): void {
                $tracking[$row->order_id] = ['carrier' => $row->carrier, 'number' => (string) $row->tracking_number];
            });

        return $tracking;
    }

    /**
     * Üst özet — satıcı önce eylem gerektireni görmeli.
     *
     * Sayım SİPARİŞ bazındadır: "kaç siparişi eksik gönderiyorum" sorusunun
     * cevabı budur. Eksik ADET ayrı bir sayaçtan değil
     * `inventory_levels.available` üzerinden okunur (§10 metriği); burada
     * ikinci bir gerçek kaynağı yaratılmaz.
     *
     * @return array<string, int>
     */
    private function summary(): array
    {
        $tenantId = TenantContext::idOrFail();

        $row = DB::table('orders')
            ->where('orders.tenant_id', $tenantId)
            ->selectRaw('count(*) AS order_count')
            ->selectRaw(<<<'SQL'
                count(*) FILTER (
                    WHERE EXISTS (
                        SELECT 1 FROM order_lines
                         WHERE order_lines.order_id = orders.id
                           AND order_lines.stock_status = 'OVERSOLD'
                    )
                ) AS oversold_order_count
            SQL)
            ->selectRaw(<<<'SQL'
                count(*) FILTER (
                    WHERE EXISTS (
                        SELECT 1 FROM order_lines
                         WHERE order_lines.order_id = orders.id
                           AND order_lines.variant_id IS NULL
                    )
                ) AS unmatched_order_count
            SQL)
            ->first();

        return [
            'orderCount' => (int) ($row?->order_count ?? 0),
            // Sekme sayacı: listedeki filtreyle AYNI tanım (`awaitingShipment`).
            'awaitingCount' => Order::query()->awaitingShipment()->count(),
            'oversoldOrderCount' => (int) ($row?->oversold_order_count ?? 0),
            'unmatchedOrderCount' => (int) ($row?->unmatched_order_count ?? 0),
        ];
    }

    // ─────────────────────────────────────────────────── sunum

    /**
     * @param  array<string, array{lines: int, items: int, oversold: int, unmatched: int, firstTitle?: string|null}>  $lineStats
     * @return array<string, mixed>
     */
    private function presentRow(Order $order, array $lineStats): array
    {
        $stats = $lineStats[$order->id] ?? [
            'lines' => 0, 'items' => 0, 'oversold' => 0, 'unmatched' => 0,
        ];

        return [
            'id' => $order->id,
            'externalNumber' => $order->external_number,
            'status' => $order->status,
            'financialStatus' => $order->financial_status,
            'currency' => $order->currency,
            'grandTotal' => $order->grand_total,
            'placedAt' => $order->placed_at?->toIso8601String(),
            'channel' => $this->presentChannel($order),
            'export' => $this->presentExport($order),

            'hasShipment' => ($order->fulfillments_count ?? 0) > 0,

            'lineCount' => $stats['lines'],
            'firstTitle' => $stats['firstTitle'] ?? null,
            'itemCount' => $stats['items'],

            // FAZLA SATIŞ GİZLENMEZ.
            'hasOversold' => $stats['oversold'] > 0,
            'oversoldLineCount' => $stats['oversold'],

            // Eşleşmemiş SKU AYRI uyarıdır: stok hiç düşülmedi.
            'hasUnmatched' => $stats['unmatched'] > 0,
            'unmatchedLineCount' => $stats['unmatched'],

            'stockBadge' => $this->stockBadgeFor($stats),
        ];
    }

    /**
     * Yurt dışı siparişinin rozeti ve fatura uyarısı; yurt içinde null.
     *
     * @return array{label: string, country: string|null, notice: string}|null
     */
    private function presentExport(Order $order): ?array
    {
        if (! $order->isExport()) {
            return null;
        }

        return [
            'label' => $order->exportType()?->label() ?? __('Yurt dışı'),
            'country' => $order->destination_country,
            'notice' => $order->exportType()?->invoiceNotice() ?? FulfillmentReason::EXPORT_INVOICE_MANUAL->label(),
        ];
    }

    /** @return array<string, string|null> */
    private function presentChannel(Order $order): array
    {
        return [
            'type' => $order->connection?->channel_type_code,
            // Bağlantının kullanıcı tarafından verilen adı `label`
            // kolonundadır; `name` diye bir kolon YOKTUR.
            'label' => $order->connection?->label,
        ];
    }

    /**
     * Stok rozeti — öncelik sırası önemlidir.
     *
     * FAZLA SATIŞ EŞLEŞMEMİŞTEN ÖNCE GELİR: fazla satış SATILMIŞ ve stoğu
     * eksiye düşmüş bir kalemdir, kargo çıkışı gerçekten tehlikededir.
     * Eşleşmemiş satır ise henüz stoğa dokunmamıştır ve düzeltmesi katalog
     * işidir — ikisi aynı siparişte olabilir ve daha acil olan gösterilir.
     *
     * @param  array{lines: int, items: int, oversold: int, unmatched: int}  $stats
     */
    private function stockBadgeFor(array $stats): string
    {
        if ($stats['oversold'] > 0) {
            return 'OVERSOLD';
        }

        // Stoğu hiç düşülmemiş satır varken "uygulandı" demek yanlış olurdu.
        if ($stats['unmatched'] > 0) {
            return 'PENDING';
        }

        return 'APPLIED';
    }

    /** Bilinmeyen filtre sessizce "hepsi"ne düşer. */
    private function normalizeFilter(string $filter): string
    {
        return in_array($filter, ['oversold', 'unmatched', 'awaiting_shipment'], strict: true) ? $filter : 'all';
    }
}
