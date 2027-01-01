<?php

declare(strict_types=1);

namespace App\Domain\Channels\Certification;

use App\Support\Site\SiteText;

/**
 * S15 · bir kanal × yetenek hücresinin durumu.
 *
 * Kaynakları ayrıdır ve birbirinin yerine geçmez:
 *   NOT_SUPPORTED     adaptör açıkça beyan eder (`DeclaresUnsupportedCapabilities`)
 *   NOT_IMPLEMENTED   arayüz yok
 *   IMPLEMENTED       arayüz var, sahte HTTP testi bulunamadı
 *   MOCK_TESTED       test taraması (sahte HTTP) — GERÇEK hesap DEĞİL
 *   SANDBOX_VERIFIED  kanıtlı kayıt: kanalın test ortamında gerçek istekle
 *   PRODUCTION_VERIFIED kanıtlı kayıt: gerçek satıcı hesabında
 *   FAILED            kanıtlı kayıt: gerçek denemede başarısız (en yeni kayıt)
 *
 * "Test geçti" ≠ "kanal doğrulandı": MOCK_TESTED hiçbir zaman VERIFIED gibi
 * gösterilmez (protokol: mock ve gerçek hesap sonuçları ayrı raporlanır).
 */
enum CertificationStatus: string
{
    case NOT_SUPPORTED = 'NOT_SUPPORTED';
    case NOT_IMPLEMENTED = 'NOT_IMPLEMENTED';
    case IMPLEMENTED = 'IMPLEMENTED';
    case MOCK_TESTED = 'MOCK_TESTED';
    case SANDBOX_VERIFIED = 'SANDBOX_VERIFIED';
    case PRODUCTION_VERIFIED = 'PRODUCTION_VERIFIED';
    case FAILED = 'FAILED';

    public function label(): string
    {
        return match ($this) {
            self::NOT_SUPPORTED => 'Kanal desteklemiyor',
            self::NOT_IMPLEMENTED => 'Yazılmadı',
            self::IMPLEMENTED => 'Kodda var, testsiz',
            self::MOCK_TESTED => 'Sahte testle sınandı',
            self::SANDBOX_VERIFIED => 'Test ortamında doğrulandı',
            self::PRODUCTION_VERIFIED => 'Gerçek hesapta doğrulandı',
            self::FAILED => 'Gerçek denemede başarısız',
        };
    }

    /**
     * Tanıtım sitesinde gösterilen etiket (TR · EN · DE). Doğrulama düzeyi
     * yazılmaz (1 Oca 2027 kararı); satıcıya işi NEREDEN yapacağı söylenir.
     */
    public function publicLabel(string $lang = 'tr'): string
    {
        $t = SiteText::picker($lang);

        return match ($this) {
            self::PRODUCTION_VERIFIED, self::SANDBOX_VERIFIED, self::IMPLEMENTED, self::MOCK_TESTED => $t('Destekleniyor', 'Supported', 'Unterstützt'),
            self::FAILED => $t('Şu an çalışmıyor', 'Not working right now', 'Derzeit nicht verfügbar'),
            self::NOT_SUPPORTED, self::NOT_IMPLEMENTED => $t('Kanalın panelinde', 'In the channel\'s panel', 'Im Portal des Kanals'),
        };
    }

    /** Etiketin tek cümlelik açıklaması. */
    public function publicNote(string $lang = 'tr'): string
    {
        $t = SiteText::picker($lang);

        return match ($this) {
            self::PRODUCTION_VERIFIED, self::SANDBOX_VERIFIED, self::IMPLEMENTED, self::MOCK_TESTED => $t('34Pazar panelinden yapılır.', 'Done from the 34Pazar panel.', 'Erledigen Sie im 34Pazar-Panel.'),
            self::FAILED => $t('Şu an 34Pazar\'dan yapılamıyor; bu işi kanalın kendi panelinden yaparsın.', 'Not available from 34Pazar right now; use the channel\'s own panel.', 'Derzeit nicht über 34Pazar möglich. Nutzen Sie das Portal des Kanals.'),
            self::NOT_SUPPORTED, self::NOT_IMPLEMENTED => $t('Bu iş 34Pazar\'dan yapılmıyor; kanalın kendi satıcı panelinden yaparsın.', 'Not done from 34Pazar; use the channel\'s own seller panel.', 'Nicht über 34Pazar möglich. Nutzen Sie das Verkäuferportal des Kanals.'),
        };
    }

    /** Rozet tonu (CSS `badge--{ton}`): live · sandbox · testing · off. */
    public function publicTone(): string
    {
        return match ($this) {
            self::PRODUCTION_VERIFIED, self::SANDBOX_VERIFIED, self::IMPLEMENTED, self::MOCK_TESTED => 'live',
            self::FAILED, self::NOT_SUPPORTED, self::NOT_IMPLEMENTED => 'off',
        };
    }

    /** Sitedeki sıralama: yüksek = daha güçlü kanıt. Kanal özeti en ZAYIF çekirdek hücreyi alır. */
    public function evidenceRank(): int
    {
        return match ($this) {
            self::PRODUCTION_VERIFIED => 4,
            self::SANDBOX_VERIFIED => 3,
            self::MOCK_TESTED, self::IMPLEMENTED => 2,
            self::FAILED => 1,
            self::NOT_SUPPORTED, self::NOT_IMPLEMENTED => 0,
        };
    }

    /** Satıcıya "çalışır" denebilir mi (kod + en az sahte test ya da gerçek doğrulama). */
    public function works(): bool
    {
        return in_array($this, [self::IMPLEMENTED, self::MOCK_TESTED, self::SANDBOX_VERIFIED, self::PRODUCTION_VERIFIED], true);
    }
}
