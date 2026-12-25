<?php

declare(strict_types=1);

namespace App\Infrastructure\Scheduling\Adapters;

use App\Application\Scheduling\Ports\LessonWeightPortInterface;
use Illuminate\Support\Facades\DB;

/**
 * Чтение весов уроков из связи lesson_taxonomy → taxonomies.weight.
 *
 * Учитываются только неудалённые узлы таксономии: soft-deleted узел не даёт
 * вес. Уроки без активной связи получают null.
 */
final readonly class EloquentLessonWeightAdapter implements LessonWeightPortInterface
{
    public function weightsFor(array $lessonIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $lessonIds)));
        if ($ids === []) {
            return [];
        }

        $result = array_fill_keys($ids, null);

        $rows = DB::table('lesson_taxonomy')
            ->join('taxonomies', 'taxonomies.id', '=', 'lesson_taxonomy.taxonomy_id')
            ->whereIn('lesson_taxonomy.lesson_id', $ids)
            ->whereNull('taxonomies.deleted_at')
            ->orderBy('lesson_taxonomy.id')
            ->get(['lesson_taxonomy.lesson_id', 'taxonomies.weight']);

        foreach ($rows as $row) {
            $lessonId = (int) $row->lesson_id;
            if ($result[$lessonId] === null) {
                $result[$lessonId] = $row->weight === null ? null : (float) $row->weight;
            }
        }

        return $result;
    }
}
