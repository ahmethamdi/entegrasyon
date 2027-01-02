<?php

declare(strict_types=1);

namespace App\Domain\Channels\Adapters\Pttavm;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * PttAVM SOAP 1.1 zarfları ve yanıt okuma. Saf sınıf: ağ ve kasa yok.
 *
 * Kaynak: https://ws.pttavm.com:93/service.svc?singleWsdl (herkese açık),
 * ayrıntı `docs/PTTAVM-API-NOTLARI.md`.
 *
 * WCF DataContract okuyucusu alanları ALFABETİK sırada bekler ve sırası
 * bozuk alanı SESSİZCE yok sayar. Kalem alanları bu yüzden burada sıralanır;
 * çağıranın dizisinin sırasına güvenilmez.
 */
final class PttavmSoap
{
    private const NS_ENVELOPE = 'http://schemas.xmlsoap.org/soap/envelope/';

    private const NS_SERVICE = 'http://tempuri.org/';

    private const NS_REQUESTS = 'http://schemas.datacontract.org/2004/07/ePttAVMService.Model.Requests';

    private const NS_ARRAYS = 'http://schemas.microsoft.com/2003/10/Serialization/Arrays';

    private const NS_WSSE = 'http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-wssecurity-secext-1.0.xsd';

    private const NS_WSU = 'http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-wssecurity-utility-1.0.xsd';

    private const PASSWORD_TEXT = 'http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-username-token-profile-1.0#PasswordText';

    public static function action(string $operation): string
    {
        return '"'.self::NS_SERVICE.'IService/'.$operation.'"';
    }

    public static function sellerInfo(): string
    {
        return '<t:KullaniciTedarikciBilgisiGetir/>';
    }

    /**
     * Ürün listesinin bir sayfası.
     *
     * Öteki `Search*` alanları GÖNDERİLMEZ: değerlerinin anlamı belgede
     * doğrulanmadı ve şemada hepsi isteğe bağlı (`minOccurs=0`).
     */
    public static function productList(int $page): string
    {
        return '<t:StokKontrolListesi><t:SearchPage>'.$page.'</t:SearchPage></t:StokKontrolListesi>';
    }

    /** @param list<string> $barcodes */
    public static function barcodeCheck(array $barcodes): string
    {
        $items = implode('', array_map(
            static fn (string $barcode): string => '<a:string>'.self::escape($barcode).'</a:string>',
            $barcodes,
        ));

        return '<t:BarkodKontrolBulk><t:Barkod xmlns:a="'.self::NS_ARRAYS.'">'.$items.'</t:Barkod></t:BarkodKontrolBulk>';
    }

    /** @param list<array<string, string|int|bool>> $items */
    public static function updateStockPrice(array $items): string
    {
        $xml = '';

        foreach ($items as $item) {
            ksort($item, SORT_STRING);
            $xml .= '<r:ProductStockPriceRequest>';

            foreach ($item as $field => $value) {
                $text = is_bool($value) ? ($value ? 'true' : 'false') : self::escape((string) $value);
                $xml .= "<r:{$field}>{$text}</r:{$field}>";
            }

            $xml .= '</r:ProductStockPriceRequest>';
        }

        return '<t:UpdateProductsStockPrice><t:items xmlns:r="'.self::NS_REQUESTS.'">'.$xml.'</t:items></t:UpdateProductsStockPrice>';
    }

    public static function trackingResult(string $trackingId): string
    {
        return '<t:GetProductsTrackingResult><t:trackingId>'.self::escape($trackingId).'</t:trackingId></t:GetProductsTrackingResult>';
    }

