<?php

declare(strict_types=1);

namespace Tests\Feature\Site;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * 24 Eki 2026 açılış denetimi · destek sözü her yerde aynı.
 *
 * Fiyat sayfası "her gün WhatsApp + e-posta" diyordu; iletişim sayfası ve
 * alt bilgi ise telefon araması (tel:) gösteriyor, WhatsApp hiç geçmiyordu.
 */
final class SupportChannelTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function contact_page_and_top_bar_offer_whatsapp_not_a_phone_call(): void
    {
        $wa = 'https://wa.me/'.config('site.whatsapp');

        $contact = $this->get('/iletisim')->assertOk();
        $contact->assertSee('<dt class="font-semibold text-ink">WhatsApp</dt>', false)->assertSee(config('site.support_hours'));
        // 11 Ara 2026: WhatsApp alt bilgiden kaldırıldı (kullanıcı kararı).
        $this->assertGreaterThanOrEqual(2, substr_count($contact->getContent(), $wa), 'İletişim kartı ve üst çubuk');
        $contact->assertDontSee('href="tel:', false);
        // Tek tırnaklı @section metnindeki kesme işareti Blade'i kırıp yönergeyi sayfaya döküyordu.
        $contact->assertDontSee('@section(', false)->assertDontSee('@push(', false);

        $this->get('/')->assertOk()->assertSee($wa, false)->assertDontSee('href="tel:', false);
    }
}
