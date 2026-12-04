<?php

declare(strict_types=1);

namespace App\Support\Backup;

use App\Support\Observability\SystemHealth;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * S13 · haftalık geri yükleme provası. Zamanlaması routes/console.php.
 */
final class BackupVerifyCommand extends Command
{
    protected $signature = 'backup:verify';

    protected $description = 'En yeni off-site yedeği geçici veritabanına geri yükler, satır sayılarını manifestle karşılaştırır, siler (S13)';

    public function handle(RestoreDrill $drill): int
    {
        $result = $drill->run();

        Cache::forever(SystemHealth::BACKUP_LAST_KEY.'verify', [
            'status' => $result['status'],
            'at' => now()->toIso8601String(),
            'detail' => match ($result['status']) {
                'ok' => $result['tables'].' tablo · '.$result['rows'].' satır',
                'not_configured' => 'yapılandırılmadı',
                default => mb_substr((string) ($result['error'] ?? ''), 0, 200),
            },
        ]);

        if ($result['status'] === 'ok') {
            $this->info(sprintf('açıldı: %s · %d tablo · %d satır · %.1f sn', $result['stamp'], $result['tables'], $result['rows'], $result['seconds']));

            return self::SUCCESS;
        }

        $this->error($result['status'] === 'not_configured'
            ? 'yapılandırılmadı: '.implode(', ', $result['missing'])
            : 'başarısız: '.$result['error']);

        return self::FAILURE;
    }
}
