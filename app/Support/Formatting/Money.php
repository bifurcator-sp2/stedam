<?php

declare(strict_types=1);

namespace App\Support\Formatting;

/**
 * Форматирование денежных сумм в интерфейсе.
 *
 * Суммы трат LLM хранятся в USD. Для наглядности рядом через «/»
 * выводится рублёвый эквивалент по переданному курсу. Точность
 * подбирается по величине, а лишние нули отбрасываются: цена одного
 * вызова часто меньше цента и при фиксированных двух знаках
 * превратилась бы в 0,00.
 */
final class Money
{
    public static function formatUsdWithRub(
        int|float|string|null $usd,
        ?float $usdRubRate,
        int $minUsdDecimals = 2,
        int $maxUsdDecimals = 8,
        int $minRubDecimals = 2,
        int $maxRubDecimals = 8,
    ): string {
        if ($usd === null || $usd === '') {
            return '—';
        }

        if (! is_numeric($usd)) {
            return (string) $usd;
        }

        $usd = (float) $usd;

        $formatted = '$'.self::formatNumber(
            $usd,
            $minUsdDecimals,
            $maxUsdDecimals,
            '.',
            ' ',
        );

        if ($usdRubRate === null || $usdRubRate <= 0) {
            return $formatted;
        }

        $rub = $usd * $usdRubRate;

        return $formatted
            .' / '
            .self::formatNumber($rub, $minRubDecimals, $maxRubDecimals, ',', ' ')
            .' ₽';
    }

    public static function rub(int|float|string|null $rub, int $decimals = 2): string
    {
        if ($rub === null || $rub === '' || ! is_numeric($rub)) {
            return '—';
        }

        return number_format((float) $rub, $decimals, ',', ' ').' ₽';
    }

    private static function formatNumber(
        float $value,
        int $minDecimals,
        int $maxDecimals,
        string $decimalSeparator,
        string $thousandsSeparator,
    ): string {
        $decimals = self::decimals($value, $minDecimals, $maxDecimals);
        $formatted = number_format($value, $decimals, $decimalSeparator, $thousandsSeparator);

        if ($decimals <= $minDecimals) {
            return $formatted;
        }

        [$whole, $fraction] = explode($decimalSeparator, $formatted, 2);
        $fraction = rtrim($fraction, '0');

        if (strlen($fraction) < $minDecimals) {
            $fraction = str_pad($fraction, $minDecimals, '0');
        }

        return $whole.$decimalSeparator.$fraction;
    }

    private static function decimals(float $value, int $min, int $max): int
    {
        $abs = abs($value);

        if ($abs === 0.0) {
            return $min;
        }

        $decimals = match (true) {
            $abs >= 1 => $min,
            $abs >= 0.01 => 4,
            $abs >= 0.0001 => 6,
            default => 8,
        };

        return max($min, min($max, $decimals));
    }
}
