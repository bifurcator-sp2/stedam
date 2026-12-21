<?php

declare(strict_types=1);

namespace App\Application\Course\Ports;

use App\Application\Shared\Pagination\PaginatedResult;
use App\Domain\Course\Entities\CourseAssignment;
use App\Domain\Course\ValueObjects\CourseAssignmentId;
use App\Domain\Course\ValueObjects\CourseId;
use App\Domain\Course\ValueObjects\UserId;

/**
 * Репозиторий агрегата CourseAssignment.
 *
 * @deprecated Legacy: новая подсистема планирования использует
 *             plane_schedules_users, записи таблицы course_assignments
 *             игнорируются (docs/scheduler.md §2.3.6). Порт сохранён до
 *             этапа 4; API/UI пока работают со старой схемой.
 */
interface CourseAssignmentRepositoryInterface
{
    public function findById(CourseAssignmentId $id): ?CourseAssignment;

    public function findByCourseAndStudent(CourseId $courseId, UserId $studentId): ?CourseAssignment;

    public function save(CourseAssignment $assignment): CourseAssignment;

    public function delete(CourseAssignmentId $id): void;

    /**
     * Все назначения курса (для снятия и для листинга).
     *
     * @return list<CourseAssignment>
     */
    public function listByCourse(CourseId $courseId): array;

    /**
     * Назначения курса с постраничным чтением и поиском по ученику.
     *
     * Поиск и семантика — как у GET /users (Community): пустая строка или
     * строка короче 3 символов — «поиска нет»; число → поиск по users.id;
     * строка от 3 символов → ПОЛНОЕ совпадение по email и вхождения по ФИО
     * (first_name, last_name, middle_name). Пагинация без COUNT (выборка
     * perPage+1 строки, `total` приблизительный — достаточно для
     * meta/has_more_pages).
     *
     * @param ?string $search нормализованный запрос (null — без поиска)
     * @param bool $searchById поиск только по users.id
     * @return PaginatedResult<CourseAssignment>
     */
    public function paginateByCourse(
        CourseId $courseId,
        ?string $search,
        bool $searchById,
        int $page,
        int $perPage,
    ): PaginatedResult;

    /**
     * Все назначения ученика.
     *
     * @return list<CourseAssignment>
     */
    public function listByStudent(UserId $studentId): array;

    public function exists(CourseId $courseId, UserId $studentId): bool;
}
