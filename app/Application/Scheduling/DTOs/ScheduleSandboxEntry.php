<?php

declare(strict_types=1);

namespace App\Application\Scheduling\DTOs;

/**
 * Запись слота в песочнице: фоновый реальный план или виртуальный план.
 */
final readonly class ScheduleSandboxEntry
{
    private function __construct(
        public string $kind,
        public ?int $planeScheduleId,
        public ?string $object,
        public ?int $objectId,
        public ?string $courseTitle,
        public ?int $lessonId,
        public int $lessonNumber,
        public ?string $planKey,
        public bool $manual,
    ) {}

    public static function background(
        int $planeScheduleId,
        string $object,
        int $objectId,
        ?string $courseTitle,
        int $lessonId,
        int $lessonNumber,
        bool $manual = false,
    ): self {
        return new self(
            kind: 'background',
            planeScheduleId: $planeScheduleId,
            object: $object,
            objectId: $objectId,
            courseTitle: $courseTitle,
            lessonId: $lessonId,
            lessonNumber: $lessonNumber,
            planKey: null,
            manual: $manual,
        );
    }

    public static function sandbox(
        string $planKey,
        int $lessonNumber,
        bool $manual = false,
    ): self {
        return new self(
            kind: 'sandbox',
            planeScheduleId: null,
            object: null,
            objectId: null,
            courseTitle: null,
            lessonId: null,
            lessonNumber: $lessonNumber,
            planKey: $planKey,
            manual: $manual,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        if ($this->kind === 'background') {
            return [
                'kind' => $this->kind,
                'plane_schedule_id' => $this->planeScheduleId,
                'object' => $this->object,
                'object_id' => $this->objectId,
                'course_title' => $this->courseTitle,
                'lesson_id' => $this->lessonId,
                'lesson_number' => $this->lessonNumber,
                'manual' => $this->manual,
            ];
        }

        return [
            'kind' => $this->kind,
            'plan_key' => $this->planKey,
            'lesson_number' => $this->lessonNumber,
            'manual' => $this->manual,
        ];
    }
}
