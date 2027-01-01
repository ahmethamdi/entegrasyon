<?php

declare(strict_types=1);

namespace App\Domain\Invoicing\Providers\Uyumsoft;

use App\Domain\Invoicing\Exceptions\InvoiceProviderException;
use App\Domain\Invoicing\Models\InvoiceAccount;
use App\Domain\Sync\Enums\ErrorClass;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use SimpleXMLElement;

/**
 * Uyumsoft "Integration" SOAP servisi — bir satıcı hesabına bağlı.
 *
 * Kaynak: servisin kendi WSDL'i (`…/Services/Integration?singleWsdl`) ve
 * herkese açık test ortamının yanıtları (01.01.2027). Yetki WS-Security
 * UsernameToken: satıcının Uyumsoft web servis kullanıcı adı ve şifresi.
 *
 * TABAN ADRES SATICIDAN GELMEZ, iki sabitten seçilir (`NilveraClient`
 * kuralı): serbest adres alınsaydı şifre yazılan herhangi bir sunucuya
 * giderdi.
 *
 * `ext-soap` KULLANILMAZ: WSDL'i her süreçte indirip yorumlar ve hata
 * nesnesi istek gövdesini (şifreyi) taşır.
 */
final class UyumsoftClient
{
    public const LIVE_URL = 'https://efatura.uyumsoft.com.tr/Services/Integration';

    public const TEST_URL = 'https://efatura-test.uyumsoft.com.tr/Services/Integration';

    public const NS = 'http://tempuri.org/';

    private const TIMEOUT_SECONDS = 60;

    public function __construct(private readonly InvoiceAccount $account) {}

    /**
     * Kimliği KAYDETMEDEN önce dener; hesabın firmasını döner.
     *
     * @return array{vkn: string, name: string, tax_office: string, city: string, district: string, street: string}
     */
    public static function probe(string $username, string $password, string $environment): array
    {
        return (new self(new InvoiceAccount([
            'provider' => InvoiceAccount::PROVIDER_UYUMSOFT,
            'credentials' => ['username' => $username, 'password' => $password],
            'settings' => [InvoiceAccount::SETTING_ENVIRONMENT => $environment],
        ])))->company();
    }

    public static function endpoint(?string $environment): string
    {
        return $environment === InvoiceAccount::ENVIRONMENT_TEST ? self::TEST_URL : self::LIVE_URL;
    }

    /**
     * Faturayı kesen firma — Uyumsoft'taki kayıttan, elle girilmez.
     *
     * @return array{vkn: string, name: string, tax_office: string, city: string, district: string, street: string}
     */
    public function company(): array
    {
        $customer = $this->call('WhoAmI')->xpath('t:Value/t:Customer')[0] ?? null;
        $fields = $customer?->children(self::NS);
        $get = static fn (string $name): string => trim((string) ($fields?->{$name} ?? ''));

        if ($get('VkTckNo') === '') {
            throw new InvoiceProviderException(ErrorClass::VALIDATION, 'Uyumsoft bu hesap için firma bilgisi döndürmedi.');
        }

        return [
            'vkn' => $get('VkTckNo'),
            'name' => $get('Name') !== '' ? $get('Name') : $get('VkTckNo'),
            'tax_office' => $get('TaxOffice'),
            'city' => $get('AddressCity'),
            'district' => $get('AddressSubDivisionName'),
            'street' => trim($get('AddressStreetName').' '.$get('AddressBuildingNumber')),
        ];
    }

