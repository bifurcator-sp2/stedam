<?php

declare(strict_types=1);

namespace App\Application\Currency\DTO;

/**
 * Курс доллара США к рублю на дату официального курса ЦБ.
 */
final readonly class UsdRubRate
{
    public function __construct(
        public float $rate,
        public ?string $officialDate = null,
        public bool $isFallback = false,
        public bool $isStale = false,
    ) {}

    /**
     * Копия последнего известного курса, когда ЦБ сейчас недоступен.
     */
    public function asStale(): self
    {
        return new self(
            rate: $this->rate,
            officialDate: $this->officialDate,
            isFallback: $this->isFallback,
            isStale: true,
        );
    }
}
