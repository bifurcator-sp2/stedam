<?php

declare(strict_types=1);

namespace App\Domain\Shared\ValueObjects;

use InvalidArgumentException;

/**
 * Денежная стоимость LLM-вызова или прогноза в валюте тарифа (сейчас USD).
 *
 * input/output — уже посчитанные деньги; inputPerMillion/outputPerMillion —
 * тариф на момент расчёта. Тарифы хранятся в снимке, чтобы исторические
 * значения не менялись после правки config/ai.php.
 */
final readonly class LlmCost
{
    public float $total;

    public function __construct(
        public string $currency,
        public float $input,
        public float $output,
        public float $inputPerMillion,
        public float $outputPerMillion,
        public string $provider = '',
        public string $model = '',
    ) {
        if ($currency === '') {
            throw new InvalidArgumentException('LLM cost currency is required.');
        }

        foreach ([$input, $output, $inputPerMillion, $outputPerMillion] as $value) {
            if (! is_finite($value) || $value < 0) {
                throw new InvalidArgumentException('LLM cost values must be non-negative finite numbers.');
            }
        }

        $this->total = round($input + $output, 8);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'currency' => $this->currency,
            'input' => $this->input,
            'output' => $this->output,
            'total' => $this->total,
            'input_per_million' => $this->inputPerMillion,
            'output_per_million' => $this->outputPerMillion,
            'provider' => $this->provider,
            'model' => $this->model,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            currency: (string) ($data['currency'] ?? 'USD'),
            input: (float) ($data['input'] ?? 0),
            output: (float) ($data['output'] ?? 0),
            inputPerMillion: (float) ($data['input_per_million'] ?? 0),
            outputPerMillion: (float) ($data['output_per_million'] ?? 0),
            provider: (string) ($data['provider'] ?? ''),
            model: (string) ($data['model'] ?? ''),
        );
    }
}
