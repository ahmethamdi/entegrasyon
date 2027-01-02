<?php

declare(strict_types=1);

namespace Tests\Feature\Shipping;

use App\Domain\Shipping\Exceptions\CarrierException;
use App\Domain\Shipping\Models\CarrierAccount;
use App\Domain\Shipping\Providers\Geliver\GeliverCarrier;
use App\Domain\Shipping\Support\CreatedShipment;
use App\Domain\Shipping\Support\ShipmentRecipient;
use App\Domain\Shipping\Support\ShipmentRequest;
use App\Domain\Shipping\Support\TrackingResult;
use App\Domain\Shipping\Support\TurkishProvinces;
use App\Domain\Sync\Enums\ErrorClass;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Geliver sağlayıcısı — gövdeler docs.geliver.io örnek yanıtlarından.
 *
 * ⚠️ MOCK_TESTED: gerçek hesap ya da test gönderisi yok.
 */
final class GeliverCarrierTest extends TestCase
{
    use FakesRestCarriers;

    private const KEY = '34PTESTANAHTAR01';

    private const ID = '1cd609f5-b4a2-45a4-8354-203aa5ee7900';

    protected function setUp(): void
    {
        parent::setUp();
        $this->carrierHosts = ['geliver.io'];
        $this->restReply('/labels/', Http::response('%PDF-1.4 etiket', 200));
    }

    #[Test]
    public function it_asks_first_then_buys_one_label_with_our_key_and_returns_the_real_carrier(): void
    {
        $this->restReply('/shipments', $this->listing());
        $this->restReply('/transactions', $this->bought(['trackingNumber' => '7788']));

        $created = $this->create();

        $this->assertSame(['/api/v1/shipments', '/api/v1/transactions', '/labels/'.self::ID.'.pdf'], array_column($this->restCalls, 'path'), 'Önce sorulur, sonra satın alınır.');
        $this->assertStringContainsString('orderNumber='.self::KEY, $this->restCalls[0]['url']);
        $this->assertSame('Bearer glv-anahtar', $this->restCalls[1]['headers']['Authorization'][0]);

        $sent = $this->restCalls[1]['json'];
        $this->assertSame('SURAT_STANDART', $sent['providerServiceCode']);
        $this->assertFalse($sent['shipment']['test']);
        $this->assertSame(self::KEY, $sent['shipment']['order']['orderNumber'], 'Çift etiket koruması bu alana dayanır.');
        $this->assertSame('Sipariş 1047', $sent['shipment']['items'][0]['title']);
        $this->assertSame(['name' => 'Ayşe Yılmaz', 'email' => 'ayse@example.com', 'phone' => '+905321112233', 'address1' => 'Moda Cad. No:12', 'countryCode' => 'TR', 'cityCode' => '34', 'districtName' => 'Kadıköy'], $sent['shipment']['recipientAddress']);
        $this->assertSame(['30', '20.5', '15', '2'], [$sent['shipment']['length'], $sent['shipment']['width'], $sent['shipment']['height'], $sent['shipment']['weight']]);
        $this->assertSame([550, 'TL'], [$sent['shipment']['order']['totalAmount'], $sent['shipment']['order']['totalAmountCurrency']]);
        $this->assertFalse($sent['shipment']['productPaymentOnDelivery']);
        $this->assertArrayNotHasKey('senderAddressID', $sent['shipment'], 'Boşsa hesabın varsayılan adresi kullanılır.');

        $this->assertSame('7788', $created->trackingNumber);
        $this->assertSame('Sürat Kargo', $created->carrierName);
        $this->assertSame('%PDF-1.4 etiket', base64_decode((string) $created->labelPdf, true));
    }

