<?php

declare(strict_types=1);

namespace App\Application\Lessons\DTOs;

use App\Application\Lessons\Enums\ActualLessonsScope;
use App\Domain\Lessons\ValueObjects\FullTextSearchQuery;
use App\Domain\Lessons\ValueObjects\TaxonomyId;
use App\Domain\Lessons\ValueObjects\UserId;

/**
 * Параметры чтения списка уроков.
 *
 * Scope задаётся отдельно (владелец / только опубликованные) — здесь
 * только то, что пришло из запроса:
 *   — taxonomyId   — узел дерева; список расширяется потомками в инфраструктуре;
 *   — search       — уже нормализованный поисковый запрос (null — поиска нет);
 *   — ownerId      — ограничение «только мои» (для личного кабинета);
 *   — onlyPublished— ограничение «только опубликованные» (для каталога);
 *   — orderBy      — колонка сортировки (по умолчанию — по id, от новых);
 *   — scope        — срез «актуальных уроков» по learns пользователя
 *                    (null — без фильтра); сортировка задаётся срезом;
 *   — viewerId     — пользователь, по learns которого ограничивается выборка
 *                    «актуальных уроков» (learn с schedule_date) и срез;
 *   — learnedByUserIds — оставить только уроки, по которым есть неархивный
 *                    learn хотя бы у одного из перечисленных пользователей
 *                    (сам ученик или наблюдаемые дети). Для ограничения
 *                    каталога учеников.
 */
final readonly class LessonListFilter
{
    /**
     * @param list<int>|null $learnedByUserIds
     */
    public function __construct(
        public ?TaxonomyId $taxonomyId = null,
        public ?FullTextSearchQuery $search = null,
        public ?UserId $ownerId = null,
        public bool $onlyPublished = false,
        public string $orderBy = 'id',
        public ?ActualLessonsScope $scope = null,
        public ?UserId $viewerId = null,
        public ?array $learnedByUserIds = null,
    ) {}

    public static function default(): self
    {
        return new self();
    }
}
