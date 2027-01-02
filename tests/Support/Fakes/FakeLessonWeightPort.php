<?php

declare(strict_types=1);

namespace Tests\Support\Fakes;

use App\Application\Scheduling\Ports\LessonWeightPortInterface;

final class FakeLessonWeightPort implements LessonWeightPortInterface
{
    /** @var array<int, float|null> */
    private array $weights = [];

    /**
     * @param  array<int, float|null>  $weights
     */
    public function setWeights(array $weights): void
    {
        $this->weights = $weights;
    }

    public function weightsFor(array $lessonIds): array
    {
        $result = [];
        foreach (array_unique(array_map('intval', $lessonIds)) as $lessonId) {
            $result[$lessonId] = $this->weights[$lessonId] ?? null;
        }

        return $result;
    }
}