    #[Test]
    public function a_label_bought_by_an_earlier_attempt_is_not_bought_again(): void
    {
        // İlk istek zaman aşımına uğradı ama Geliver etiketi sattı.
        $this->restReply('/transactions', fn () => throw new ConnectionException('cURL error 28: timed out'));
        $this->restReply('/shipments', $this->listing(), $this->listing($this->row()));
        $this->restReply('/shipments/'.self::ID, $this->detail());

        $this->assertSame(ErrorClass::TIMEOUT, $this->error(fn () => $this->create())->class);
        $created = $this->create();

        $this->assertCount(1, $this->restCallsTo('/transactions'), 'İkinci etiket satın ALINMAZ.');
        $this->assertNotNull($created->labelPdf);
        $this->assertSame('/labels/'.self::ID.'.pdf', $this->restCallsTo('/labels/')[0]['path'], 'Detay etiket adresi vermezse belgedeki biçim.');
    }

    #[Test]
    public function when_the_search_filter_is_ignored_nothing_is_bought(): void
    {
        $this->restReply('/shipments', $this->listing($this->row(['order' => ['orderNumber' => 'BASKA']])));

        $e = $this->error(fn () => $this->create());

        $this->assertSame(ErrorClass::VALIDATION, $e->class);
        $this->assertSame([], $this->restCallsTo('/transactions'));
    }

    #[Test]
    public function an_unpaid_draft_is_closed_before_a_new_label_is_bought(): void
    {
        $this->restReply('/shipments', $this->listing($this->row(['statusCode' => 'GOT_OFFERS'])));
        $this->restReply('/shipments/'.self::ID, $this->detail());
        $this->restReply('/transactions', $this->bought());

        $this->create();

        $this->assertSame(['GET', 'DELETE', 'POST', 'GET'], array_column($this->restCalls, 'method'));
    }

    #[Test]
    public function a_paid_label_wins_over_a_draft_and_cancelled_or_failed_ones_are_ignored(): void
    {
        $this->restReply('/shipments', $this->listing($this->row(['id' => 'taslak', 'statusCode' => 'CREATED']), $this->row()));
        $this->restReply('/shipments/'.self::ID, $this->detail());
        $this->restReply('/transactions', $this->bought());
        $this->create();
        $this->assertSame([], $this->restCallsTo('/transactions'));

        $this->restReply('/shipments', $this->listing(
            $this->row(['statusCode' => 'CANCELED']),
            $this->row(['statusCode' => 'TRACKING_CODE_CREATED', 'cancelDate' => '2027-01-01T10:00:00Z']),
            $this->row(['statusCode' => 'FAILED']),
        ));
        $this->create();
        $this->assertCount(1, $this->restCallsTo('/transactions'), 'İptal edilmiş gönderi yenisini engellemez.');
    }

    #[Test]
    public function a_label_that_cannot_be_downloaded_is_a_temporary_error(): void
    {
        $this->restReply('/shipments', $this->listing());
        $this->restReply('/transactions', $this->bought());
        $this->restReply('/labels/', Http::response('<html>bekleyin</html>', 200));

        $this->assertSame(ErrorClass::SERVER_ERROR, $this->error(fn () => $this->create())->class, 'Yeniden deneme etiketi ister, satın almaz.');
    }

    #[Test]
    public function the_api_key_never_leaves_geliver(): void
    {
        $seen = null;
        $this->channelResponder = function ($request) use (&$seen) {
            $seen = $request;

            return Http::response('%PDF-1.4 x', 200);
        };
        $this->restReply('/shipments', $this->listing());
        $this->restReply('/transactions', $this->bought(['labelURL' => 'https://depo.geliver.io.saldirgan.com/a.pdf']));

        $this->create();

        $this->assertNotNull($seen);
        $this->assertFalse($seen->hasHeader('Authorization'));

        $this->restReply('/transactions', $this->bought(['labelURL' => 'http://api.geliver.io/sifresiz.pdf']));
        $this->assertSame(ErrorClass::SERVER_ERROR, $this->error(fn () => $this->create())->class);
        $this->assertSame([], $this->restCallsTo('/sifresiz.pdf'), 'Şifresiz adrese anahtarla istek GİTMEZ.');
    }

