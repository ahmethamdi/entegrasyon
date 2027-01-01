<?php

declare(strict_types=1);

namespace App\Domain\Invoicing\Providers\Uyumsoft;

use App\Domain\Invoicing\Support\InvoiceBuyer;
use App\Domain\Invoicing\Support\InvoiceDraft;
use App\Domain\Invoicing\Support\InvoiceLine;
use App\Domain\Invoicing\Support\TcmbInvoiceRate;
use DateTimeImmutable;
use DateTimeZone;
use XMLWriter;

/**
 * UBL-TR 1.2 satış faturası gövdesi.
 *
 * ⚠️ ÖĞE SIRASI XSD SIRASIDIR ve değiştirilemez: Uyumsoft'un .NET
 * çözücüsü sırası bozuk öğeyi HATA VERMEDEN atlar — fatura eksik alanla
 * kesilirdi.
 *
 * TUTARLAR KURUŞ TAMSAYISIYLA (`NilveraInvoiceProvider::lines` kuralı):
 * müşterinin ödediği KDV dahil tutar esastır, net geriye hesaplanır, KDV
 * farktır; ödenecek tutar kuruşu kuruşuna `InvoiceDraft::grossTotal` olur.
 *
 * `cbc:ID` BOŞ gider: fatura numarasını Uyumsoft satıcının kendi
 * serisinden verir.
 */
final class UblInvoiceWriter
{
    public const CBC = 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2';

    private const CAC = 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2';

    private XMLWriter $w;

    private string $currency = 'TRY';

    /**
     * @param  array{vkn: string, name: string, tax_office: string, city: string, district: string, street: string}  $supplier
     */
    public function write(InvoiceDraft $draft, array $supplier, string $uuid, bool $eInvoice, DateTimeImmutable $now): string
    {
        $tz = new DateTimeZone('Europe/Istanbul');
        $now = $now->setTimezone($tz);
        $this->currency = strtoupper($draft->currency);
        $rate = $this->currency === 'TRY' ? null : TcmbInvoiceRate::for($this->currency);

        $lines = array_map(self::amounts(...), $draft->lines);
        $net = array_sum(array_column($lines, 'net'));
        $vat = array_sum(array_column($lines, 'vat'));
        $byRate = [];

        foreach ($draft->lines as $i => $line) {
            $byRate[$line->vatRate]['net'] = ($byRate[$line->vatRate]['net'] ?? 0) + $lines[$i]['net'];
            $byRate[$line->vatRate]['vat'] = ($byRate[$line->vatRate]['vat'] ?? 0) + $lines[$i]['vat'];
        }

        $this->w = new XMLWriter;
        $this->w->openMemory();
        $this->w->startElement('Invoice');
        $this->w->writeAttribute('xmlns', UyumsoftClient::NS);
        $this->w->writeAttribute('xmlns:cbc', self::CBC);
        $this->w->writeAttribute('xmlns:cac', self::CAC);

        $this->cbc('UBLVersionID', '2.1');
        $this->cbc('CustomizationID', 'TR1.2');
        $this->cbc('ProfileID', $eInvoice ? 'TEMELFATURA' : 'EARSIVFATURA');
        $this->cbc('ID', '');
        $this->cbc('CopyIndicator', 'false');
        $this->cbc('UUID', $uuid);
        $this->cbc('IssueDate', $now->format('Y-m-d'));
        $this->cbc('IssueTime', $now->format('H:i:s'));
        $this->cbc('InvoiceTypeCode', 'SATIS');
        $this->cbc('Note', "{$draft->platformName} siparişi {$draft->orderNumber}");
        $this->cbc('DocumentCurrencyCode', $this->currency);
        $this->cbc('LineCountNumeric', (string) count($draft->lines));

        $this->cac('OrderReference', function () use ($draft, $tz): void {
            $this->cbc('ID', $draft->orderNumber);
            $this->cbc('IssueDate', $draft->orderedAt->setTimezone($tz)->format('Y-m-d'));
        });

        $this->cac('AccountingSupplierParty', fn () => $this->cac('Party', fn () => $this->supplier($supplier)));
        $this->cac('AccountingCustomerParty', fn () => $this->cac('Party', fn () => $this->buyer($draft->buyer)));

        if ($rate !== null) {
            $this->cac('PricingExchangeRate', function () use ($rate, $now): void {
                $this->cbc('SourceCurrencyCode', $this->currency);
                $this->cbc('TargetCurrencyCode', 'TRY');
                $this->cbc('CalculationRate', rtrim(rtrim(number_format($rate, 6, '.', ''), '0'), '.'));
                $this->cbc('Date', $now->format('Y-m-d'));
            });
        }

        $this->taxTotal($vat, $byRate);

        $this->cac('LegalMonetaryTotal', function () use ($net, $vat): void {
            $this->amount('LineExtensionAmount', $net);
            $this->amount('TaxExclusiveAmount', $net);
            $this->amount('TaxInclusiveAmount', $net + $vat);
            $this->amount('AllowanceTotalAmount', 0);
            $this->amount('PayableAmount', $net + $vat);
        });

        foreach ($draft->lines as $i => $line) {
            $this->line($i + 1, $line, $lines[$i]);
        }

        $this->w->endElement();

        return $this->w->outputMemory();
    }

    /** @return array{net: int, vat: int} */
    private static function amounts(InvoiceLine $line): array
    {
        $gross = (int) round((float) $line->grossUnitPrice * 100) * $line->quantity;
        $net = (int) round($gross / (1 + $line->vatRate / 100));

        return ['net' => $net, 'vat' => $gross - $net];
    }

