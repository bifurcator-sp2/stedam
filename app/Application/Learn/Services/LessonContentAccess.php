<?php

declare(strict_types=1);

namespace App\Application\Learn\Services;

use App\Application\Learn\Context\ContextResolverInterface;
use App\Application\Learn\Ports\LearnRepositoryInterface;
use App\Domain\Learn\ValueObjects\UserId;

/**
 * Доступ к содержимому урока для не-служебных пользователей.
 *
 * Правило: ученик (и родитель, наблюдающий ребёнка) может открыть урок,
 * только если у него/наблюдаемого ученика есть неархивный learn этого урока.
 * Служебные роли (учитель, методист, завуч, админ, платформа) видят
 * опубликованные уроки как раньше — им нужен предпросмотр и редактор.
 *
 * Проверка не заменяет проверку владения: автор урока допускается к своему
 * уроку отдельно в HTTP-слое.
 */
final readonly class LessonContentAccess
{
    /**
     * Служебные роли, которым не нужен learn для просмотра урока.
     * Алиасы совпадают с CourseViewerContext, чтобы матрицы ролей не расходились.
     *
     * @var list<string>
     */
    private const STAFF_ROLES = [
        'admin',
        'super_admin',
        'administrator',
        'platform',
        'teacher',
        'methodologist',
        'methodist',
        'headteacher',
        'head_teacher',
        'zavuch',
    ];

    public function __construct(
        private LearnRepositoryInterface $learns,
        private ContextResolverInterface $contextResolver,
    ) {}

    /**
     * @param list<string> $roleNames
     */
    public function isStaff(array $roleNames): bool
    {
        return array_intersect(self::STAFF_ROLES, $roleNames) !== [];
    }

    /**
     * @param list<string> $roleNames
     */
    public function isStudent(array $roleNames): bool
    {
        return array_intersect(['student', 'pupil'], $roleNames) !== [];
    }

    /**
     * @param list<string> $roleNames
     */
    public function canViewLesson(int $viewerId, array $roleNames, int $lessonId): bool
    {
        if ($this->isStaff($roleNames)) {
            return true;
        }

        return $this->learns->hasLearnForUsers(
            $this->visibleUserIds($viewerId),
            $lessonId,
        );
    }

    /**
     * Уроки, которые можно показать пользователю среди переданных.
     *
     * @param list<string> $roleNames
     * @param list<int> $lessonIds
     * @return list<int>
     */
    public function accessibleLessonIds(int $viewerId, array $roleNames, array $lessonIds): array
    {
        if ($this->isStaff($roleNames)) {
            return array_values($lessonIds);
        }

        return $this->learns->lessonIdsWithLearnsForUsers(
            $this->visibleUserIds($viewerId),
            $lessonIds,
        );
    }

    /**
     * Пользователи, чьи learns дают видимый доступ: сам смотрящий, а для
     * родителя — ещё и его дети (ViewerContext).
     *
     * @return list<int>
     */
    public function visibleUserIds(int $viewerId): array
    {
        return $this->contextResolver
            ->resolve(new UserId($viewerId))
            ->visibleUserIds();
    }
}