    #[Test]
    public function a_test_shipment_never_reports_a_hand_over_or_a_tracking_number(): void
    {
        $account = $this->account(['environment' => CarrierAccount::ENV_TEST]);
        $this->restReply('/shipments', $this->listing());
        $this->restReply('/transactions', $this->bought(['trackingNumber' => 'SAHTE-1', 'providerServiceCode' => 'GELIVER_STANDART']));
        $created = app(GeliverCarrier::class)->create($account, $this->shipmentRequest());

        $sent = $this->restCallsTo('/transactions')[0]['json'];
        $this->assertTrue($sent['shipment']['test']);
        $this->assertSame('GELIVER_STANDART', $sent['providerServiceCode']);
        $this->assertNull($created->trackingNumber);

        $this->restReply('/shipments/'.self::ID, $this->detail(['trackingNumber' => 'SAHTE-1', 'trackingStatus' => ['trackingStatusCode' => 'DELIVERED', 'statusDetails' => 'Teslim Edildi']]));
        $result = app(GeliverCarrier::class)->track($account, self::KEY);
        $this->assertSame(TrackingResult::WAITING, $result->state);
        $this->assertNull($result->trackingNumber);
        $this->assertSame('TEST · Teslim Edildi', $result->carrierText);

        // Hesap sonradan canlıya alınsa da gönderinin kendisi testtir.
        $this->restReply('/shipments', $this->listing($this->row()));
        $this->restReply('/shipments/'.self::ID, $this->detail(['test' => true, 'trackingNumber' => 'SAHTE-1', 'trackingStatus' => ['trackingStatusCode' => 'TRANSIT']]));
        $this->assertSame(TrackingResult::WAITING, app(GeliverCarrier::class)->track($this->account(), self::KEY)->state);
    }

    #[Test]
    public function tracking_reads_number_link_and_status(): void
    {
        $this->restReply('/shipments', $this->listing($this->row()));
        $this->restReply('/shipments/'.self::ID, $this->detail([
            'trackingNumber' => '123123123', 'trackingUrl' => 'http://xxx.com/123123123',
            'trackingStatus' => ['trackingStatusCode' => 'DELIVERED', 'statusDetails' => 'Teslim Edildi', 'locationName' => 'Sarnıç Mikro'],
        ]), $this->detail(['trackingUrl' => 'javascript:alert(1)', 'trackingStatus' => null]));

        $result = $this->track();
        $this->assertSame([TrackingResult::DELIVERED, 'DELIVERED', 'Teslim Edildi · Sarnıç Mikro', '123123123', 'http://xxx.com/123123123'], [$result->state, $result->carrierStatus, $result->carrierText, $result->trackingNumber, $result->trackingUrl]);

        $result = $this->track();
        $this->assertSame(TrackingResult::UNKNOWN, $result->state, 'Durum yoksa tahmin edilmez.');
        $this->assertSame('https://app.geliver.io/tracking/'.self::ID, $result->trackingUrl);
        $this->assertCount(1, array_filter($this->restCalls, fn (array $c): bool => $c['path'] === '/api/v1/shipments'), 'Kimlik bir kez aranır.');

        $this->restReply('/shipments/'.self::ID, $this->detail(['statusCode' => 'CANCELED']));
        $this->assertSame(TrackingResult::CANCELLED, $this->track()->state);
    }

    #[Test]
    #[DataProvider('states')]
    public function geliver_states_map_to_ours(string $code, string $expected): void
    {
        $this->assertSame($expected, GeliverCarrier::stateOf($code));
    }

    /** @return iterable<string, array{string, string}> */
    public static function states(): iterable
    {
        yield 'şubeye verilmedi' => ['PRE_TRANSIT', TrackingResult::WAITING];
        yield 'yolda' => ['TRANSIT', TrackingResult::SHIPPED];
        yield 'teslim edilemedi' => ['FAILURE', TrackingResult::SHIPPED];
        yield 'iade' => ['RETURNED', TrackingResult::SHIPPED];
        yield 'teslim' => ['DELIVERED', TrackingResult::DELIVERED];
        yield 'iptal' => ['CANCELED', TrackingResult::CANCELLED];
        yield 'bilinmeyen' => ['UNKNOWN', TrackingResult::UNKNOWN];
    }

