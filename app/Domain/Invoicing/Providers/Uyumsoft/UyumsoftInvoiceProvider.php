<?php

declare(strict_types=1);

namespace App\Domain\Invoicing\Providers\Uyumsoft;

use App\Domain\Invoicing\Contracts\InvoiceProvider;
use App\Domain\Invoicing\Contracts\ProvidesPdfContent;
use App\Domain\Invoicing\Exceptions\InvoiceProviderException;
use App\Domain\Invoicing\Models\Invoice;
use App\Domain\Invoicing\Support\InvoiceBuyer;
use App\Domain\Invoicing\Support\InvoiceDraft;
use App\Domain\Invoicing\Support\IssueOutcome;
use App\Domain\Invoicing\Support\ReturnDraft;
use App\Domain\Invoicing\Support\SubmitOptions;
use App\Domain\Sync\Enums\ErrorClass;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Str;

/**
 * Uyumsoft ile e-belge — mükellef sorgusu → e-fatura ya da e-arşiv → durum.
 *
 * ⚠️ ETTN BİZDE ÜRETİLİR VE İSTEKTEN ÖNCE SATIRA YAZILIR
 * (`provider_job_id`, Nilvera ile aynı kural). Yeniden denemede ETTN zaten
 * varsa ÖNCE DURUMU SORULUR: belge Uyumsoft'taysa ikinci kez gönderilmez.
 * Durum okunamıyorsa da GÖNDERİLMEZ (istisna yükselir, iş tekrar dener):
 * "bilmiyorum" "gitmedi" sayılsaydı aynı satışa iki RESMÎ belge kesilirdi.
 *
 * MUHASEBE YOKTUR (`InvoiceAccount::keepsBooks`): "yalnız muhasebeye işle"
 * ve iade kaydı burada istenemez.
 *
 * ⚠️ Yalnız herkese açık TEST ortamında denendi; canlı hesapta kesilmiş
 * fatura YOKTUR (`InvoiceAccount::UNVERIFIED`, varsayılan gizli).
 */
final class UyumsoftInvoiceProvider implements InvoiceProvider, ProvidesPdfContent
{
    /** Uyumsoft belgeyi almamış ya da işleyememiş (WSDL `InvoiceStatus`). */
    private const NOT_SENT = ['', 'NotPrepared', 'NotSend', 'Draft'];

    private const CANCELLED = ['Canceled', 'EArchivedCanceled'];

    /** Belge oluştu; GİB'e gönderildi ya da alıcıda. */
    private const ISSUED = ['SentToGib', 'Approved', 'WaitingForAprovement', 'Return'];

    public function __construct(private readonly UyumsoftClient $client) {}

    public function submit(Invoice $invoice, InvoiceDraft $draft, ?SubmitOptions $options = null): void
    {
        if ($options !== null && ! $options->issueEDocument) {
            throw new InvoiceProviderException(ErrorClass::VALIDATION, 'Uyumsoft yalnız e-belge keser; "yalnız muhasebeye işle" kipi kullanılamaz.');
        }

        if ($invoice->provider_job_id !== null && $this->wasReceived((string) $invoice->provider_job_id)) {
            $invoice->forceFill(['status' => Invoice::STATUS_ISSUING])->save();

            return;
        }

        $supplier = $this->client->company();

        if ($invoice->provider_job_id === null) {
            $invoice->forceFill([
                'provider_job_id' => (string) Str::uuid(),
                'document_type' => $this->isEInvoiceUser($draft->buyer) ? Invoice::TYPE_E_INVOICE : Invoice::TYPE_E_ARCHIVE,
            ])->save();
        }

        $uuid = (string) $invoice->provider_job_id;

        try {
            $result = $this->client->call('SendInvoice', $this->envelope($invoice, $draft, $supplier));
        } catch (InvoiceProviderException $e) {
            // Kesin ret: belge oluşmadıysa ETTN bırakılır ki düzeltilen
            // sipariş yeni istekle gidebilsin. Belge oluşmuşsa (önceki istek
            // geç işlendi) ret yalnız tekrarın reddidir.
            if ($e->class === ErrorClass::VALIDATION) {
                if ($this->wasReceived($uuid)) {
                    $invoice->forceFill(['status' => Invoice::STATUS_ISSUING])->save();

                    return;
                }

                $invoice->forceFill(['provider_job_id' => null, 'document_type' => null])->save();
            }

            throw $e;
        }

        $value = $result->xpath('t:Value')[0] ?? null;
        $number = trim((string) ($value['Number'] ?? ''));

        $invoice->forceFill([
            'invoice_number' => $number !== '' ? $number : $invoice->invoice_number,
            'status' => Invoice::STATUS_ISSUING,
        ])->save();
    }

