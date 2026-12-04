<?php

declare(strict_types=1);

namespace App\Domain\Community\ValueObjects;

use App\Application\Direction;

/**
 * Функциональный взгляд на связи «от текущего пользователя».
 *
 * Ребро графа направленное, и одна и та же связь для двух его сторон
 * называется по-разному. Поэтому в API вместо пары (relation, direction)
 * используется один ключ — функциональное значение: кого я вижу и почему.
 *
 *   studentsOfTeacher            teacher       → student       (о): я — учитель ученика
 *   teachersOfStudent            teacher       → student       (в): я — ученик учителя
 *   childrenOfParent             parent        → student       (о): я — родитель ребёнка
 *   parentsOfChild               parent        → student       (в): я — ребёнок своего родителя
 *   teachersOfMethodologist      methodologist → teacher       (о): я — методист учителя
 *   methodologistsOfTeacher      methodologist → teacher       (в): я — учитель методиста
 *   methodologistsOfHeadteacher  headteacher   → methodologist (о): я — завуч методиста
 *   headteachersOfMethodologist  headteacher   → methodologist (в): я — методист завуча
 *
 *   (о) — outgoing: я на стороне хозяина ребра (parent_user_id);
 *   (в) — incoming: я на стороне подчинённого (child_user_id).
 *
 * Сильно ограничивает и роль текущего пользователя (я должен реально
 * быть учителем, чтобы «у меня были ученики»), и роль человека на другом
 * конце ребра, и — для некоторых значений — владельца ребра:
 *
 *   parentsOfChild       — родители любого ученика, у которого я ребёнок;
 *   methodologistsOfTeacher — только учителя, чьим методистом я являюсь,
 *                            а не «все роли methodologist на другом конце».
 *
 * Значения — источник правды для ключа `relation` в GET /users и для строк
 * GET /my-relations.
 */
enum RelationView: string
{
    case StudentsOfTeacher = 'studentsOfTeacher';
    case TeachersOfStudent = 'teachersOfStudent';
    case ChildrenOfParent = 'childrenOfParent';
    case ParentsOfChild = 'parentsOfChild';
    case TeachersOfMethodologist = 'teachersOfMethodologist';
    case MethodologistsOfTeacher = 'methodologistsOfTeacher';
    case MethodologistsOfHeadteacher = 'methodologistsOfHeadteacher';
    case HeadteachersOfMethodologist = 'headteachersOfMethodologist';

    /**
     * Тип ребра графа (RelationType::value).
     */
    public function relation(): RelationType
    {
        return match ($this) {
            self::StudentsOfTeacher, self::TeachersOfStudent => RelationType::Teacher,
            self::ChildrenOfParent, self::ParentsOfChild => RelationType::Parent,
            self::TeachersOfMethodologist, self::MethodologistsOfTeacher => RelationType::Methodologist,
            self::MethodologistsOfHeadteacher, self::HeadteachersOfMethodologist => RelationType::Headteacher,
        };
    }

    /**
     * Сторона участия текущего пользователя на ребре.
     */
    public function direction(): Direction
    {
        return match ($this) {
            self::StudentsOfTeacher,
            self::ChildrenOfParent,
            self::TeachersOfMethodologist,
            self::MethodologistsOfHeadteacher => Direction::Outgoing,
            default => Direction::Incoming,
        };
    }

    /**
     * Роль, которой должен обладать текущий пользователь, чтобы этот
     * взгляд вообще имел смысл (и чтобы было что показывать/считать).
     */
    public function viewerRole(): string
    {
        return match ($this) {
            self::StudentsOfTeacher => 'teacher',
            self::TeachersOfStudent,
            self::ParentsOfChild => 'student',
            self::ChildrenOfParent => 'parent',
            self::TeachersOfMethodologist => 'methodologist',
            self::MethodologistsOfTeacher => 'teacher',
            self::MethodologistsOfHeadteacher => 'headteacher',
            self::HeadteachersOfMethodologist => 'methodologist',
        };
    }

    /**
     * Роль, которой должен обладать человек на другом конце ребра.
     *
     * Другой конец — противоположная моей стороне вершина ребра:
     *   - я на стороне child (incoming) → смотрю на parent_user_id;
     *   - я на стороне parent (outgoing) → смотрю на child_user_id.
     *
     * Роли берутся из графа:
     *   teacher → student, parent → student,
     *   methodologist → teacher, headteacher → methodologist.
     */
    public function counterpartRole(): string
    {
        return match ($this) {
            // я — учитель (parent), смотрю на ученика (child)
            self::StudentsOfTeacher => 'student',
            // я — ученик (child), смотрю на учителя (parent)
            self::TeachersOfStudent => 'teacher',
            // я — родитель (parent), смотрю на ученика (child)
            self::ChildrenOfParent => 'student',
            // я — ученик (child), смотрю на родителя (parent)
            self::ParentsOfChild => 'parent',
            // я — методист (parent), смотрю на учителя (child)
            self::TeachersOfMethodologist => 'teacher',
            // я — учитель (child), смотрю на методиста (parent)
            self::MethodologistsOfTeacher => 'methodologist',
            // я — завуч (parent), смотрю на методиста (child)
            self::MethodologistsOfHeadteacher => 'methodologist',
            // я — методист (child), смотрю на завуча (parent)
            self::HeadteachersOfMethodologist => 'headteacher',
        };
    }

    /**
     * Заголовок раздела профиля (переводы: relations.{value}.label).
     */
    public function label(): string
    {
        return (string) __('relations.'.$this->value.'.label');
    }

    /**
     * Описание раздела профиля с пояснением, кем является текущий
     * пользователь (переводы: relations.{value}.description).
     */
    public function description(int $count): string
    {
        return (string) __('relations.'.$this->value.'.description', [
            'count' => $count,
        ]);
    }

    /**
     * Все взгляды в порядке отображения в UI.
     *
     * @return list<self>
     */
    public static function ordered(): array
    {
        return [
            self::StudentsOfTeacher,
            self::TeachersOfStudent,
            self::ChildrenOfParent,
            self::ParentsOfChild,
            self::TeachersOfMethodologist,
            self::MethodologistsOfTeacher,
            self::MethodologistsOfHeadteacher,
            self::HeadteachersOfMethodologist,
        ];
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
