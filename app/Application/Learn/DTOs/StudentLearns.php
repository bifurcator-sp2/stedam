<?php

declare(strict_types=1);

namespace App\Application\Learn\DTOs;

/**
 * Ответ ленты занятий ученика: четыре набора плюс человекочитаемая метка
 * текущего времени личного домена пользователя.
 */
final readonly class StudentLearns
{
    /**
     * @param  list<StudentLearnItem>  $incoming
     * @param  list<StudentLearnItem>  $outdated
     * @param  list<StudentLearnItem>  $grades
     * @param  list<StudentLearnItem>  $now
     */
    public function __construct(
        public array $incoming,
        public array $outdated,
        public array $grades,
        public array $now,
        public string $currentTime,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $items = static fn (array $list): array => array_map(
            static fn (StudentLearnItem $item): array => $item->toArray(),
            $list,
        );

        return [
            'current_time' => $this->currentTime,
            'learns' => [
                'incoming' => $items($this->incoming),
                'outdated' => $items($this->outdated),
                'grades' => $items($this->grades),
                'now' => $items($this->now),
            ],
        ];
    }
}
