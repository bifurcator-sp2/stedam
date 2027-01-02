<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Итог выполнения задачи, обратившейся к модели.
 *
 * success — задача завершилась (ответ получен и разобран);
 * error   — ошибка API/разбора/самой задачи;
 * timeout — истёк таймаут запроса к модели.
 */
enum LlmUsageStatus: string
{
    case Success = 'success';
    case Error = 'error';
    case Timeout = 'timeout';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(
            static fn (self $case): string => $case->value,
            self::cases(),
        );
    }

    /**
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return [
            self::Success->value => self::Success->label(),
            self::Error->value => self::Error->label(),
            self::Timeout->value => self::Timeout->label(),
        ];
    }

    public function label(): string
    {
        return match ($this) {
            self::Success => 'Успех',
            self::Error => 'Ошибка',
            self::Timeout => 'Таймаут',
        };
    }
}
