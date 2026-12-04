<?php

declare(strict_types=1);

namespace App\Application\Learn\Ports;

/**
 * Прямая связь «учитель → ученик» в графе user_relations.
 *
 * Используется там, где недостаточно scope видимости (учитель видит
 * учеников своих учителей через методиста/завуча), а нужно именно
 * прямое авторство: например, сохранение штрихов-комментариев.
 */
interface LearnTeacherRelationInterface
{
    /**
     * Является ли $teacherId действующим учителем ученика $studentId
     * (relation=teacher, parent_user_id=teacherId, child_user_id=studentId).
     */
    public function isTeacherOf(int $teacherId, int $studentId): bool;
}
