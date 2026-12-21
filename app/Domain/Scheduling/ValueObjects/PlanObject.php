<?php

declare(strict_types=1);

namespace App\Domain\Scheduling\ValueObjects;

use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;

/**
 * Объект плана: имя модели и её id (docs/scheduler.md §2.2: «что»).
 *
 * В MVP поддерживается только course; допустимость имени проверяет
 * application-слой.
 */
final readonly class PlanObject
{
    public function __construct(
        public string $object,
        public int $objectId,
    ) {
        if (trim($object) === '') {
            throw new InvalidScheduleConstraint('Plan object name must not be empty');
        }
        if ($objectId <= 0) {
            throw new InvalidScheduleConstraint('Plan object id must be positive');
        }
    }

    public static function course(int $courseId): self
    {
        return new self('course', $courseId);
    }

    public function isCourse(): bool
    {
        return $this->object === 'course';
    }

    public function equals(self $other): bool
    {
        return $this->object === $other->object && $this->objectId === $other->objectId;
    }
}