    public function poll(Invoice $invoice): IssueOutcome
    {
        $uuid = $invoice->provider_job_id;

        if ($uuid === null) {
            return IssueOutcome::failed('e-belge isteği gönderilmemiş.');
        }

        ['status' => $status, 'message' => $message] = $this->status($uuid);

        if (in_array($status, self::ISSUED, true)) {
            return IssueOutcome::issued($uuid, $this->number($invoice, $uuid));
        }

        if (in_array($status, self::NOT_SENT, true)) {
            // Numara verildiyse Uyumsoft belgeyi almıştır, kayıt gecikiyordur.
            return $invoice->invoice_number !== null
                ? IssueOutcome::pending()
                : IssueOutcome::failed('Uyumsoft\'ta bu belge yok; fatura gönderilmemiş.');
        }

        return match (true) {
            $status === 'Error', $status === 'Declined' => IssueOutcome::failed('Uyumsoft/GİB belgeyi reddetti: '.($message !== '' ? $message : 'sebep bildirilmedi')),
            in_array($status, self::CANCELLED, true) => IssueOutcome::failed('Belge Uyumsoft\'ta iptal edilmiş.'),
            default => IssueOutcome::pending(),
        };
    }

    /** Uyumsoft adres vermez, dosyanın kendisini verir — `pdfContent`. */
    public function pdfUrl(Invoice $invoice): ?string
    {
        return null;
    }

    public function pdfContent(Invoice $invoice, int $maxBytes): ?string
    {
        $uuid = $invoice->provider_document_id;

        if ($uuid === null) {
            return null;
        }

        $data = (string) ($this->client->call('GetOutboxInvoicePdf', '<invoiceId>'.UyumsoftClient::escape($uuid).'</invoiceId>')->xpath('t:Value/t:Data')[0] ?? '');
        $pdf = (string) base64_decode($data, true);

        if (strlen($pdf) > $maxBytes) {
            throw new InvoiceProviderException(ErrorClass::VALIDATION, 'Fatura PDF\'i kanalın dosya sınırını ('.intdiv($maxBytes, 1024 * 1024).' MB) aşıyor.');
        }

        if (! str_starts_with($pdf, '%PDF-')) {
            throw new InvoiceProviderException(ErrorClass::VALIDATION, 'Uyumsoft\'tan gelen dosya PDF değil.');
        }

        return $pdf;
    }

    /**
     * e-ARŞİV iptali — önce durum okunur: zaten iptal edildiyse iş biter
     * (iş istekten sonra ölmüş olabilir). e-FATURA buradan iptal edilmez.
     */
    public function cancel(Invoice $cancellation, Invoice $sale): void
    {
        $uuid = $sale->provider_document_id ?? $sale->provider_job_id;

        if ($uuid === null) {
            throw new InvoiceProviderException(ErrorClass::VALIDATION, 'İptal edilecek belge Uyumsoft\'ta yok.');
        }

        if ($sale->document_type === Invoice::TYPE_E_INVOICE) {
            throw new InvoiceProviderException(ErrorClass::VALIDATION, 'e-Fatura Uyumsoft\'tan iptal edilemez; alıcının iade faturası kesmesi gerekir.');
        }

        if (in_array($this->status($uuid)['status'], self::CANCELLED, true)) {
            return;
        }

        $this->client->call('CancelEArchiveInvoice', '<request InvoiceId="'.UyumsoftClient::escape($uuid).'" CancelDate="'.self::now()->format('Y-m-d\TH:i:s').'"/>');
    }

