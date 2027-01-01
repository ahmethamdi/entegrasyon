<?php

declare(strict_types=1);

namespace Tests\Feature\Invoicing;

use App\Domain\Catalog\Models\ExchangeRate;
use App\Domain\Channels\Registry\AdapterRegistry;
use App\Domain\Identity\Models\Tenant;
use App\Domain\Invoicing\Exceptions\InvoiceProviderException;
use App\Domain\Invoicing\Jobs\IssueInvoice;
use App\Domain\Invoicing\Models\Invoice;
use App\Domain\Invoicing\Models\InvoiceAccount;
use App\Domain\Invoicing\Providers\Uyumsoft\UyumsoftInvoiceProvider;
use App\Domain\Invoicing\Support\InvoiceBuyer;
use App\Domain\Invoicing\Support\InvoiceDraft;
use App\Domain\Invoicing\Support\InvoiceLine;
use App\Domain\Invoicing\Support\InvoiceProviders;
use App\Domain\Invoicing\Support\SubmitOptions;
use App\Domain\Sync\Enums\ErrorClass;
use App\Domain\Sync\Support\ChannelErrorText;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use SimpleXMLElement;
use Tests\TestCase;

/**
 * Uyumsoft akışı — SOAP zarfı, UBL gövdesi, tekrar koruması, iptal, bağlanma.
 *
 * Sahte yanıtlar herkese açık test ortamının 01.01.2027'de verdiği gerçek
 * yanıtların biçimidir. Asıl korunan şey: aynı satışa ikinci RESMÎ belge
 * kesilmemesi.
 */
final class UyumsoftInvoiceProviderTest extends TestCase
{
    use InvoicingFixtures;
    use RefreshDatabase;

    private const PASSWORD = 'çok&gizli<şifre>';

    #[Test]
    public function a_consumer_gets_an_e_archive_whose_totals_match_what_was_paid(): void
    {
        [$tenant, , $order] = $this->trendyolOrder();
        $account = $this->uyumsoftAccount($tenant);
        $this->fakeUyumsoft();

        $invoice = $this->submit($tenant, $account, $order->id, $this->draft(lines: [
            new InvoiceLine('Çay & <demlik>', 3, '99.99', 20, 'CAY-1'),
            new InvoiceLine('Bardak', 1, '45.50', 10),
            new InvoiceLine('Kitap', 1, '30.00', 0),
        ]));

        $this->assertSame(Invoice::STATUS_ISSUING, $invoice->status);
        $this->assertSame(Invoice::TYPE_E_ARCHIVE, $invoice->document_type);
        $this->assertSame('BOX2027000000016', $invoice->invoice_number);

        $xml = $this->sentXml('SendInvoice');
        $this->assertSame([$invoice->provider_job_id], $this->values($xml, '//t:Invoice/cbc:UUID'), 'Gönderilen ETTN satırdaki ETTN olmalı.');
        $this->assertSame(['EARSIVFATURA'], $this->values($xml, '//cbc:ProfileID'));
        $this->assertSame(['eArchive'], $this->values($xml, '//t:Scenario'));
        $this->assertSame(['ODEMEARACISI'], $this->values($xml, '//t:PaymentType'));
        $this->assertSame(['Trendyol'], $this->values($xml, '//t:PaymentMidierName'));
        $this->assertSame(['Çay & <demlik>', 'Bardak', 'Kitap'], $this->values($xml, '//cac:Item/cbc:Name'));

        // 299,97 + 45,50 + 30,00 — net + KDV kuruşu kuruşuna aynı.
        $this->assertSame(['375.47'], $this->values($xml, '//cbc:PayableAmount'));
        $net = (float) $this->values($xml, '//cac:LegalMonetaryTotal/cbc:TaxExclusiveAmount')[0];
        $vat = (float) $this->values($xml, '/s:Envelope/s:Body/t:SendInvoice/t:invoices/t:InvoiceInfo/t:Invoice/cac:TaxTotal/cbc:TaxAmount')[0];
        $this->assertEqualsWithDelta(375.47, $net + $vat, 0.0001);
        $this->assertEqualsWithDelta($net, array_sum(array_map(floatval(...), $this->values($xml, '//cac:InvoiceLine/cbc:LineExtensionAmount'))), 0.0001);

        // %0 KDV satırında muafiyet kodu (belge toplamı + satır).
        $this->assertSame(['351', '351'], $this->values($xml, '//cbc:TaxExemptionReasonCode'));
        $this->assertSame(['Ayşe', 'Yılmaz'], [...$this->values($xml, '//cac:AccountingCustomerParty//cbc:FirstName'), ...$this->values($xml, '//cac:AccountingCustomerParty//cbc:FamilyName')]);
        $this->assertSame(['9000068418'], $this->values($xml, '//cac:AccountingSupplierParty//cac:PartyIdentification/cbc:ID'));
        $this->assertSame([self::PASSWORD], $this->values($xml, '//o:Password'));
    }