    /**
     * WS-Security `UsernameToken` + `Timestamp` taşıyan tam zarf.
     *
     * Şifre CDATA içinde ve HAM yazılır: istek günlüğü (`api_calls`) kasadaki
     * sırrı düz değeriyle arayıp maskeler. `&` ya da `<` içeren bir şifre
     * `&amp;` diye kaçışlansaydı maske onu bulamaz ve şifre günlüğe düşerdi.
     */
    public static function envelope(string $body, string $username, string $password, DateTimeImmutable $now): string
    {
        $now = $now->setTimezone(new DateTimeZone('UTC'));
        $created = $now->format('Y-m-d\TH:i:s\Z');
        $expires = $now->modify('+5 minutes')->format('Y-m-d\TH:i:s\Z');

        return '<?xml version="1.0" encoding="utf-8"?>'
            .'<s:Envelope xmlns:s="'.self::NS_ENVELOPE.'" xmlns:t="'.self::NS_SERVICE.'"><s:Header>'
            .'<wsse:Security s:mustUnderstand="1" xmlns:wsse="'.self::NS_WSSE.'" xmlns:wsu="'.self::NS_WSU.'">'
            .'<wsu:Timestamp wsu:Id="TS-1"><wsu:Created>'.$created.'</wsu:Created><wsu:Expires>'.$expires.'</wsu:Expires></wsu:Timestamp>'
            .'<wsse:UsernameToken wsu:Id="UT-1"><wsse:Username>'.self::escape($username).'</wsse:Username>'
            .'<wsse:Password Type="'.self::PASSWORD_TEXT.'">'.self::cdata($password).'</wsse:Password></wsse:UsernameToken>'
            .'</wsse:Security></s:Header><s:Body>'.$body.'</s:Body></s:Envelope>';
    }

    /**
     * `<XResult>` düğümünü diziye çevirir.
     *
     * @return array<string, mixed>|list<array<string, mixed>>|null Sonuç `nil` ise null
     *
     * @throws PttavmSoapFault Fault, bozuk XML ya da sonuç düğümünün olmaması
     */
    public static function result(string $xml, string $operation): ?array
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $loaded = $xml !== '' && $document->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        // DOCTYPE taşıyan yanıt reddedilir: SOAP'ta yeri yoktur ve varlık
        // genişletme saldırısının tek yoludur.
        if (! $loaded || $document->doctype !== null) {
            throw new PttavmSoapFault('PttAVM yanıtı okunamadı (XML değil).', PttavmSoapFault::UNREADABLE);
        }

        $xpath = new DOMXPath($document);
        $fault = $xpath->query('/*[local-name()="Envelope"]/*[local-name()="Body"]/*[local-name()="Fault"]')->item(0);

        if ($fault instanceof DOMElement) {
            $code = trim((string) $xpath->evaluate('string(./*[local-name()="faultcode"])', $fault));
            $text = trim((string) $xpath->evaluate('string(./*[local-name()="faultstring"])', $fault));

            throw new PttavmSoapFault('PttAVM: '.mb_substr($text !== '' ? $text : 'bilinmeyen hata', 0, 400), $code);
        }

        $node = $xpath->query('/*[local-name()="Envelope"]/*[local-name()="Body"]/*[local-name()="'.$operation.'Response"]/*[local-name()="'.$operation.'Result"]')->item(0);

        if (! $node instanceof DOMElement) {
            throw new PttavmSoapFault("PttAVM yanıtında {$operation} sonucu yok.", PttavmSoapFault::UNREADABLE);
        }

        $value = self::toValue($node);

        return is_array($value) ? $value : null;
    }

    /**
     * Öğe → değer. Aynı adlı çocuklar (ya da `ArrayOf…` sarmalı) liste olur.
     *
     * @return array<string, mixed>|string|null
     */
    private static function toValue(DOMElement $node): array|string|null
    {
        if (strtolower($node->getAttributeNS('http://www.w3.org/2001/XMLSchema-instance', 'nil')) === 'true') {
            return null;
        }

        $children = [];

        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $children[(string) $child->localName][] = self::toValue($child);
            }
        }

        if ($children === []) {
            return trim($node->textContent);
        }

        return array_map(static fn (array $values): mixed => count($values) === 1 ? $values[0] : $values, $children);
    }

    /**
     * `{Ad: [..]}` ya da tek öğeli `{Ad: {..}}` sarmalını listeye açar.
     *
     * @return list<array<string, mixed>>
     */
    public static function rows(mixed $wrapper, string $name): array
    {
        $value = is_array($wrapper) ? ($wrapper[$name] ?? null) : null;

        if (! is_array($value)) {
            return [];
        }

        return array_values(array_filter(array_is_list($value) ? $value : [$value], 'is_array'));
    }

    /** @return list<string> */
    public static function strings(mixed $wrapper): array
    {
        $value = is_array($wrapper) ? ($wrapper['string'] ?? null) : null;

        return array_values(array_filter(
            array_map(static fn (mixed $v): string => is_string($v) ? trim($v) : '', is_array($value) ? $value : [$value]),
            static fn (string $v): bool => $v !== '',
        ));
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private static function cdata(string $value): string
    {
        return '<![CDATA['.str_replace(']]>', ']]]]><![CDATA[>', $value).']]>';
    }
}
