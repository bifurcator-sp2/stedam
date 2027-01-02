<?php

declare(strict_types=1);

namespace App\Support\Formatting;

/**
 * Длительность вызовов LLM в человекочитаемом виде.
 */
final class Duration
{
    public static function formatMs(int|float|string|null $milliseconds): string
    {
        if ($milliseconds === null || $milliseconds === '' || ! is_numeric($milliseconds)) {
            return '—';
        }

        $milliseconds = (float) $milliseconds;

        return match (true) {
            $milliseconds >= 60_000 => number_format($milliseconds / 60_000, 2, ',', ' ').' мин',
            $milliseconds >= 1_000 => number_format($milliseconds / 1_000, 2, ',', ' ').' с',
            default => number_format($milliseconds, 0, ',', ' ').' мс',
        };
    }
}