    public function recordReturn(Invoice $return, Invoice $sale, ReturnDraft $draft): void
    {
        throw new InvoiceProviderException(ErrorClass::VALIDATION, 'Uyumsoft yalnız e-belge keser; iade kaydını muhasebe programınızda açın.');
    }

    // ─────────────────────────────────────────────────── adımlar

    private static function now(): DateTimeImmutable
    {
        return now('Europe/Istanbul')->toDateTimeImmutable();
    }

    /** Tür alıcının mükellefiyetiyle belirlenir; sorgu düşerse iş tekrar dener, tür TAHMİN edilmez. */
    private function isEInvoiceUser(InvoiceBuyer $buyer): bool
    {
        if (! $buyer->hasRealTaxNumber()) {
            return false;
        }

        $result = $this->client->call('IsEInvoiceUser', '<vknTckn>'.UyumsoftClient::escape($buyer->taxNumber).'</vknTckn>');

        return (string) $result['Value'] === 'true';
    }

    /** "Error" da ALINMIŞ sayılır: sonucu `poll` bildirir ve ETTN'yi iş siler. */
    private function wasReceived(string $uuid): bool
    {
        return ! in_array($this->status($uuid)['status'], self::NOT_SENT, true);
    }

    /** @return array{status: string, message: string} */
    private function status(string $uuid): array
    {
        $value = $this->client->call('QueryOutboxInvoiceStatus', '<invoiceIds><string>'.UyumsoftClient::escape($uuid).'</string></invoiceIds>')->xpath('t:Value')[0] ?? null;

        return ['status' => (string) ($value['Status'] ?? ''), 'message' => trim((string) ($value['Message'] ?? ''))];
    }

    /** Numara gönderim yanıtında gelmediyse (iş yarıda ölmüş) belgeden okunur. */
    private function number(Invoice $invoice, string $uuid): ?string
    {
        if ($invoice->invoice_number !== null && $invoice->invoice_number !== '') {
            return $invoice->invoice_number;
        }

        $number = trim((string) ($this->client->call('GetOutboxInvoice', '<invoiceId>'.UyumsoftClient::escape($uuid).'</invoiceId>')->xpath('t:Value/t:Invoice/cbc:ID')[0] ?? ''));

        return $number !== '' ? $number : null;
    }

    /** @param array{vkn: string, name: string, tax_office: string, city: string, district: string, street: string} $supplier */
    private function envelope(Invoice $invoice, InvoiceDraft $draft, array $supplier): string
    {
        $e = UyumsoftClient::escape(...);
        $now = self::now();
        $eInvoice = $invoice->document_type === Invoice::TYPE_E_INVOICE;

        $xml = '<invoices><InvoiceInfo LocalDocumentId="'.$e($invoice->id).'">'
            .(new UblInvoiceWriter)->write($draft, $supplier, (string) $invoice->provider_job_id, $eInvoice, $now)
            .'<TargetCustomer VknTckn="'.$e($draft->buyer->taxNumber).'" Title="'.$e($draft->buyer->name).'"/>';

        if (! $eInvoice) {
            // GİB: internetten satışta ZORUNLU. Taşıyıcı sipariş anında belli
            // değil; gönderim tarihi olarak fatura tarihi yazılır.
            $xml .= '<EArchiveInvoiceInfo DeliveryType="Electronic"><InternetSalesInfo>'
                .'<WebAddress>'.$e($draft->platformUrl).'</WebAddress>'
                .'<PaymentMidierName>'.$e($draft->platformName).'</PaymentMidierName>'
                .'<PaymentType>'.$e($draft->paymentType).'</PaymentType>'
                .'<PaymentDate>'.$draft->orderedAt->setTimezone(new DateTimeZone('Europe/Istanbul'))->format('Y-m-d\TH:i:s').'</PaymentDate>'
                .'<ShipmentInfo><SendDate>'.$now->format('Y-m-d\TH:i:s').'</SendDate></ShipmentInfo>'
                .'</InternetSalesInfo></EArchiveInvoiceInfo>';
        }

        return $xml.'<Scenario>'.($eInvoice ? 'eInvoice' : 'eArchive').'</Scenario>'
            .'<CreateDateUtc>'.$now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s').'</CreateDateUtc></InvoiceInfo></invoices>';
    }
}