    /** .NET çözücüsü sırası bozuk öğeyi sessizce atlar: sıra XSD sırasıdır. */
    #[Test]
    public function the_document_elements_follow_the_schema_order(): void
    {
        [$tenant, , $order] = $this->trendyolOrder();
        $account = $this->uyumsoftAccount($tenant);
        $this->fakeUyumsoft();
        $this->tcmb();
        $this->submit($tenant, $account, $order->id, $this->draft(currency: 'EUR'));

        $xml = $this->sentXml('SendInvoice');
        $names = array_map(static fn (SimpleXMLElement $n): string => $n->getName(), $xml->xpath('//t:Invoice/*'));
        $this->assertSame([
            'UBLVersionID', 'CustomizationID', 'ProfileID', 'ID', 'CopyIndicator', 'UUID', 'IssueDate', 'IssueTime', 'InvoiceTypeCode',
            'Note', 'DocumentCurrencyCode', 'LineCountNumeric', 'OrderReference', 'AccountingSupplierParty', 'AccountingCustomerParty',
            'PricingExchangeRate', 'TaxTotal', 'LegalMonetaryTotal', 'InvoiceLine',
        ], $names);
        $this->assertSame(['38.1234'], $this->values($xml, '//cbc:CalculationRate'));
        $this->assertSame(['EUR'], array_values(array_unique(array_map(strval(...), $xml->xpath('//@currencyID')))));
        $this->assertSame(
            ['Invoice', 'TargetCustomer', 'EArchiveInvoiceInfo', 'Scenario', 'CreateDateUtc'],
            array_map(static fn (SimpleXMLElement $n): string => $n->getName(), $xml->xpath('//t:InvoiceInfo/*')),
        );
    }

    #[Test]
    public function a_foreign_currency_invoice_without_a_rate_is_not_sent(): void
    {
        [$tenant, , $order] = $this->trendyolOrder();
        $account = $this->uyumsoftAccount($tenant);
        $this->fakeUyumsoft();

        $e = $this->providerError(fn () => $this->submit($tenant, $account, $order->id, $this->draft(currency: 'EUR')));

        $this->assertSame(ErrorClass::VALIDATION, $e->class);
        $this->assertNotContains('SendInvoice', $this->actions());
    }

    #[Test]
    public function a_registered_taxpayer_gets_an_e_invoice_without_internet_sale_details(): void
    {
        [$tenant, , $order] = $this->trendyolOrder();
        $account = $this->uyumsoftAccount($tenant);
        $this->fakeUyumsoft(['taxpayer' => 'true']);

        $invoice = $this->submit($tenant, $account, $order->id, $this->draft(company: true));

        $this->assertSame(Invoice::TYPE_E_INVOICE, $invoice->document_type);
        $xml = $this->sentXml('SendInvoice');
        $this->assertSame(['TEMELFATURA'], $this->values($xml, '//cbc:ProfileID'));
        $this->assertSame(['eInvoice'], $this->values($xml, '//t:Scenario'));
        $this->assertSame([], $this->values($xml, '//t:EArchiveInvoiceInfo'));
        $this->assertSame(['Örnek Ltd. Şti.'], $this->values($xml, '//cac:AccountingCustomerParty//cac:PartyName/cbc:Name'));
    }

    /** Anonim kimlik mükellef olamaz: sorgu atılmaz. */
    #[Test]
    public function an_anonymous_buyer_is_not_looked_up(): void
    {
        [$tenant, , $order] = $this->trendyolOrder();
        $account = $this->uyumsoftAccount($tenant);
        $this->fakeUyumsoft();

        $this->submit($tenant, $account, $order->id, $this->draft(taxNumber: InvoiceBuyer::ANONYMOUS_TCKN));

        $this->assertNotContains('IsEInvoiceUser', $this->actions());
    }