    /**
     * Tek SOAP çağrısı; `{İşlem}Result` öğesini döner (`t:` ve `cbc:` ön
     * ekleri kayıtlı).
     *
     * @param  string  $body  kaçışı yapılmış XML
     *
     * @throws InvoiceProviderException
     */
    public function call(string $action, string $body = ''): SimpleXMLElement
    {
        $username = $this->account->credentials['username'] ?? null;
        $password = $this->account->credentials['password'] ?? null;

        if (! is_string($username) || $username === '' || ! is_string($password) || $password === '') {
            throw new InvoiceProviderException(ErrorClass::AUTHENTICATION, 'Uyumsoft kullanıcı adı ya da şifresi yok; e-fatura ayarlarından yeniden bağlayın.');
        }

        $envelope = '<?xml version="1.0" encoding="utf-8"?>'
            .'<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" xmlns:o="http://docs.oasis-open.org/wss/2004/01/oasis-200401-wss-wssecurity-secext-1.0.xsd">'
            .'<s:Header><o:Security s:mustUnderstand="1"><o:UsernameToken>'
            .'<o:Username>'.self::escape($username).'</o:Username><o:Password>'.self::escape($password).'</o:Password>'
            .'</o:UsernameToken></o:Security></s:Header>'
            .'<s:Body><'.$action.' xmlns="'.self::NS.'">'.$body.'</'.$action.'></s:Body></s:Envelope>';

        try {
            $response = Http::withHeaders(['SOAPAction' => '"'.self::NS.'IIntegration/'.$action.'"'])
                ->withBody($envelope, 'text/xml; charset=utf-8')
                ->timeout(self::TIMEOUT_SECONDS)
                ->connectTimeout(15)
                ->post(self::endpoint($this->account->setting(InvoiceAccount::SETTING_ENVIRONMENT)));
        } catch (ConnectionException) {
            throw new InvoiceProviderException(ErrorClass::NETWORK, 'Uyumsoft\'a ulaşılamadı.');
        }

        if ($response->status() === 429) {
            $retryAfter = $response->header('Retry-After');

            throw new InvoiceProviderException(ErrorClass::RATE_LIMITED, 'Uyumsoft istek sınırı doldu.', is_numeric($retryAfter) ? (int) $retryAfter : null);
        }

        $internal = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($response->body(), SimpleXMLElement::class, LIBXML_NONET | LIBXML_PARSEHUGE);
        libxml_clear_errors();
        libxml_use_internal_errors($internal);

        if ($xml === false) {
            throw new InvoiceProviderException(ErrorClass::SERVER_ERROR, 'Uyumsoft yanıtı okunamadı (HTTP '.$response->status().').');
        }

        self::namespaces($xml);
        $fault = $xml->xpath('//s:Fault')[0] ?? null;

        if ($fault !== null) {
            throw self::faultOf($fault);
        }

        $result = $xml->xpath('//t:'.$action.'Result')[0] ?? null;

        if ($result === null) {
            throw new InvoiceProviderException(ErrorClass::SERVER_ERROR, 'Uyumsoft beklenen yanıtı vermedi (HTTP '.$response->status().').');
        }

        if ((string) $result['IsSucceded'] !== 'true') {
            $message = trim((string) $result['Message']);

            throw new InvoiceProviderException(ErrorClass::VALIDATION, mb_substr('Uyumsoft: '.($message !== '' ? $message : 'istek reddedildi, sebep bildirilmedi'), 0, 500));
        }

        self::namespaces($result);

        return $result;
    }

    /** XML 1.0'da yasak denetim karakterleri de atılır: belge okunamaz olurdu. */
    public static function escape(string $value): string
    {
        return htmlspecialchars(self::clean($value), ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function clean(string $value): string
    {
        return (string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', mb_scrub($value, 'UTF-8'));
    }

    /**
     * Yanlış şifrede yanıt "Bu sisteme erişmek için gerekli yetkiniz yok,
     * Kullanıcı: …, Ip: …" — metin AYNEN gösterilmez: kullanıcı adını ve
     * sunucumuzun IP'sini taşır.
     */
    private static function faultOf(SimpleXMLElement $fault): InvoiceProviderException
    {
        $code = (string) ($fault->faultcode ?? '');
        $text = trim((string) ($fault->faultstring ?? ''));
        $lower = mb_strtolower($text);

        if (str_contains($lower, 'yetkiniz yok') || str_contains($lower, 'security') || str_contains($code, 'Security') || str_contains($code, 'Authentication')) {
            return new InvoiceProviderException(ErrorClass::AUTHENTICATION, 'Uyumsoft kullanıcı adı ya da şifresi kabul edilmedi.');
        }

        return new InvoiceProviderException(
            str_ends_with($code, 'Client') || str_ends_with($code, 'DeserializationFailed') ? ErrorClass::VALIDATION : ErrorClass::SERVER_ERROR,
            mb_substr('Uyumsoft: '.($text !== '' ? $text : 'servis hatası'), 0, 500),
        );
    }

    private static function namespaces(SimpleXMLElement $node): void
    {
        $node->registerXPathNamespace('s', 'http://schemas.xmlsoap.org/soap/envelope/');
        $node->registerXPathNamespace('t', self::NS);
        $node->registerXPathNamespace('cbc', UblInvoiceWriter::CBC);
    }
}
