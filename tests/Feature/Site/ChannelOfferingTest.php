<?php

declare(strict_types=1);

namespace Tests\Feature\Site;

use App\Domain\Channels\Adapters\Amazon\AmazonAdapter;
use App\Domain\Channels\Models\ChannelType;
use App\Domain\Identity\Actions\CreateTenant;
use App\Domain\Identity\Models\User;
use Database\Seeders\ChannelTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * 24 Eki 2026 açılış denetimi · uygulama kaydı eksik kanal SUNULMAZ.
 *
 * Canlıda Amazon ve OTTO uygulama anahtarları boştu: site iki kanalı "her
 * pakette" diye listeliyor, bağlanma isteği `AmazonApp::clientId()`
 * istisnasıyla 500'e düşüyordu. Etsy anahtarı doluydu ama Etsy'de etkin
 * değildi ("API key not active") — `CHANNELS_WITHHELD` ile saklanır.
 */
final class ChannelOfferingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(ChannelTypeSeeder::class);
        DB::table('channel_types')->whereIn('code', ['trendyol', 'amazon', 'etsy'])->update(['is_active' => true]);
        config(['services.amazon' => ['client_id' => null, 'client_secret' => null, 'application_id' => null]]);
        config(['services.etsy' => ['keystring' => 'k', 'shared_secret' => 's']]);
        config(['entegrasyon.channels_withheld' => []]);
    }

    #[Test]
    public function a_channel_without_its_app_registration_is_not_on_the_site(): void
    {
        $this->get('/entegrasyonlar/amazon')->assertNotFound();
        $this->get('/yardim/amazon')->assertNotFound();
        $this->get('/entegrasyonlar')->assertOk()->assertDontSee('/entegrasyonlar/amazon');
        $this->get('/sitemap.xml')->assertOk()->assertDontSee('/entegrasyonlar/amazon');

        $this->get('/entegrasyonlar/trendyol')->assertOk();
    }

    #[Test]
    public function it_comes_back_by_itself_once_the_app_is_registered(): void
    {
        config(['services.amazon' => ['client_id' => 'amzn1.cid', 'client_secret' => 'sec', 'application_id' => 'amzn1.sp.app']]);

        $this->get('/entegrasyonlar/amazon')->assertOk();
        $this->get('/entegrasyonlar')->assertOk()->assertSee('/entegrasyonlar/amazon');
    }

    #[Test]
    public function a_withheld_channel_is_hidden_even_with_keys(): void
    {
        $this->get('/entegrasyonlar/etsy')->assertOk();

        config(['entegrasyon.channels_withheld' => ['etsy']]);

        $this->get('/entegrasyonlar/etsy')->assertNotFound();
        $this->get('/entegrasyonlar')->assertOk()->assertDontSee('/entegrasyonlar/etsy');
    }

    /** ePttAVM sitede listelenir ama panelden bağlanamaz: sayfası form yerine "bize yaz" der. */
    #[Test]
    public function an_on_request_channel_is_listed_but_cannot_be_connected_alone(): void
    {
        $this->assertFalse((bool) ChannelType::query()->whereKey('pttavm')->value('is_active'));

        foreach (['', '/en', '/de'] as $i => $prefix) {
            $path = ['/entegrasyonlar', '/en/integrations', '/de/integrationen'][$i];
            $this->get($path)->assertOk()->assertSee("{$path}/pttavm\"", false);
            $page = $this->get("{$path}/pttavm")->assertOk();
            $page->assertSee(['birlikte kuruyoruz', 'together with you', 'gemeinsam mit Ihnen'][$i]);
            $page->assertDontSee(['siparişlerin tek listede', 'orders gather in one list', 'alle Bestellungen stehen'][$i]);
        }

        $this->get('/yardim/pttavm')->assertNotFound();

        // Shopier de isteğe bağlı kurulur: listede var, rehberi ve bağlanma formu yok.
        $this->assertFalse((bool) ChannelType::query()->whereKey('shopier')->value('is_active'));
        $this->get('/entegrasyonlar/shopier')->assertOk()->assertSee('birlikte kuruyoruz')->assertDontSee('Kişisel erişim anahtarı');
        $this->get('/yardim/shopier')->assertNotFound();

        $user = User::factory()->create();
        (new CreateTenant)->run(name: 'Istek '.uniqid(), owner: $user);
        $this->actingAs($user)->post('/channels', ['channel_type_code' => 'pttavm', 'label' => 'P'])
            ->assertSessionHasErrors('channel_type_code');

        config(['entegrasyon.channels_withheld' => ['pttavm']]);
        $this->get('/entegrasyonlar/pttavm')->assertNotFound();
    }

    #[Test]
    public function geliver_and_trendyol_export_orders_are_in_the_catalog(): void
    {
        config(['services.trendyol.export_orders' => false]);
        $this->get('/entegrasyonlar')->assertOk()->assertSee('Geliver')->assertDontSee('Trendyol yurtdışı');

        config(['services.trendyol.export_orders' => true]);
        $this->get('/entegrasyonlar')->assertOk()->assertSee('Trendyol yurtdışı');
        $this->get('/entegrasyonlar/trendyol')->assertOk()->assertSee('mikro ihracat');
    }

    /**
     * Sunulan HER kanalın sayfası aynı şablondan çizilir: adı, ikonu, çalışan
     * işler ve bağlanma bölümü olmalı. Numara, destek saati ve adres bu
     * sayfalarda yazılmaz (kullanıcı kararı, 1 Oca 2027; alt bilgi ortak parça).
     */
    #[Test]
    public function every_offered_channel_has_a_complete_page_without_contact_filler(): void
    {
        DB::table('channel_types')->update(['is_active' => true]);

        $catalog = (string) $this->get('/entegrasyonlar')->assertOk()->getContent();
        preg_match_all('#/entegrasyonlar/([a-z0-9_-]+)"#', $catalog, $codes);
        $codes = array_values(array_unique($codes[1]));
        $this->assertGreaterThanOrEqual(10, count($codes));

        $pages = ['/entegrasyonlar' => $catalog];
        foreach ($codes as $code) {
            $pages[$code] = (string) $this->get("/entegrasyonlar/{$code}")->assertOk()->getContent();
            $this->assertStringContainsString('id="calisan-h2"', $pages[$code], $code);
            $this->assertStringContainsString('id="baglanti-h2"', $pages[$code], $code);
        }

        foreach ($pages as $name => $html) {
            $this->assertStringNotContainsString('channel-icon--none', $html, "{$name}: ikonsuz kanal");
            $this->assertSame(1, preg_match('#<main\b.*?</main>#s', $html, $main), $name);
            foreach (['wa.me', 'WhatsApp', (string) config('site.support_hours'), 'Korschenbroich', 'Yakında', 'Test ediliyor'] as $banned) {
                $this->assertStringNotContainsString($banned, $main[0], "{$name}: {$banned}");
            }
        }
    }

    #[Test]
    public function the_connect_form_neither_offers_nor_accepts_it(): void
    {
        $user = User::factory()->create();
        (new CreateTenant)->run(name: 'Sunum '.uniqid(), owner: $user);

        $this->actingAs($user)->get('/channels/create')->assertOk()
            ->assertInertia(fn ($page) => $page->where('channelTypes', fn ($types): bool => collect($types)->pluck('code')->doesntContain('amazon')
                && collect($types)->pluck('code')->contains('trendyol')));

        // Doğrudan POST da kapıda Türkçe reddedilir — 500 değil.
        $this->actingAs($user)->post('/channels', ['channel_type_code' => 'amazon', 'label' => 'A'])
            ->assertSessionHasErrors('channel_type_code');

        $this->assertSame(AmazonAdapter::class, ChannelType::query()->whereKey('amazon')->value('adapter_class'));
    }
}