    /** Yanıt kaybolmuş (zaman aşımı) ama belge oluşmuş: ikinci kez GÖNDERİLMEZ. */
    #[Test]
    public function a_retry_asks_first_and_never_sends_a_document_that_was_received(): void
    {
        [$tenant, , $order] = $this->trendyolOrder();
        $account = $this->uyumsoftAccount($tenant);

        $this->fakeUyumsoft(['send' => [500, 'bozuk']]);
        $invoice = $this->newInvoice($tenant, $order->id);
        $e = $this->providerError(fn () => $this->asTenant($tenant, fn () => $this->provider($account)->submit($invoice, $this->draft())));
        $this->assertSame(ErrorClass::SERVER_ERROR, $e->class);
        $ettn = $this->reload($tenant, $invoice)->provider_job_id;
        $this->assertNotNull($ettn, 'ETTN istekten ÖNCE yazılmalı.');

        $this->fakeUyumsoft(['status' => 'Queued']);
        $this->asTenant($tenant, fn () => $this->provider($account)->submit($invoice, $this->draft()));
        $this->assertSame(['QueryOutboxInvoiceStatus'], $this->actions());
        $this->assertSame(Invoice::STATUS_ISSUING, $invoice->status);

        // Uyumsoft'ta YOKSA aynı ETTN ile gider.
        $invoice->forceFill(['status' => Invoice::STATUS_PENDING]);
        $this->fakeUyumsoft();
        $this->asTenant($tenant, fn () => $this->provider($account)->submit($invoice, $this->draft()));
        $this->assertSame([$ettn], $this->values($this->sentXml('SendInvoice'), '//cbc:UUID'));
    }

    /** "Durumu bilmiyorum" "gitmedi" DEĞİLDİR. */
    #[Test]
    public function a_retry_does_not_send_when_the_status_cannot_be_read(): void
    {
        [$tenant, , $order] = $this->trendyolOrder();
        $account = $this->uyumsoftAccount($tenant);
        $this->fakeUyumsoft(['statusRaw' => [503, 'bakım']]);
        $invoice = $this->newInvoice($tenant, $order->id, ['provider_job_id' => 'ettn-1', 'document_type' => Invoice::TYPE_E_ARCHIVE]);

        $this->providerError(fn () => $this->asTenant($tenant, fn () => $this->provider($account)->submit($invoice, $this->draft())));

        $this->assertNotContains('SendInvoice', $this->actions());
        $this->assertSame('ettn-1', $this->reload($tenant, $invoice)->provider_job_id);
    }

    #[Test]
    public function a_rejection_releases_the_id_unless_the_document_exists(): void
    {
        [$tenant, , $order] = $this->trendyolOrder();
        $account = $this->uyumsoftAccount($tenant);
        $reject = self::soapResult('SendInvoice', 'IsSucceded="false" Message="aynı UUID zaten sistemde mevcut"');

        $this->fakeUyumsoft(['send' => [200, $reject]]);
        $invoice = $this->newInvoice($tenant, $order->id);
        $e = $this->providerError(fn () => $this->asTenant($tenant, fn () => $this->provider($account)->submit($invoice, $this->draft())));
        $this->assertSame(ErrorClass::VALIDATION, $e->class);
        $this->assertStringContainsString('aynı UUID', $e->getMessage());
        $this->assertNull($this->reload($tenant, $invoice)->provider_job_id);

        // Önceki istek geç işlendi: ret tekrarın reddidir, belge vardır.
        $this->fakeUyumsoft(['send' => [200, $reject], 'status' => 'Processing']);
        $second = $this->submit($tenant, $account, $order->id, $this->draft(), 'ikinci');
        $this->assertSame(Invoice::STATUS_ISSUING, $second->status);
        $this->assertNotNull($second->provider_job_id);
    }

    /** @return iterable<string, array{string, string}> */
    public static function statuses(): iterable
    {
        yield 'kuyrukta' => ['Queued', 'pending'];
        yield 'işleniyor' => ['Processing', 'pending'];
        yield 'GİB\'e gitti' => ['SentToGib', 'issued'];
        yield 'onaylandı' => ['Approved', 'issued'];
        yield 'hata' => ['Error', 'failed'];
        yield 'iptal' => ['EArchivedCanceled', 'failed'];
        yield 'belge yok' => ['', 'failed'];
        yield 'bilinmeyen' => ['YeniDurum', 'pending'];
    }

