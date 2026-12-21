<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\ValueObjects;

use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;

/**
 * Полуоткрытое локальное окно [from, to) внутри суток (docs/scheduler.md §2.4).
 *
 * from — минуты от 00:00 (0..1439), to — 1..1440 (допускается "24:00").
 */
final readonly class TimeWindow
{
    public function __construct(
        public int $startMinute,
        public int $endMinute,
    ) {
        if ($startMinute < 0 || $startMinute > 1439) {
            throw new InvalidScheduleConstraint("Invalid window start: {$startMinute}");
        }
        if ($endMinute < 1 || $endMinute > 1440 || $endMinute <= $startMinute) {
            throw new InvalidScheduleConstraint("Invalid window end: {$endMinute}");
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        self::assertKnownKeys($data, ['from', 'to']);

        if (!isset($data['from'], $data['to']) || !is_string($data['from']) || !is_string($data['to'])) {
            throw new InvalidScheduleConstraint('Window must contain string "from" and "to"');
        }

        return new self(
            self::parseMinutes($data['from'], allowEndOfDay: false),
            self::parseMinutes($data['to'], allowEndOfDay: true),
        );
    }

    /**
     * @return array{from: string, to: string}
     */
    public function toArray(): array
    {
        return [
            'from' => sprintf('%02d:%02d', intdiv($this->startMinute, 60), $this->startMinute % 60),
            'to' => $this->endMinute === 1440
                ? '24:00'
                : sprintf('%02d:%02d', intdiv($this->endMinute, 60), $this->endMinute % 60),
        ];
    }

    public function intersect(self $other): ?self
    {
        $start = max($this->startMinute, $other->startMinute);
        $end = min($this->endMinute, $other->endMinute);

        return $start < $end ? new self($start, $end) : null;
    }

    /**
     * Объединение окон (пересекающиеся и смежные сливаются).
     *
     * @param list<self> $windows
     * @return list<self>
     */
    public static function union(array $windows): array
    {
        if ($windows === []) {
            return [];
        }

        usort($windows, static fn (self $a, self $b): int =>
            [$a->startMinute, $a->endMinute] <=> [$b->startMinute, $b->endMinute]
        );

        $result = [];
        $current = $windows[0];

        foreach (array_slice($windows, 1) as $window) {
            if ($window->startMinute <= $current->endMinute) {
                $current = new self($current->startMinute, max($current->endMinute, $window->endMinute));
                continue;
            }

            $result[] = $current;
            $current = $window;
        }

        $result[] = $current;

        return $result;
    }

    /**
     * Пересечение двух объединённых наборов окон.
     *
     * @param list<self> $left
     * @param list<self> $right
     * @return list<self>
     */
    public static function intersectSets(array $left, array $right): array
    {
        $result = [];

        foreach ($left as $a) {
            foreach ($right as $b) {
                $intersection = $a->intersect($b);

                if ($intersection !== null) {
                    $result[] = $intersection;
                }
            }
        }

        return self::union($result);
    }

    public function equals(self $other): bool
    {
        return $this->startMinute === $other->startMinute
            && $this->endMinute === $other->endMinute;
    }

    /**
     * Вычитание запрещённых окон из разрешённых (запрет сильнее разрешения).
     *
     * @param list<self> $allowed
     * @param list<self> $blocked
     * @return list<self>
     */
    public static function subtractSets(array $allowed, array $blocked): array
    {
        if ($blocked === []) {
            return self::union($allowed);
        }

        $blocked = self::union($blocked);
        $result = [];

        foreach (self::union($allowed) as $window) {
            $pieces = [$window];

            foreach ($blocked as $block) {
                $next = [];

                foreach ($pieces as $piece) {
                    if ($block->endMinute <= $piece->startMinute
                        || $block->startMinute >= $piece->endMinute
                    ) {
                        $next[] = $piece;
                        continue;
                    }

                    if ($block->startMinute > $piece->startMinute) {
                        $next[] = new self($piece->startMinute, $block->startMinute);
                    }
                    if ($block->endMinute < $piece->endMinute) {
                        $next[] = new self($block->endMinute, $piece->endMinute);
                    }
                }

                $pieces = $next;
            }

            foreach ($pieces as $piece) {
                $result[] = $piece;
            }
        }

        return self::union($result);
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string> $allowed
     */
    public static function assertKnownKeys(array $data, array $allowed): void
    {
        $unknown = array_diff(array_keys($data), $allowed);

        if ($unknown !== []) {
            throw new InvalidScheduleConstraint(
                'Unknown keys: ' . implode(', ', array_map('strval', $unknown))
            );
        }
    }

    private static function parseMinutes(string $value, bool $allowEndOfDay): int
    {
        if ($allowEndOfDay && $value === '24:00') {
            return 1440;
        }

        if (preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $value, $matches) !== 1) {
            throw new InvalidScheduleConstraint("Invalid time: {$value}");
        }

        return ((int) $matches[1]) * 60 + (int) $matches[2];
    }
}
