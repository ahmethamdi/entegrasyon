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
    public function only_the_contact_page_offers_whatsapp_and_never_a_phone_call(): void
    {
        $wa = 'https://wa.me/'.config('site.whatsapp');

        $contact = $this->get('/iletisim')->assertOk();
        $contact->assertSee('<dt class="font-semibold text-ink">WhatsApp</dt>', false)->assertSee(config('site.support_hours'));
        $this->assertStringContainsString($wa, $contact->getContent());
        $contact->assertDontSee('href="tel:', false);
        // Tek tırnaklı @section metnindeki kesme işareti Blade'i kırıp yönergeyi sayfaya döküyordu.
        $contact->assertDontSee('@section(', false)->assertDontSee('@push(', false);

        // 1 Oca 2027: numara ana sayfada, başlıkta ve alt bilgide görünmez (kullanıcı kararı).
        $this->get('/')->assertOk()->assertDontSee($wa, false)->assertDontSee('href="tel:', false);
    }
}
