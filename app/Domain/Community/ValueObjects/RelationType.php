<?php

declare(strict_types=1);

namespace App\Domain\Community\ValueObjects;

/**
 * Тип ребра социального графа (user_relations.relation).
 *
 * Источник правды для строкового значения `relation` в таблице — этот enum.
 * Значение = роль «хозяина» ребра (кем является parent_user_id по
 * отношению к child_user_id), см. App\Models\UserRelation:
 *
 *   teacher       teacher        → student
 *   parent        parent         → student
 *   methodologist methodologist  → teacher
 *   headteacher   headteacher    → methodologist
 *
 * Ребро направленное, поэтому пользовательский смысл связи зависит от
 * стороны участия; функциональные взгляды «от текущего пользователя»
 * (переводы, ключ `relation` в API) живут в RelationView.
 */
enum RelationType: string
{
    case Teacher = 'teacher';
    case Parent = 'parent';
    case Methodologist = 'methodologist';
    case Headteacher = 'headteacher';

    /**
     * Все типы (порядок — как в графе: от ученика к завучу).
     *
     * @return list<self>
     */
    public static function ordered(): array
    {
        return [self::Teacher, self::Parent, self::Methodologist, self::Headteacher];
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(
            static fn (self $case): string => $case->value,
            self::cases(),
        );
    }
}
