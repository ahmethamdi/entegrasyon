<?php

declare(strict_types=1);

namespace App\Support\Backup;

use App\Support\Observability\SystemHealth;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * S13 · gece off-site yedeği. Zamanlaması routes/console.php.
 */
final class BackupOffsiteCommand extends Command
{
    protected $signature = 'backup:offsite';

    protected $description = 'Veritabanını tutarlı anda döker, age ile şifreler, S3\'e yükler ve saklama politikasını uygular (S13)';

    public function handle(OffsiteBackup $backup): int
    {
        $result = $backup->run();

        // Son sonuç yönetim · sistem sağlığı ekranında görünür.
        Cache::forever(SystemHealth::BACKUP_LAST_KEY.'offsite', [
            'status' => $result['status'],
            'at' => now()->toIso8601String(),
            'detail' => match ($result['status']) {
                'ok' => OffsiteBackup::humanBytes($result['bytes']).' · '.$result['tables'].' tablo',
                'not_configured' => 'yapılandırılmadı',
                default => mb_substr((string) ($result['error'] ?? ''), 0, 200),
            },
        ]);

        return match ($result['status']) {
            'ok' => $this->done(sprintf('yüklendi: %s · %s · %d tablo · %d eski yedek silindi',
                $result['key'], OffsiteBackup::humanBytes($result['bytes']), $result['tables'], $result['pruned'])),
            'not_configured' => $this->failed('yapılandırılmadı: '.implode(', ', $result['missing'])),
            default => $this->failed('başarısız: '.$result['error']),
        };
    }

    private function done(string $line): int
    {
        $this->info($line);

        return self::SUCCESS;
    }

    private function failed(string $line): int
    {
        $this->error($line);

        return self::FAILURE;
    }
}