    #[Test]
    #[DataProvider('statuses')]
    public function poll_maps_the_status(string $status, string $expected): void
    {
        [$tenant, , $order] = $this->trendyolOrder();
        $account = $this->uyumsoftAccount($tenant);
        $this->fakeUyumsoft(['status' => $status]);
        $invoice = $this->newInvoice($tenant, $order->id, ['status' => Invoice::STATUS_ISSUING, 'provider_job_id' => 'ettn-1']);

        $outcome = $this->asTenant($tenant, fn () => $this->provider($account)->poll($invoice));

        $this->assertSame($expected, $outcome->state);
        $this->assertSame($expected === 'issued' ? 'BOX2027000000099' : null, $outcome->invoiceNumber, 'Numara yanıtta gelmediyse belgeden okunur.');
    }

    /** Numara aldıysa belge vardır; kaydın gecikmesi başarısızlık sayılırsa yeniden deneme ikinci belge keserdi. */
    #[Test]
    public function a_numbered_document_that_is_not_listed_yet_stays_pending(): void
    {
        [$tenant, , $order] = $this->trendyolOrder();
        $account = $this->uyumsoftAccount($tenant);
        $this->fakeUyumsoft();
        $invoice = $this->newInvoice($tenant, $order->id, ['status' => Invoice::STATUS_ISSUING, 'provider_job_id' => 'ettn-1', 'invoice_number' => 'BOX2027000000016']);

        $this->assertTrue($this->asTenant($tenant, fn () => $this->provider($account)->poll($invoice))->isPending());
    }

    #[Test]
    public function the_job_issues_and_uploads_the_pdf_file(): void
    {
        [$tenant, , $order] = $this->trendyolOrder();
        $this->uyumsoftAccount($tenant);
        $this->fakeUyumsoft();
        $invoice = $this->newInvoice($tenant, $order->id);

        $this->runIssue($tenant, $invoice);
        $this->fakeUyumsoft(['status' => 'Approved']);
        $this->runIssue($tenant, $invoice);

        $issued = $this->reload($tenant, $invoice);
        $this->assertSame(Invoice::STATUS_ISSUED, $issued->status);
        $this->assertSame('BOX2027000000016', $issued->invoice_number);
        $this->assertSame(Invoice::UPLOAD_SENT, $issued->upload_status);
        $upload = array_values(array_filter($this->sent, static fn (HttpRequest $r): bool => str_ends_with($r->url(), 'seller-invoice-file')));
        $this->assertStringContainsString(self::PDF_BYTES, (string) $upload[0]->body());
    }

    #[Test]
    public function a_non_pdf_or_oversized_file_is_rejected(): void
    {
        [$tenant, , $order] = $this->trendyolOrder();
        $account = $this->uyumsoftAccount($tenant);
        $invoice = $this->newInvoice($tenant, $order->id, ['status' => Invoice::STATUS_ISSUED, 'provider_document_id' => 'ettn-1']);
        $read = fn (int $max): ?string => $this->asTenant($tenant, fn () => $this->provider($account)->pdfContent($invoice, $max));

        $this->fakeUyumsoft();
        $this->assertSame(self::PDF_BYTES, $read(1024));
        $this->assertSame(ErrorClass::VALIDATION, $this->providerError(fn () => $read(5))->class);

        $this->fakeUyumsoft(['pdf' => '<html>hata</html>']);
        $this->assertSame(ErrorClass::VALIDATION, $this->providerError(fn () => $read(1024))->class);
    }

    #[Test]
    public function cancel_is_idempotent_and_refuses_e_invoices(): void
    {
        [$tenant, , $order] = $this->trendyolOrder();
        $account = $this->uyumsoftAccount($tenant);
        $sale = $this->newInvoice($tenant, $order->id, ['status' => Invoice::STATUS_ISSUED, 'provider_document_id' => 'ettn-1', 'document_type' => Invoice::TYPE_E_ARCHIVE]);
        $cancel = fn () => $this->asTenant($tenant, fn () => $this->provider($account)->cancel(new Invoice, $sale));

        $this->fakeUyumsoft(['status' => 'Approved']);
        $cancel();
        $this->assertSame('ettn-1', (string) $this->sentXml('CancelEArchiveInvoice')->xpath('//t:request/@InvoiceId')[0]);

        $this->fakeUyumsoft(['status' => 'EArchivedCanceled']);
        $cancel();
        $this->assertNotContains('CancelEArchiveInvoice', $this->actions());

        $sale->document_type = Invoice::TYPE_E_INVOICE;
        $this->fakeUyumsoft(['status' => 'Approved']);
        $this->assertSame(ErrorClass::VALIDATION, $this->providerError($cancel)->class);
        $this->assertSame([], $this->actions());
    }

