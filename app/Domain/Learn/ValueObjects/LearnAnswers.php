<?php

declare(strict_types=1);

namespace App\Domain\Learn\ValueObjects;

use App\Domain\Learn\Exceptions\InvalidAnswers;
use JsonSerializable;

/**
 * Ответы ученика на задания урока — штрихи «пером».
 *
 * Элемент — фронтенд-блок ответа вида [{version, strokes: [...], ...}],
 * позиция блока в уроке — 1-based поле index (если клиент его прислал).
 * Домен структуру штрихов не интерпретирует, но проверяет инвариант:
 * блоки с index должны соответствовать заданиям (QuestionItem::index),
 * индексы уникальны. Неизменяемый value object.
 *
 * Семантика при обновлении — полная замена (автосохранение), см. Learn::updateAnswers().
 */
final readonly class LearnAnswers implements JsonSerializable
{
    /** @var list<array<string, mixed>> */
    private array $items;

    /**
     * @param list<array<string, mixed>> $items
     */
    private function __construct(array $items)
    {
        $seen = [];
        foreach ($items as $item) {
            if (!array_key_exists('index', $item)) {
                continue;
            }
            $index = (int) $item['index'];
            if (isset($seen[$index])) {
                throw new InvalidAnswers("Duplicate answer index: {$index}");
            }
            $seen[$index] = true;
        }

        $this->items = array_values($items);
    }

    /**
     * @param array<mixed> $raw любые данные из learns.answers
     */
    public static function fromArray(array $raw): self
    {
        $items = [];
        foreach ($raw as $entry) {
            if (!is_array($entry)) {
                // Чужие/старые данные в домен не попадают.
                continue;
            }
            $items[] = $entry;
        }

        return new self($items);
    }

    public static function empty(): self
    {
        return new self([]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function toArray(): array
    {
        return array_values($this->items);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function items(): array
    {
        return $this->items;
    }

    /**
     * Позиции заданий (1-based), на которые есть ответ.
     *
     * @return list<int>
     */
    public function indices(): array
    {
        $indices = [];
        foreach ($this->items as $item) {
            if (isset($item['index'])) {
                $indices[] = (int) $item['index'];
            }
        }

        return $indices;
    }

    public function isEmpty(): bool
    {
        return $this->items === [];
    }

    public function equals(self $other): bool
    {
        return $this->toArray() === $other->toArray();
    }
}