    #[Test]
    public function cancelling_is_confirmed_and_never_assumed(): void
    {
        $this->restReply('/shipments', $this->listing());
        $this->assertSame(ErrorClass::VALIDATION, $this->error(fn () => $this->cancel())->class, 'Bulunamayan gönderi "iptal edildi" sayılmaz.');

        $this->restReply('/shipments', $this->listing($this->row()));
        $refused = Http::response(['result' => false, 'code' => 'E1085', 'additionalMessage' => 'Hatalı istek.'], 400);
        $this->restReply('/shipments/'.self::ID, ['result' => true, 'data' => []]);
        $this->cancel();
        $this->assertSame('DELETE', $this->restCallsTo('/shipments/'.self::ID)[0]['method']);

        $this->restReply('/shipments/'.self::ID, $refused, $this->detail(['statusCode' => 'CANCELED']));
        $this->cancel();

        $this->restReply('/shipments/'.self::ID, $refused, $this->detail(['statusCode' => 'SHIPPED']));
        $this->assertSame('E1085', $this->error(fn () => $this->cancel())->carrierCode);
    }

    #[Test]
    public function errors_are_classified(): void
    {
        $cases = [
            [Http::response(['result' => false, 'code' => 'E1055', 'message' => 'Bu işlem için yetkiniz yok', 'additionalMessage' => 'Invalid API token'], 401), ErrorClass::AUTHENTICATION, null],
            [Http::response(['result' => false, 'code' => 'E1066', 'message' => 'x'], 400), ErrorClass::VALIDATION, 'bakiyeniz yetersiz'],
            [Http::response(['result' => false, 'errorCode' => 'E1132', 'message' => 'Alıcı ilçesi boş.', 'additionalMessage' => 'Recipient district is empty'], 500), ErrorClass::VALIDATION, 'Alıcı ilçesi boş. [E1132]'],
            [Http::response(['result' => false, 'message' => 'iç hata'], 500), ErrorClass::SERVER_ERROR, 'iç hata'],
            [Http::response('<html>', 502), ErrorClass::SERVER_ERROR, 'HTTP 502'],
            [Http::response([], 429), ErrorClass::RATE_LIMITED, null],
            [Http::response(['result' => true, 'data' => []], 200), ErrorClass::SERVER_ERROR, 'gönderi numarası'],
        ];

        foreach ($cases as $i => [$reply, $class, $text]) {
            $this->restReply('/shipments', $this->listing());
            $this->restReply('/transactions', $reply);
            $e = $this->error(fn () => $this->create());
            $this->assertSame($class, $e->class, "Durum {$i}");
            $text === null || $this->assertStringContainsString($text, $e->getMessage());
        }
    }

    #[Test]
    public function incomplete_data_is_refused_before_anything_is_sent(): void
    {
        $requests = [
            $this->shipmentRequest(phone: ''),
            $this->shipmentRequest(city: 'Berlin'),
            $this->shipmentRequest(district: ''),
            new ShipmentRequest(self::KEY, $this->shipmentRequest()->recipient, '1047', 2),
        ];

        foreach ($requests as $request) {
            $this->assertSame(ErrorClass::VALIDATION, $this->error(fn () => app(GeliverCarrier::class)->create($this->account(), $request))->class);
        }

        foreach (['package_weight' => '0', 'package_length' => '', 'service_code' => 'PTT_KAPIDA_ODEME'] as $field => $value) {
            $account = $this->account(credentials: [$field => $value]);
            $this->assertSame(ErrorClass::VALIDATION, $this->error(fn () => app(GeliverCarrier::class)->create($account, $this->shipmentRequest()))->class, $field);
        }

        $this->assertSame([], $this->restCalls);
    }

    #[Test]
    public function connecting_needs_a_sender_address(): void
    {
        $me = fn (?string $sender): array => ['result' => true, 'data' => ['organizationID' => '20000000-0000-0000-0000-000000000001', 'defaultSenderAddressID' => $sender]];
        $this->restReply('/organizations/me', $me(null));

        $this->assertStringContainsString('gönderici adresi', $this->error(fn () => app(GeliverCarrier::class)->verify($this->account()))->getMessage());
        app(GeliverCarrier::class)->verify($this->account(credentials: ['sender_address_id' => 'adres-1']));

        $this->restReply('/organizations/me', $me('adres-2'));
        app(GeliverCarrier::class)->verify($this->account());

        $this->restReply('/organizations/me', ['result' => true, 'data' => []]);
        $this->assertSame(ErrorClass::SERVER_ERROR, $this->error(fn () => app(GeliverCarrier::class)->verify($this->account()))->class);
    }