    #[Test]
    public function books_only_mode_is_refused_and_the_account_keeps_no_books(): void
    {
        [$tenant, , $order] = $this->trendyolOrder();
        $account = $this->uyumsoftAccount($tenant);
        $this->fakeUyumsoft();

        $this->assertFalse($account->keepsBooks());
        $this->assertSame(InvoiceAccount::MODE_E_DOCUMENT, $account->mode());
        $this->assertSame('Uyumsoft', $account->providerName());

        $invoice = $this->newInvoice($tenant, $order->id);
        $this->providerError(fn () => $this->asTenant($tenant, fn () => $this->provider($account)->submit($invoice, $this->draft(), new SubmitOptions(issueEDocument: false))));
        $this->assertSame([], $this->actions());
    }

    /** Gerçek hesapta denenene kadar sunulmaz: ne formu görünür ne rotası açıktır. */
    #[Test]
    public function it_is_hidden_until_enabled_for_a_pilot(): void
    {
        [$tenant, $user] = $this->trendyolOrder();
        $this->fakeUyumsoft();

        $this->actingAs($user)->get('/settings/invoicing')->assertInertia(fn (AssertableInertia $p) => $p->where('uyumsoftAvailable', false));
        $this->actingAs($user)->post('/settings/invoicing/uyumsoft', $this->form())->assertNotFound();
        $this->assertSame([], $this->actions());

        config(['services.erp.unverified_enabled' => ['uyumsoft']]);
        $this->actingAs($user)->get('/settings/invoicing')->assertInertia(fn (AssertableInertia $p) => $p->where('uyumsoftAvailable', true));
    }

    #[Test]
    public function connecting_tries_the_login_first_and_never_shows_the_password(): void
    {
        config(['services.erp.unverified_enabled' => ['uyumsoft']]);
        [$tenant, $user] = $this->trendyolOrder();
        $this->fakeUyumsoft();

        $this->actingAs($user)->post('/settings/invoicing/uyumsoft', $this->form())->assertSessionHas('success');

        $account = $this->asTenant($tenant, fn (): InvoiceAccount => InvoiceAccount::query()->firstOrFail());
        $this->assertSame('9000068418', $account->company_id);
        $this->assertTrue($account->isUsable());
        $this->assertStringStartsWith('https://efatura.uyumsoft.com.tr/', $this->sent[0]->url());

        $page = $this->actingAs($user)->get('/settings/invoicing');
        $page->assertInertia(fn (AssertableInertia $p) => $p->where('account.provider', 'uyumsoft')->where('account.companyName', 'DENEME A.Ş.'));
        $this->assertStringNotContainsString('gizli', (string) $page->getContent());
    }

    /** Uyumsoft'un ret metni kullanıcı adını ve sunucu IP'sini taşır; gösterilmez. */
    #[Test]
    public function a_rejected_login_is_not_saved_and_its_raw_text_is_not_shown(): void
    {
        config(['services.erp.unverified_enabled' => ['uyumsoft']]);
        [$tenant, $user] = $this->trendyolOrder();
        $this->fakeUyumsoft(['whoami' => [500, self::envelope('<s:Fault><faultcode>s:Client</faultcode><faultstring xml:lang="tr-TR">Bu sisteme erişmek için gerekli yetkiniz yok, Kullanıcı: magaza, Ip: 203.0.113.7</faultstring></s:Fault>')]]);

        $this->actingAs($user)->post('/settings/invoicing/uyumsoft', $this->form(['environment' => 'test']))->assertSessionHasErrors('uyumsoft');

        $message = session('errors')->first('uyumsoft');
        $this->assertStringContainsString('kabul edilmedi', $message);
        $this->assertStringNotContainsString('203.0.113.7', $message);
        $this->assertStringStartsWith('https://efatura-test.uyumsoft.com.tr/', $this->sent[0]->url());
        $this->assertSame(0, $this->asTenant($tenant, fn (): int => InvoiceAccount::query()->count()));
        $this->assertArrayNotHasKey('password', (array) session()->getOldInput());
    }

