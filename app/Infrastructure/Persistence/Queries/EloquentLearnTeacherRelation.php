<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Queries;

use App\Application\Learn\Context\RelationType;
use App\Application\Learn\Ports\LearnTeacherRelationInterface;
use Illuminate\Support\Facades\DB;

/**
 * Прямая связь «учитель → ученик» по графу user_relations.
 *
 * Учитываются только действующие связи (ActiveUserRelation) — ровно те,
 * что дают видимость в EloquentContextResolver. Глубже по графу связи
 * (методист/завуч) не раскручиваются: нужен именно прямой учитель.
 */
final class EloquentLearnTeacherRelation implements LearnTeacherRelationInterface
{
    public function isTeacherOf(int $teacherId, int $studentId): bool
    {
        return ActiveUserRelation::apply(
            DB::table('user_relations')
                ->where('parent_user_id', $teacherId)
                ->where('child_user_id', $studentId)
                ->where('relation', RelationType::Teacher->value),
        )->exists();
    }
}
