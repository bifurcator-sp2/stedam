<?php

declare(strict_types=1);

namespace App\Infrastructure\Health\Checks;

use App\Domain\Health\HealthCheck;
use App\Domain\Health\HealthCheckResult;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Проверка диска Laravel: запись/чтение/удаление маленького файла.
 *
 * Для s3_public, если бакет не настроен (локальная разработка без S3),
 * проверка не считается ошибкой — возвращает ok с пометкой.
 */
final readonly class StorageCheck implements HealthCheck
{
    /**
     * @param  array<string, mixed>  $options
     */
    public function __construct(private array $options = []) {}

    public function run(): HealthCheckResult
    {
        $disk = (string) ($this->options['disk'] ?? 'public');
        $diskConfig = config("filesystems.disks.{$disk}");

        if (! is_array($diskConfig)) {
            return HealthCheckResult::critical("Диск «{$disk}» не сконфигурирован");
        }

        if ($disk === 's3_public' && empty($diskConfig['bucket'])) {
            return HealthCheckResult::ok('S3 public не настроен (проверка пропущена)', [
                'disk' => $disk,
                'configured' => false,
            ]);
        }

        $path = 'health/check-'.Str::uuid()->toString().'.txt';
        $storage = Storage::disk($disk);
        $startedAt = hrtime(true);

        try {
            $stored = $storage->put($path, 'ok');

            if ($stored === false) {
                return HealthCheckResult::critical("Не удалось записать файл на диск «{$disk}»", [
                    'disk' => $disk,
                    'path' => $path,
                ]);
            }

            $actual = $storage->get($path);
        } catch (Throwable $e) {
            return HealthCheckResult::critical(
                "Ошибка диска «{$disk}»: {$e->getMessage()}",
                ['disk' => $disk, 'exception' => $e::class],
            );
        } finally {
            try {
                $storage->delete($path);
            } catch (Throwable) {
                // удаление не должно влиять на результат
            }
        }

        $durationMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);

        return $actual === 'ok'
            ? HealthCheckResult::ok("Запись/чтение на «{$disk}» за {$durationMs} ms", [
                'disk' => $disk,
                'duration_ms' => $durationMs,
            ])
            : HealthCheckResult::critical("Диск «{$disk}» вернул не то значение", [
                'disk' => $disk,
                'actual' => $actual,
            ]);
    }
}