    // ─────────────────────────────────────────────────── yardımcılar

    /** @return array<string, string> */
    private function form(array $overrides = []): array
    {
        return ['username' => 'magaza', 'password' => self::PASSWORD, 'environment' => 'live', ...$overrides];
    }

    private function uyumsoftAccount(Tenant $tenant): InvoiceAccount
    {
        return $this->asTenant($tenant, fn (): InvoiceAccount => InvoiceAccount::query()->create([
            'tenant_id' => $tenant->id,
            'provider' => InvoiceAccount::PROVIDER_UYUMSOFT,
            'credentials' => ['username' => 'magaza', 'password' => self::PASSWORD],
            'company_id' => '9000068418',
            'company_name' => 'DENEME A.Ş.',
            'settings' => ['companies' => [['id' => '9000068418', 'name' => 'DENEME A.Ş.']]],
            'status' => InvoiceAccount::STATUS_CONNECTED,
        ]));
    }

    private function provider(InvoiceAccount $account): UyumsoftInvoiceProvider
    {
        $provider = app(InvoiceProviders::class)->for($account);
        $this->assertInstanceOf(UyumsoftInvoiceProvider::class, $provider);

        return $provider;
    }

    private function newInvoice(Tenant $tenant, string $orderId, array $attributes = []): Invoice
    {
        return $this->asTenant($tenant, fn (): Invoice => Invoice::query()->create([
            'order_id' => $orderId,
            'provider' => InvoiceAccount::PROVIDER_UYUMSOFT,
            'status' => Invoice::STATUS_PENDING,
            ...$attributes,
        ]));
    }

    private function submit(Tenant $tenant, InvoiceAccount $account, string $orderId, InvoiceDraft $draft, string $ref = ''): Invoice
    {
        $invoice = $this->newInvoice($tenant, $orderId, ['ref' => $ref]);
        $this->asTenant($tenant, fn () => $this->provider($account)->submit($invoice, $draft));

        return $this->reload($tenant, $invoice);
    }

    private function reload(Tenant $tenant, Invoice $invoice): Invoice
    {
        return $this->asTenant($tenant, fn (): Invoice => Invoice::query()->findOrFail($invoice->id));
    }

    private function runIssue(Tenant $tenant, Invoice $invoice): void
    {
        (new IssueInvoice($invoice->id, $tenant->id))->withFakeQueueInteractions()
            ->handle(app(AdapterRegistry::class), app(InvoiceProviders::class), app(ChannelErrorText::class));
    }

    private function providerError(\Closure $call): InvoiceProviderException
    {
        try {
            $call();
        } catch (InvoiceProviderException $e) {
            return $e;
        }

        $this->fail('InvoiceProviderException bekleniyordu.');
    }

    private function tcmb(): void
    {
        ExchangeRate::query()->create(['source' => ExchangeRate::SOURCE_TCMB, 'rate_date' => now()->subDay()->toDateString(), 'currency' => 'EUR', 'unit' => 1, 'forex_buying' => '38.1234', 'forex_selling' => '38.2000', 'fetched_at' => now()]);
    }

    /** @param list<InvoiceLine>|null $lines */
    private function draft(bool $company = false, string $taxNumber = '12345678901', ?array $lines = null, string $currency = 'TRY'): InvoiceDraft
    {
        return new InvoiceDraft(
            buyer: new InvoiceBuyer($company ? 'Örnek Ltd. Şti.' : 'Ayşe Yılmaz', $company, $company ? '1234567890' : $taxNumber, $company ? 'Kadıköy' : null, 'Atatürk Cad. No:1', 'İstanbul', 'Kadıköy'),
            lines: $lines ?? [new InvoiceLine('Kahve 250 g', 2, '120.00', 20, 'KHV-1')],
            orderNumber: '10500001',
            orderedAt: new DateTimeImmutable('2026-10-08 10:00:00'),
            platformName: 'Trendyol',
            platformUrl: 'https://www.trendyol.com',
            currency: $currency,
        );
    }

    /** @return list<string> */
    private function actions(): array
    {
        return array_values(array_filter(array_map(self::actionOf(...), $this->sent)));
    }

    private static function actionOf(HttpRequest $request): string
    {
        return trim((string) strrchr($request->header('SOAPAction')[0] ?? '', '/'), '/"');
    }

