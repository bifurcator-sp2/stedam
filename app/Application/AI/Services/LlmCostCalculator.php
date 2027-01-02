<?php

declare(strict_types=1);

namespace App\Application\AI\Services;

use App\Domain\Shared\ValueObjects\LlmCost;

/**
 * Считает стоимость токенов по тарифу из config/ai.php → pricing.
 *
 * Тариф выбирается по ключу provider/model в pricing.models; если для пары
 * нет переопределения, используется pricing.default. Цены заданы за 1 млн
 * токенов. Валюта берётся из pricing.currency (сейчас USD).
 */
final class LlmCostCalculator
{
    private const ONE_MILLION = 1_000_000;

    public function calculate(
        string $provider,
        string $model,
        int $promptTokens,
        int $completionTokens,
    ): LlmCost {
        $pricing = config('ai.pricing');
        $pricing = is_array($pricing) ? $pricing : [];

        $default = is_array($pricing['default'] ?? null) ? $pricing['default'] : [];
        $models = is_array($pricing['models'] ?? null) ? $pricing['models'] : [];
        $override = is_array($models[$provider.'/'.$model] ?? null)
            ? $models[$provider.'/'.$model]
            : [];

        $inputRate = $this->rate($override['input_per_million'] ?? $default['input_per_million'] ?? 0);
        $outputRate = $this->rate($override['output_per_million'] ?? $default['output_per_million'] ?? 0);
        $currency = (string) ($pricing['currency'] ?? 'USD');

        $inputCost = round(max(0, $promptTokens) / self::ONE_MILLION * $inputRate, 8);
        $outputCost = round(max(0, $completionTokens) / self::ONE_MILLION * $outputRate, 8);

        return new LlmCost(
            currency: $currency !== '' ? $currency : 'USD',
            input: $inputCost,
            output: $outputCost,
            inputPerMillion: $inputRate,
            outputPerMillion: $outputRate,
            provider: $provider,
            model: $model,
        );
    }

    private function rate(mixed $value): float
    {
        if (! is_numeric($value)) {
            return 0.0;
        }

        $rate = (float) $value;

        return is_finite($rate) && $rate >= 0 ? $rate : 0.0;
    }
}
