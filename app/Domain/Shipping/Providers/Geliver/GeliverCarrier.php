<?php

declare(strict_types=1);

namespace App\Domain\Shipping\Providers\Geliver;

use App\Domain\Shipping\Contracts\Carrier;
use App\Domain\Shipping\Exceptions\CarrierException;
use App\Domain\Shipping\Models\CarrierAccount;
use App\Domain\Shipping\Support\CreatedShipment;
use App\Domain\Shipping\Support\JsonTransport;
use App\Domain\Shipping\Support\ShipmentRequest;
use App\Domain\Shipping\Support\TrackingResult;
use App\Domain\Shipping\Support\TurkishProvinces;
use App\Domain\Sync\Enums\ErrorClass;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Geliver — kargo toplayıcısı (REST/JSON, tek API anahtarı).
 *
 * Kaynak: docs.geliver.io (2 Oca 2027 okundu; docs/GELIVER-API-NOTLARI.md).
 * GERÇEK HESAPLA DENENMEDİ → `CarrierAccount::UNVERIFIED`, varsayılan gizli.
 *
 *   GET    /organizations/me        anahtar doğru mu + varsayılan gönderici adresi
 *   POST   /transactions            etiketi SATIN ALIR (bakiyeden düşer)
 *   GET    /shipments?orderNumber=  anahtarımızla arama
 *   GET    /shipments/{id}          takip numarası ve durum
 *   DELETE /shipments/{id}          iptal
 *
 * İDEMPOTENS: Geliver'de istemci anahtarı YOKTUR; aynı istek iki kez
 * giderse iki etiket parası ödenir. Bu yüzden `orderNumber` alanına
 * satıcının sipariş numarası değil BİZİM anahtarımız yazılır ve satın
 * almadan ÖNCE o anahtarla sorulur (Aras'taki "önce sor"). Sipariş
 * numarası etikette ürün satırında durur.
 *
 * TEST GÖNDERİSİ kargoda HİÇ ilerletilmez: Geliver onu her sorguda
 * kendiliğinden "teslim edildi"ye taşır ve sahte takip numarası kanala,
 * oradan gerçek müşteriye giderdi.
 */
final class GeliverCarrier implements Carrier
{
    /** Satın alınmamış taslaklar: etiketi yoktur, parası ödenmemiştir. */
    private const UNPAID = ['CREATED', 'GOT_OFFERS'];

    private const FAILED = 'FAILED';

    private const LIST_LIMIT = 50;

    public function __construct(private readonly JsonTransport $http) {}

    public function supportsTracking(): bool
    {
        return true;
    }

    public function verify(CarrierAccount $account): void
    {
        $me = $this->call($account, 'GET', '/organizations/me')['data'];

        if (! is_string($me['organizationID'] ?? null) || $me['organizationID'] === '') {
            throw new CarrierException(ErrorClass::SERVER_ERROR, 'Geliver hesap bilgisini vermedi.');
        }

        // Gönderici adresi yoksa HER gönderi reddedilirdi; bağlarken söylenir.
        if ($account->credential('sender_address_id') === null && ! filled($me['defaultSenderAddressID'] ?? null)) {
            throw new CarrierException(ErrorClass::VALIDATION, 'Geliver hesabınızda varsayılan gönderici adresi yok. Geliver panelinde bir gönderici adresi ekleyip varsayılan yapın.');
        }
    }

    public function create(CarrierAccount $account, ShipmentRequest $request): CreatedShipment
    {
        $body = $this->body($account, $request);
        $existing = $this->find($account, $request->cargoKey);

        if ($existing !== null && in_array($existing['statusCode'] ?? null, self::UNPAID, true)) {
            // Yarım kalmış taslak (ör. bakiye yetmedi): önce kapatılır ki iki
            // gönderi yaşamasın; bu arada satın alındıysa iptal onu da kapatır.
            $this->call($account, 'DELETE', '/shipments/'.rawurlencode((string) $existing['id']));
            $existing = null;
        }

        if ($existing !== null) {
            // Önceki deneme satın almış: ikinci etiket YOK, belgeyi iste.
            $shipment = $this->shipment($account, (string) $existing['id']);
        } else {
            $data = $this->call($account, 'POST', '/transactions', $body)['data'];
            $shipment = is_array($data['shipment'] ?? null) ? $data['shipment'] : [];
        }

        $id = (string) ($shipment['id'] ?? '');

        if ($id === '') {
            // Satın alınmış olabilir; yeniden deneme önce sorar.
            throw new CarrierException(ErrorClass::SERVER_ERROR, 'Geliver gönderi numarası vermedi.');
        }

        $this->remember($account, $request->cargoKey, $id);

        $service = is_string($shipment['providerServiceCode'] ?? null) ? $shipment['providerServiceCode'] : $account->credential('service_code');

        return new CreatedShipment(
            trackingNumber: $this->isTest($account, $shipment) ? null : self::text($shipment['trackingNumber'] ?? null),
            labelPdf: base64_encode($this->label($account, $id, self::text($shipment['labelURL'] ?? null))),
            carrierName: GeliverServices::carrierName($service),
        );
    }

    public function track(CarrierAccount $account, string $cargoKey): TrackingResult
    {
        $id = $this->idOf($account, $cargoKey);

        if ($id === null) {
            throw new CarrierException(ErrorClass::NOT_FOUND, 'Gönderi Geliver\'de bulunamadı.');
        }

        $shipment = $this->shipment($account, $id);
        $tracking = is_array($shipment['trackingStatus'] ?? null) ? $shipment['trackingStatus'] : [];
        $code = self::text($tracking['trackingStatusCode'] ?? null);
        $text = implode(' · ', array_filter([self::text($tracking['statusDetails'] ?? null), self::text($tracking['locationName'] ?? null)]));
        $state = self::isCancelled($shipment) ? TrackingResult::CANCELLED : self::stateOf($code);

        if ($this->isTest($account, $shipment)) {
            return new TrackingResult(
                state: $state === TrackingResult::CANCELLED ? $state : TrackingResult::WAITING,
                carrierStatus: $code,
                carrierText: trim('TEST · '.$text, ' ·'),
            );
        }

        $url = self::text($shipment['trackingUrl'] ?? null);

        return new TrackingResult(
            state: $state,
            carrierStatus: $code,
            carrierText: $text === '' ? null : $text,
            trackingNumber: self::text($shipment['trackingNumber'] ?? null),
            trackingUrl: $url !== null && preg_match('#^https?://#i', $url) === 1 ? $url : 'https://app.geliver.io/tracking/'.rawurlencode($id),
        );
    }

    public function cancel(CarrierAccount $account, string $cargoKey): void
    {
        $id = $this->idOf($account, $cargoKey);

        if ($id === null) {
            // "Yok" iptal kanıtı değildir: parası ödenmiş etiket yaşıyor olabilir.
            throw new CarrierException(ErrorClass::VALIDATION, 'Gönderi Geliver\'de bulunamadı; Geliver panelinden kontrol edin.');
        }

        try {
            $this->call($account, 'DELETE', '/shipments/'.rawurlencode($id));
        } catch (CarrierException $e) {
            // Belge, zaten iptal edilmiş gönderide ne döndüğünü YAZMIYOR → sorulur.
            if ($e->class === ErrorClass::VALIDATION && self::isCancelled($this->shipment($account, $id))) {
                return;
            }

            throw $e;
        }
    }

    /**
     * Belge · tracking_status_codes. FAILURE (kayıp/teslim edilemedi) ve
     * RETURNED da paketin firmada olduğunu söyler → kargoda sayılır.
     */
    public static function stateOf(?string $code): string
    {
        return match ($code) {
            'PRE_TRANSIT' => TrackingResult::WAITING,
            'TRANSIT', 'FAILURE', 'RETURNED' => TrackingResult::SHIPPED,
            'DELIVERED' => TrackingResult::DELIVERED,
            'CANCELED' => TrackingResult::CANCELLED,
            default => TrackingResult::UNKNOWN,
        };
    }

    /** @return array<string, mixed> */
    private function body(CarrierAccount $account, ShipmentRequest $request): array
    {
        $r = $request->recipient;
        $phone = $r->nationalPhone();
        $province = TurkishProvinces::plate($r->city);

        if ($request->packageCount > 1) {
            throw new CarrierException(ErrorClass::VALIDATION, 'Geliver tek istekte tek paket kabul ediyor.');
        }

        if ($phone === '') {
            throw new CarrierException(ErrorClass::VALIDATION, 'Alıcı telefonu yok; Geliver alıcı telefonunu zorunlu tutuyor.');
        }

        if ($province === null || $r->district === '') {
            throw new CarrierException(ErrorClass::VALIDATION, 'Alıcının ili ya da ilçesi anlaşılamadı; Geliver yalnız Türkiye içi adrese gönderi açıyor.');
        }

        $size = [];

        foreach (['length' => 'package_length', 'width' => 'package_width', 'height' => 'package_height', 'weight' => 'package_weight'] as $key => $field) {
            $value = str_replace(',', '.', (string) $account->credential($field));

            if (! is_numeric($value) || (float) $value <= 0) {
                throw new CarrierException(ErrorClass::VALIDATION, 'Geliver hesabında koli ölçüsü ya da ağırlığı eksik; kargo ayarlarından tamamlayın.');
            }

            $size[$key] = $value;
        }

        $test = $account->environment === CarrierAccount::ENV_TEST;
        $service = (string) $account->credential('service_code');

        if (! $test && GeliverServices::carrierName($service) === null) {
            throw new CarrierException(ErrorClass::VALIDATION, 'Geliver için kargo firması seçilmemiş; kargo ayarlarından seçin.');
        }

        return [
            'providerServiceCode' => $test ? GeliverServices::TEST : $service,
            'shipment' => [
                'test' => $test,
                ...($account->credential('sender_address_id') !== null ? ['senderAddressID' => $account->credential('sender_address_id')] : []),
                'recipientAddress' => array_filter([
                    'name' => mb_substr($r->name, 0, 100),
                    'email' => $r->email,
                    'phone' => '+9'.$phone,
                    'address1' => mb_substr($r->address, 0, 250),
                    'countryCode' => 'TR',
                    'cityCode' => $province,
                    'districtName' => $r->district,
                ], static fn ($v): bool => $v !== null && $v !== ''),
                ...$size,
                'distanceUnit' => 'cm',
                'massUnit' => 'kg',
                'items' => [['title' => mb_substr('Sipariş '.$request->orderNumber, 0, 120), 'quantity' => 1]],
                'productPaymentOnDelivery' => false,
                'hidePackageContentOnTag' => false,
                'order' => [
                    'sourceCode' => 'API',
                    'sourceIdentifier' => rtrim((string) config('app.url'), '/'),
                    'orderNumber' => $request->cargoKey,
                    'totalAmount' => (int) round((float) ($request->orderTotal ?? 0)),
                    'totalAmountCurrency' => $request->currency === null || $request->currency === 'TRY' ? 'TL' : $request->currency,
                ],
            ],
        ];
    }

    /**
     * Anahtarımızla açılmış, iptal edilmemiş gönderi; yoksa null.
     *
     * Süzgecin çalıştığı SONUÇTAN doğrulanır: dönen satırların hiçbiri
     * bizim anahtarımızı taşımıyorsa Geliver süzgeci yok saymıştır ve
     * "yok" denemez; denseydi ikinci etiket satın alınırdı.
     *
     * @return array<string, mixed>|null
     */
    private function find(CarrierAccount $account, string $cargoKey, bool $includeCancelled = false): ?array
    {
        $reply = $this->call($account, 'GET', '/shipments?'.http_build_query(['orderNumber' => $cargoKey, 'limit' => self::LIST_LIMIT, 'page' => 1]));
        $rows = array_values(array_filter($reply['data'], 'is_array'));
        $mine = array_values(array_filter($rows, static fn (array $row): bool => ($row['order']['orderNumber'] ?? null) === $cargoKey && filled($row['id'] ?? null)));

        if ($rows !== [] && $mine === []) {
            throw new CarrierException(ErrorClass::VALIDATION, 'Geliver gönderi aramasını beklenen biçimde yanıtlamadı; çift etiket alınmaması için gönderi açılmadı.');
        }

        $live = array_values(array_filter($mine, static fn (array $row): bool => ! self::isCancelled($row) && ($row['statusCode'] ?? null) !== self::FAILED));

        // Parası ödenmiş olan taslaktan önce gelir.
        usort($live, static fn (array $a, array $b): int => (int) in_array($a['statusCode'] ?? null, self::UNPAID, true) <=> (int) in_array($b['statusCode'] ?? null, self::UNPAID, true));

        return $live[0] ?? ($includeCancelled ? ($mine[0] ?? null) : null);
    }

    private function idOf(CarrierAccount $account, string $cargoKey): ?string
    {
        $cached = Cache::get($this->idKey($account, $cargoKey));

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $found = $this->find($account, $cargoKey, includeCancelled: true);

        if ($found === null) {
            return null;
        }

        $this->remember($account, $cargoKey, (string) $found['id']);

        return (string) $found['id'];
    }

    private function remember(CarrierAccount $account, string $cargoKey, string $id): void
    {
        Cache::put($this->idKey($account, $cargoKey), $id, now()->addDays(45));
    }

    private function idKey(CarrierAccount $account, string $cargoKey): string
    {
        return 'shipping:geliver:id:'.hash('sha256', $account->password()).':'.$cargoKey;
    }

    /** @return array<string, mixed> */
    private function shipment(CarrierAccount $account, string $id): array
    {
        return $this->call($account, 'GET', '/shipments/'.rawurlencode($id))['data'];
    }

    /**
     * Etiket belgesi. İndirilemezse hata GEÇİCİDİR: yeniden deneme gönderiyi
     * bulur ve yalnız belgeyi ister. Anahtar yalnız Geliver'in kendi
     * sunucusuna gider; adres başka bir yere işaret ediyorsa anahtarsız istenir.
     */
    private function label(CarrierAccount $account, string $id, ?string $url): string
    {
        // `GET /shipments/{id}` belgesi etiket adresini göstermiyor; belgedeki sabit biçim.
        $url ??= 'https://api.geliver.io/labels/'.rawurlencode($id).'.pdf';
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        if (! str_starts_with(strtolower($url), 'https://')) {
            throw new CarrierException(ErrorClass::SERVER_ERROR, 'Geliver etiket adresi güvenli değil.');
        }

        try {
            $request = Http::timeout((int) config('shipping.timeout', 30));

            if ($host === 'geliver.io' || str_ends_with($host, '.geliver.io')) {
                $request = $request->withToken($account->password());
            }

            $reply = $request->get($url);
        } catch (ConnectionException) {
            throw new CarrierException(ErrorClass::NETWORK, 'Geliver etiketi indirilemedi.');
        }

        if (! $reply->successful() || ! str_starts_with($reply->body(), '%PDF')) {
            throw new CarrierException(ErrorClass::SERVER_ERROR, 'Geliver etiketi henüz hazır değil.');
        }

        return $reply->body();
    }

    /**
     * @param  array<string, mixed>|null  $json
     * @return array{data: array<mixed>}
     */
    private function call(CarrierAccount $account, string $method, string $path, ?array $json = null): array
    {
        $reply = $this->http->send($method, rtrim((string) config('shipping.geliver.endpoint'), '/').$path, ['Authorization' => 'Bearer '.$account->password()], $json);
        $body = JsonTransport::decode($reply);

        if (in_array($reply->status(), [401, 403], true)) {
            throw new CarrierException(ErrorClass::AUTHENTICATION, 'Geliver API anahtarını reddetti.');
        }

        if ($body !== null && ($body['result'] ?? null) === true && $reply->successful()) {
            return ['data' => is_array($body['data'] ?? null) ? $body['data'] : []];
        }

        $code = self::text($body['code'] ?? null) ?? self::text($body['errorCode'] ?? null);
        // Gerçek yanıtta ölçüldü (2 Oca 2027): Türkçe metin `message`te, İngilizcesi `additionalMessage`ta.
        $message = self::text($body['message'] ?? null) ?? self::text($body['additionalMessage'] ?? null);

        if ($code === 'E1066') {
            throw new CarrierException(ErrorClass::VALIDATION, 'Geliver bakiyeniz yetersiz. Geliver panelinden bakiye yükleyip yeniden deneyin.', $code);
        }

        // Okunabilir iş hatası kalıcıdır; gövdesiz ya da kodsuz 5xx geçicidir.
        $business = $body !== null && ($body['result'] ?? null) === false && ($code !== null || ! $reply->serverError());

        throw new CarrierException(
            $business ? ErrorClass::VALIDATION : ErrorClass::SERVER_ERROR,
            mb_substr('Geliver: '.($message ?? 'istek başarısız (HTTP '.$reply->status().')').($code !== null ? ' ['.$code.']' : ''), 0, 500),
            $code,
        );
    }

    /** @param array<string, mixed> $shipment */
    private function isTest(CarrierAccount $account, array $shipment): bool
    {
        return $account->environment === CarrierAccount::ENV_TEST || ($shipment['test'] ?? false) === true;
    }

    /**
     * İptal edilmemiş gönderide `cancelDate` null ya da "0001-01-01…" gelir.
     *
     * @param  array<string, mixed>  $shipment
     */
    private static function isCancelled(array $shipment): bool
    {
        $date = self::text($shipment['cancelDate'] ?? null);

        return ($shipment['statusCode'] ?? null) === 'CANCELED' || ($date !== null && ! str_starts_with($date, '0001-'));
    }

    private static function text(mixed $value): ?string
    {
        return is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
    }
}