    private function sentXml(string $action): SimpleXMLElement
    {
        foreach ($this->sent as $request) {
            if (self::actionOf($request) === $action) {
                $xml = simplexml_load_string($request->body());
                $this->assertNotFalse($xml, 'Gönderilen zarf geçerli XML olmalı.');

                foreach ([
                    's' => 'http://schemas.xmlsoap.org/soap/envelope/',
                    't' => 'http://tempuri.org/',
                    'o' => 'http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-wssecurity-secext-1.0.xsd',
                    'cbc' => 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2',
                    'cac' => 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2',
                ] as $prefix => $uri) {
                    $xml->registerXPathNamespace($prefix, $uri);
                }

                return $xml;
            }
        }

        $this->fail("{$action} gönderilmedi.");
    }

    /** @return list<string> */
    private function values(SimpleXMLElement $xml, string $path): array
    {
        return array_map(strval(...), $xml->xpath($path) ?: []);
    }

    private static function envelope(string $body): string
    {
        return '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/"><s:Body>'.$body.'</s:Body></s:Envelope>';
    }

    private static function soapResult(string $action, string $attributes, string $inner = ''): string
    {
        return self::envelope("<{$action}Response xmlns=\"http://tempuri.org/\"><{$action}Result {$attributes}>{$inner}</{$action}Result></{$action}Response>");
    }

    /**
     * Seçenekler İSTEK ANINDA okunur (`Http::fake` üst üste eklenir).
     *
     * @param  array{status?: string, statusRaw?: array{int, string}, send?: array{int, string}, whoami?: array{int, string}, taxpayer?: string, pdf?: string}  $opts
     */
    private function fakeUyumsoft(array $opts = []): void
    {
        $this->sent = [];
        $this->apiOptions = $opts;

        if ($this->apisFaked) {
            return;
        }

        $this->apisFaked = true;
        $ok = 'IsSucceded="true"';

        Http::fake(function (HttpRequest $request) use ($ok) {
            $opts = $this->apiOptions;
            $this->sent[] = $request;

            if (str_contains($request->url(), 'apigw.trendyol.com')) {
                return str_ends_with($request->url(), '/seller-invoice-file')
                    ? Http::response([], 200)
                    : Http::response(['content' => [$this->trendyolPackage()], 'totalPages' => 1]);
            }

            $status = $opts['status'] ?? '';

            [$code, $body] = match (self::actionOf($request)) {
                'WhoAmI' => $opts['whoami'] ?? [200, self::soapResult('WhoAmI', $ok, '<Value><Customer><Name>DENEME A.Ş.</Name><VkTckNo>9000068418</VkTckNo><TaxOffice>ESENLER</TaxOffice><AddressCity>İstanbul</AddressCity><AddressSubDivisionName>Esenler</AddressSubDivisionName><AddressStreetName>Deneme Sok.</AddressStreetName></Customer></Value>')],
                'IsEInvoiceUser' => [200, self::soapResult('IsEInvoiceUser', $ok.' Value="'.($opts['taxpayer'] ?? 'false').'"')],
                'SendInvoice' => $opts['send'] ?? [200, self::soapResult('SendInvoice', $ok, '<Value Id="x" Number="BOX2027000000016" InvoiceScenario="eArchive"/>')],
                'QueryOutboxInvoiceStatus' => $opts['statusRaw'] ?? [200, self::soapResult('QueryOutboxInvoiceStatus', $ok, $status === '' ? '' : '<Value Status="'.$status.'" StatusCode="1" InvoiceId="x" Message="sebep"/>')],
                'GetOutboxInvoice' => [200, self::soapResult('GetOutboxInvoice', $ok, '<Value><Invoice xmlns:cbc="urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2"><cbc:ID>BOX2027000000099</cbc:ID></Invoice></Value>')],
                'GetOutboxInvoicePdf' => [200, self::soapResult('GetOutboxInvoicePdf', $ok, '<Value InvoiceId="x"><Data>'.base64_encode($opts['pdf'] ?? self::PDF_BYTES).'</Data></Value>')],
                'CancelEArchiveInvoice' => [200, self::soapResult('CancelEArchiveInvoice', $ok.' Value="true"')],
                default => [500, 'beklenmeyen istek '.$request->url()],
            };

            return Http::response($body, $code, ['Content-Type' => 'text/xml']);
        });
    }
}
