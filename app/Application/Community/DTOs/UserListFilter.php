<?php

declare(strict_types=1);

namespace App\Application\Community\DTOs;

use App\Domain\Community\ValueObjects\RelationView;

/**
 * Фильтр списка людей из связей текущего пользователя (GET /users).
 *
 *   — search     — нормализованная строка поиска (null — поиска нет):
 *                  число → поиск по users.id, иначе полное совпадение
 *                  по email и вхождения по ФИО (от 3 символов);
 *   — searchById — поиск только по users.id;
 *   — relation   — функциональный взгляд на связи, например
 *                  `studentsOfTeacher` («мои ученики»). Кодирует разом тип
 *                  ребра, мою роль, мою сторону участия и роль человека
 *                  на другом конце (см. RelationView);
 *   — roleNames  — роли, которыми человек должен обладать ОДНОВРЕМЕННО
 *                  (комбинация с relation: например «мои ученики,
 *                  имеющие роль parent»);
 *   — assignForCourseId — id курса; null — фильтра нет. Если задан,
 *                  из выдачи исключаются пользователи, уже назначенные
 *                  на этот курс (для экрана выбора учеников к назначению).
 */
final readonly class UserListFilter
{
    /**
     * @param list<string> $roleNames
     */
    public function __construct(
        public ?string $search = null,
        public bool $searchById = false,
        public ?RelationView $relation = null,
        public array $roleNames = [],
        public ?int $assignForCourseId = null,
    ) {}

    public static function default(): self
    {
        return new self();
    }

    /**
     * Задан ли фильтр по графу связей.
     */
    public function usesRelations(): bool
    {
        return $this->relation !== null;
    }
}
