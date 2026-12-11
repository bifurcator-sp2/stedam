<?php

declare(strict_types=1);

namespace App\Infrastructure\Health;

/**
 * Пути файловых heartbeat'ов.
 *
 * Heartbeat'ы намеренно файловые: проверка живости воркера не должна
 * зависеть от Redis/БД. В проде storage — общий volume для app/queue/
 * scheduler/pre-grader/requested-actions.
 */
final class HealthPaths
{
    public static function root(): string
    {
        return storage_path('framework/health');
    }

    public static function heartbeat(string $name): string
    {
        self::ensureDirectory(self::root());

        return self::root().'/'.$name.'.heartbeat';
    }

    public static function ensureDirectory(string $directory): void
    {
        if (is_dir($directory)) {
            return;
        }

        if (! @mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new \RuntimeException("Не удалось создать каталог health: {$directory}");
        }
    }
}
