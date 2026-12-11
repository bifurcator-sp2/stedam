<?php

declare(strict_types=1);

namespace App\Infrastructure\Health\Checks;

use App\Domain\Health\HealthCheck;
use App\Domain\Health\HealthCheckResult;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Свежесть последнего логического бэкапа БД.
 *
 * Смотрит файлы *.dump на диске/в каталоге из config/database.php → backup.
 * Так проверка ловит и «команда не запускалась», и «запускалась, но упала».
 */
final readonly class BackupAgeCheck implements HealthCheck
{
    /**
     * @param  array<string, mixed>  $options
     */
    public function __construct(private array $options = []) {}

    public function run(): HealthCheckResult
    {
        $disk = (string) ($this->options['disk'] ?? config('database.backup.disk', 'local'));
        $path = trim((string) ($this->options['path'] ?? config('database.backup.path', 'backups')), '/');
        $maxAge = max(1, (int) ($this->options['max_age'] ?? 93600));

        if (! is_array(config("filesystems.disks.{$disk}"))) {
            return HealthCheckResult::critical("Диск бэкапов «{$disk}» не сконфигурирован", ['disk' => $disk]);
        }

        try {
            $storage = Storage::disk($disk);
            $files = array_values(array_filter(
                $storage->files($path),
                static fn (string $file): bool => str_ends_with($file, '.dump'),
            ));

            if ($files === []) {
                return HealthCheckResult::warning('Бэкапов не найдено', [
                    'disk' => $disk,
                    'path' => $path,
                ]);
            }

            $latest = null;
            $latestTimestamp = 0;

            foreach ($files as $file) {
                $timestamp = (int) $storage->lastModified($file);

                if ($timestamp > $latestTimestamp) {
                    $latestTimestamp = $timestamp;
                    $latest = $file;
                }
            }
        } catch (Throwable $e) {
            return HealthCheckResult::critical(
                "Не удалось проверить бэкапы: {$e->getMessage()}",
                ['disk' => $disk, 'path' => $path, 'exception' => $e::class],
            );
        }

        $age = max(0, now()->getTimestamp() - $latestTimestamp);
        $context = [
            'disk' => $disk,
            'path' => $path,
            'latest' => $latest,
            'age_seconds' => $age,
            'max_age_seconds' => $maxAge,
            'count' => count($files),
        ];

        return $age <= $maxAge
            ? HealthCheckResult::ok("Свежий бэкап: {$latest} ({$age}s)", $context)
            : HealthCheckResult::critical("Бэкап устарел: {$age}s > {$maxAge}s", $context);
    }
}