    #[Test]
    public function provinces_are_recognised_however_the_channel_writes_them(): void
    {
        foreach (['İstanbul' => '34', 'Istanbul' => '34', 'ISTANBUL' => '34', 'TR06' => '06', 'Şanlıurfa' => '63', 'sanliurfa' => '63', ' Iğdır ' => '76', 'Adana' => '01', 'Düzce' => '81', 'Afyon' => '03', 'Mersin' => '33'] as $name => $plate) {
            $this->assertSame($plate, TurkishProvinces::plate($name), $name);
        }

        $this->assertNull(TurkishProvinces::plate('Berlin'));
        $this->assertNull(TurkishProvinces::plate(''));
    }

    // ─────────────────────────────────────────────────── yardımcılar

    private function create(): CreatedShipment
    {
        return app(GeliverCarrier::class)->create($this->account(), $this->shipmentRequest());
    }

    private function track(): TrackingResult
    {
        return app(GeliverCarrier::class)->track($this->account(), self::KEY);
    }

    private function cancel(): void
    {
        app(GeliverCarrier::class)->cancel($this->account(), self::KEY);
    }

    private function error(callable $run): CarrierException
    {
        try {
            $run();
        } catch (CarrierException $e) {
            return $e;
        }

        $this->fail('CarrierException bekleniyordu.');
    }

    private function account(array $attributes = [], array $credentials = []): CarrierAccount
    {
        return new CarrierAccount([
            'provider' => 'geliver', 'environment' => CarrierAccount::ENV_LIVE, 'status' => CarrierAccount::STATUS_CONNECTED,
            'credentials' => [
                'username' => '', 'password' => 'glv-anahtar', 'service_code' => 'SURAT_STANDART',
                'package_length' => '30', 'package_width' => '20,5', 'package_height' => '15', 'package_weight' => '2', ...$credentials,
            ],
            ...$attributes,
        ]);
    }

    private function shipmentRequest(string $phone = '+90 532 111 22 33', string $city = 'Istanbul', string $district = 'Kadıköy'): ShipmentRequest
    {
        return new ShipmentRequest(self::KEY, new ShipmentRecipient('Ayşe Yılmaz', 'Moda Cad. No:12', $city, $district, $phone, 'ayse@example.com'), '1047', 1, '549.90', 'TRY');
    }

    private function listing(array ...$rows): array
    {
        return ['result' => true, 'additionalMessage' => 'Success', 'limit' => 50, 'page' => 1, 'totalRows' => count($rows), 'data' => $rows];
    }

    private function row(array $extra = []): array
    {
        return ['id' => self::ID, 'statusCode' => 'TRACKING_CODE_CREATED', 'cancelDate' => null, 'order' => ['orderNumber' => self::KEY], ...$extra];
    }

    private function detail(array $extra = []): array
    {
        return ['result' => true, 'additionalMessage' => 'Success', 'data' => ['id' => self::ID, 'statusCode' => 'TRACKING_CODE_CREATED', 'cancelDate' => '0001-01-01T00:00:00Z', ...$extra]];
    }

    private function bought(array $extra = []): array
    {
        return ['result' => true, 'message' => 'Success', 'data' => ['id' => '13dce14b', 'isPayed' => true, 'shipment' => [
            'id' => self::ID, 'test' => false, 'barcode' => '90522705', 'labelFileType' => 'PROVIDER_PDF',
            'labelURL' => 'https://api.geliver.io/labels/'.self::ID.'.pdf', 'statusCode' => 'TRACKING_CODE_CREATED',
            'providerCode' => 'SURAT', 'providerServiceCode' => 'SURAT_STANDART', 'cancelDate' => '0001-01-01T00:00:00Z', ...$extra,
        ]]];
    }
}