    /** @param array<string, string> $supplier */
    private function supplier(array $supplier): void
    {
        $this->identity($supplier['vkn']);
        $this->cac('PartyName', fn () => $this->cbc('Name', $supplier['name']));
        $this->address($supplier['street'], $supplier['district'], $supplier['city'], 'TR');
        $this->taxOffice($supplier['tax_office'] !== '' ? $supplier['tax_office'] : '-');

        // Şahıs şirketi TCKN ile kayıtlıdır; şema kişi adını ister.
        if (strlen($supplier['vkn']) === 11) {
            $this->person($supplier['name']);
        }
    }

    private function buyer(InvoiceBuyer $buyer): void
    {
        $this->identity($buyer->taxNumber);

        if (strlen($buyer->taxNumber) === 10) {
            $this->cac('PartyName', fn () => $this->cbc('Name', $buyer->name));
        }

        $this->address($buyer->address, $buyer->district ?? $buyer->city ?? '', $buyer->city ?? '', $buyer->countryCode);

        if ($buyer->taxOffice !== null) {
            $this->taxOffice($buyer->taxOffice);
        }

        if ($buyer->phone !== null || $buyer->email !== null) {
            $this->cac('Contact', function () use ($buyer): void {
                if ($buyer->phone !== null) {
                    $this->cbc('Telephone', $buyer->phone);
                }

                if ($buyer->email !== null) {
                    $this->cbc('ElectronicMail', $buyer->email);
                }
            });
        }

        if (strlen($buyer->taxNumber) !== 10) {
            $this->person($buyer->name);
        }
    }

    private function identity(string $number): void
    {
        $this->cac('PartyIdentification', fn () => $this->cbc('ID', $number, ['schemeID' => strlen($number) === 10 ? 'VKN' : 'TCKN']));
    }

    private function address(string $street, string $district, string $city, string $country): void
    {
        $this->cac('PostalAddress', function () use ($street, $district, $city, $country): void {
            $this->cbc('StreetName', $street !== '' ? $street : '-');
            $this->cbc('CitySubdivisionName', $district !== '' ? $district : '-');
            $this->cbc('CityName', $city !== '' ? $city : '-');
            $this->cac('Country', function () use ($country): void {
                $this->cbc('IdentificationCode', $country);
                $this->cbc('Name', $country === 'TR' ? 'Türkiye' : $country);
            });
        });
    }

    private function taxOffice(string $name): void
    {
        $this->cac('PartyTaxScheme', fn () => $this->cac('TaxScheme', fn () => $this->cbc('Name', $name)));
    }

    /** Kanal tek ad alanı verir; son sözcük soyad sayılır, tek sözcükte "-". */
    private function person(string $name): void
    {
        $parts = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: ['-'];
        $family = count($parts) > 1 ? array_pop($parts) : '-';

        $this->cac('Person', function () use ($parts, $family): void {
            $this->cbc('FirstName', implode(' ', $parts));
            $this->cbc('FamilyName', $family);
        });
    }

    /** @param array{net: int, vat: int} $amounts */
    private function line(int $no, InvoiceLine $line, array $amounts): void
    {
        $this->cac('InvoiceLine', function () use ($no, $line, $amounts): void {
            $this->cbc('ID', (string) $no);
            $this->cbc('InvoicedQuantity', (string) $line->quantity, ['unitCode' => 'C62']);
            $this->amount('LineExtensionAmount', $amounts['net']);
            $this->taxTotal($amounts['vat'], [$line->vatRate => $amounts]);
            $this->cac('Item', function () use ($line): void {
                $this->cbc('Name', mb_substr($line->description, 0, 250));

                if ($line->sku !== null && $line->sku !== '') {
                    $this->cac('SellersItemIdentification', fn () => $this->cbc('ID', $line->sku));
                }
            });
            $this->cac('Price', fn () => $this->cbc('PriceAmount', $line->netUnitPrice(), ['currencyID' => $this->currency]));
        });
    }

    /** @param array<int, array{net: int, vat: int}> $byRate */
    private function taxTotal(int $vat, array $byRate): void
    {
        $this->cac('TaxTotal', function () use ($vat, $byRate): void {
            $this->amount('TaxAmount', $vat);

            foreach ($byRate as $rate => $sub) {
                $this->cac('TaxSubtotal', function () use ($rate, $sub): void {
                    $this->amount('TaxableAmount', $sub['net']);
                    $this->amount('TaxAmount', $sub['vat']);
                    $this->cbc('Percent', (string) $rate);
                    $this->cac('TaxCategory', function () use ($rate): void {
                        // GİB: %0 KDV'de muafiyet kodu zorunlu (351: istisna olmayan diğer).
                        if ($rate === 0) {
                            $this->cbc('TaxExemptionReasonCode', '351');
                            $this->cbc('TaxExemptionReason', 'KDV - İstisna Olmayan Diğer');
                        }

                        $this->cac('TaxScheme', function (): void {
                            $this->cbc('Name', 'KDV');
                            $this->cbc('TaxTypeCode', '0015');
                        });
                    });
                });
            }
        });
    }

    private function amount(string $name, int $cents): void
    {
        $this->cbc($name, sprintf('%d.%02d', intdiv($cents, 100), $cents % 100), ['currencyID' => $this->currency]);
    }

    /** @param array<string, string> $attributes */
    private function cbc(string $name, string $value, array $attributes = []): void
    {
        $this->w->startElement('cbc:'.$name);

        foreach ($attributes as $key => $attribute) {
            $this->w->writeAttribute($key, $attribute);
        }

        $this->w->text(UyumsoftClient::clean($value));
        $this->w->endElement();
    }

    private function cac(string $name, callable $children): void
    {
        $this->w->startElement('cac:'.$name);
        $children();
        $this->w->endElement();
    }
}
