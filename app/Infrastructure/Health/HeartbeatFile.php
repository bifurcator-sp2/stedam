<?php

declare(strict_types=1);

namespace App\Infrastructure\Health;

use Illuminate\Support\Carbon;
use Throwable;

/**
 * Атомарный JSON-heartbeat в файле.
 *
 * Формат намеренно простой: читается health-checker'ом без БД/Redis и
 * переживает недоступность инфраструктуры. Запись идёт через временный
 * файл + rename, чтобы читатель не увидел недописанный JSON.
 */
final readonly class HeartbeatFile
{
    public function __construct(private string $path) {}

    public function path(): string
    {
        return $this->path;
    }

    /**
     * @param  array<string, mixed>  $state
     */
    public function write(array $state): void
    {
        $state += [
            'updated_at' => now()->toIso8601String(),
            'pid' => getmypid() ?: null,
            'host' => gethostname() ?: null,
        ];

        $directory = dirname($this->path);
        HealthPaths::ensureDirectory($directory);

        $encoded = json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if ($encoded === false) {
            throw new \RuntimeException('Не удалось сериализовать heartbeat в JSON');
        }

        $temporary = $this->path.'.tmp';

        if (@file_put_contents($temporary, $encoded, LOCK_EX) === false) {
            throw new \RuntimeException("Не удалось записать heartbeat: {$temporary}");
        }

        if (! @rename($temporary, $this->path)) {
            @unlink($temporary);

            throw new \RuntimeException("Не удалось заменить heartbeat: {$this->path}");
        }
    }

    /**
     * @return array<string, mixed>|null null — файла нет или он битый
     */
    public function read(): ?array
    {
        if (! is_file($this->path)) {
            return null;
        }

        $raw = @file_get_contents($this->path);

        if ($raw === false || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param  array<string, mixed>  $state
     */
    public function ageSeconds(array $state): ?int
    {
        $updatedAt = $state['updated_at'] ?? null;

        if (! is_string($updatedAt) || $updatedAt === '') {
            return null;
        }

        try {
            return max(0, now()->getTimestamp() - Carbon::parse($updatedAt)->getTimestamp());
        } catch (Throwable) {
            return null;
        }
    }
}
