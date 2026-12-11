<?php

declare(strict_types=1);

namespace App\Infrastructure\RequestedActions;

use Illuminate\Support\Carbon;
use Throwable;

/**
 * Heartbeat долгоживущего воркера RequestedActions (2.12).
 *
 * Воркер `requested-actions:work` — единственный процесс, который переводит
 * `created → pending` и выполняет `approved`. Если он жив, но перестал
 * работать (завис, потерял БД, ловит исключение каждый цикл), контейнер
 * остаётся `Up`, и снаружи это не видно. Поэтому воркер раз в цикл пишет
 * сюда состояние, а `requested-actions:health` читает его и решает,
 * здоров ли процесс:
 *
 *   — файла нет / он битый          → unhealthy;
 *   — `updated_at` старше порога    → unhealthy (цикл не крутится);
 *   — подряд ошибок >= порога       → unhealthy (крутится, но падает).
 *
 * Файл намеренно простой (JSON + атомарная замена через rename): healthcheck
 * должен работать без БД/redis и не зависеть от кэша, иначе недоступность
 * инфраструктуры будет выглядеть как «воркер здоров», и наоборот.
 */
final readonly class WorkerHeartbeat
{
    /**
     * @param  string  $path  абсолютный путь к файлу состояния
     */
    public function __construct(private string $path) {}

    /**
     * Heartbeat из конфига (`requested_actions.worker.heartbeat_path`).
     * Без явного пути — `storage/framework/requested-actions-worker.heartbeat`.
     */
    public static function fromConfig(): self
    {
        $path = config('requested_actions.worker.heartbeat_path');

        return new self(
            is_string($path) && $path !== ''
                ? $path
                : storage_path('framework/requested-actions-worker.heartbeat'),
        );
    }

    public function path(): string
    {
        return $this->path;
    }

    /**
     * Атомарно записать состояние. `updated_at` проставляется здесь же, если
     * вызывающий не передал его явно (тестам нужен «состаренный» heartbeat).
     *
     * @param  array<string, mixed>  $state
     */
    public function write(array $state): void
    {
        $state += ['updated_at' => now()->toIso8601String()];

        $path = $this->path;
        $directory = dirname($path);

        if (! is_dir($directory) && ! @mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new \RuntimeException("Не удалось создать каталог heartbeat: {$directory}");
        }

        $encoded = json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if ($encoded === false) {
            throw new \RuntimeException('Не удалось сериализовать heartbeat в JSON');
        }

        // Пишем во временный файл и переименовываем: читатель (healthcheck)
        // не должен увидеть недописанный JSON.
        $temporary = $path.'.tmp';

        if (@file_put_contents($temporary, $encoded, LOCK_EX) === false) {
            throw new \RuntimeException("Не удалось записать heartbeat: {$temporary}");
        }

        if (! @rename($temporary, $path)) {
            @unlink($temporary);

            throw new \RuntimeException("Не удалось заменить heartbeat: {$path}");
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
     * Возраст состояния в секундах; null — `updated_at` отсутствует/битый.
     *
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
