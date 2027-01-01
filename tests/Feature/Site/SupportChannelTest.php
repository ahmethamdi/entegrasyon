<?php

declare(strict_types=1);

namespace Tests\Feature\Site;

use Database\Seeders\ChannelTypeSeeder;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Destek e-posta ve formladır. İşletmecinin telefon numarası ve WhatsApp
 * hiçbir yerde geçmez (kullanıcı kararı, 1 Oca 2027).
 */
final class SupportChannelTest extends TestCase
{
    use RefreshDatabase;

    private const BANNED = '/76798125|176\s*767|wa\.me|whats\s?app|href="tel:/i';

    #[Test]
    public function no_public_page_shows_a_phone_number_or_whatsapp(): void
    {
        $this->seed([ChannelTypeSeeder::class, PlanSeeder::class]);

        preg_match_all('#<loc>([^<]+)</loc>#', (string) $this->get('/sitemap.xml')->assertOk()->getContent(), $m);
        $this->assertGreaterThan(60, count($m[1]));

        foreach ($m[1] as $url) {
            $html = (string) $this->get($url)->assertOk()->getContent();
            $this->assertDoesNotMatchRegularExpression(self::BANNED, $html, $url);
        }

        $this->get('/iletisim')->assertSee('mailto:'.config('site.contact_email'), false)->assertSee(config('site.support_hours'))
            ->assertDontSee('@section(', false)->assertDontSee('@push(', false);
    }

    /** Panel, posta, ödeme sayfası ve çeviri dosyası da aynı kurala uyar. */
    #[Test]
    public function the_number_is_nowhere_in_the_application_source(): void
    {
        foreach (['app', 'config', 'lang', 'resources'] as $dir) {
            foreach (File::allFiles(base_path($dir)) as $file) {
                if (in_array($file->getExtension(), ['php', 'json', 'vue', 'js', 'md'], true)) {
                    $this->assertStringNotContainsString('76798125', $file->getContents(), $file->getPathname());
                }
            }
        }
    }

    /** Almanca ziyaretçi Almanca Impressum'a gider; zorunlu bilgiler tam. */
    #[Test]
    public function german_pages_link_to_a_german_impressum(): void
    {
        $this->get('/de')->assertOk()->assertSee(route('site.legal', 'impressum'), false)->assertDontSee(route('site.legal', 'kunye'), false);

        $page = $this->get(route('site.legal', 'impressum'))->assertOk()->assertSee('<html lang="de">', false)->assertSee('§ 5 DDG');
        foreach (['owner', 'street', 'postal_code', 'city', 'contact_email', 'vat_id'] as $key) {
            $page->assertSee(config("site.{$key}"));
        }
        $this->get('/')->assertDontSee(route('site.legal', 'impressum'), false);
    }
}
