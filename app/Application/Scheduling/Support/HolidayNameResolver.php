<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Support;

/**
 * Названия праздников из конфигурации наборов по дате MM-DD или YYYY-MM-DD.
 */
final readonly class HolidayNameResolver
{
    /** @var array<string, string> */
    private array $titlesByMonthDay;

    /**
     * @param array<string, array{title?: string, dates?: array<mixed>}> $sets
     */
    public function __construct(array $sets)
    {
        $titles = [];
        foreach ($sets as $set) {
            foreach (($set['dates'] ?? []) as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $date = $item['date'] ?? null;
                $title = $item['title'] ?? null;
                if (is_string($date) && is_string($title)) {
                    $titles[$date] ??= $title;
                }
            }
        }
        $this->titlesByMonthDay = $titles;
    }

    public function titleFor(string $date): ?string
    {
        if (preg_match('/^\d{4}-(\d{2}-\d{2})$/', $date, $matches) === 1) {
            return $this->titlesByMonthDay[$matches[1]] ?? null;
        }

        return $this->titlesByMonthDay[$date] ?? null;
    }
}
