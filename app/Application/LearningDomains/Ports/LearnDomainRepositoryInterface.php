<?php

declare(strict_types=1);

namespace App\Application\LearningDomains\Ports;

use App\Application\Shared\Pagination\PaginatedResult;
use App\Domain\LearningDomains\Entities\LearnDomain;
use App\Domain\LearningDomains\ValueObjects\LearnDomainId;
use App\Domain\LearningDomains\ValueObjects\UserId;
use DateTimeImmutable;

/**
 * Репозиторий агрегата LearnDomain (docs/scheduler.md §2.6).
 */
interface LearnDomainRepositoryInterface
{
    public function findById(LearnDomainId $id): ?LearnDomain;

    public function findPersonalByUser(UserId $userId): ?LearnDomain;

    public function findTeacherGroupByUser(UserId $userId): ?LearnDomain;

    /**
     * Домены, для которых в их timezone уже наступил новый локальный день,
     * а маркер последнего полностью спланированного дня отсутствует или
     * относится к прошлому локальному дню (docs/scheduler.md §2.5.4).
     *
     * @return list<LearnDomain>
     */
    public function listDueForDailyPlanning(DateTimeImmutable $now): array;

    /**
     * Домены, у которых updated_at строго новее `$since` (сканер изменений
     * расписания).
     *
     * @return list<LearnDomain>
     */
    public function listUpdatedSince(DateTimeImmutable $since): array;

    /**
     * Загрузить домен для дневного планирования с блокировкой строки
     * (SELECT ... FOR UPDATE). Вызывается внутри транзакции действия.
     */
    public function lockById(LearnDomainId $id): ?LearnDomain;

    /**
     * Сохранить агрегат. Новый домен получает id; конфликт уникальности
     * personal/group.teacher маппится в DuplicateDomain.
     */
    public function save(LearnDomain $domain): LearnDomain;

    /**
     * Сохранить только конфликты, не меняя updated_at домена: сканер
     * изменений не должен принимать запись отчёта за изменение расписания.
     */
    public function saveConflicts(LearnDomain $domain): LearnDomain;

    public function delete(LearnDomainId $id): void;

    /**
     * Есть ли у домена учебные планы (включая мягко удалённые).
     * Пока true — домен удалять нельзя (§2.3.1).
     */
    public function hasPlaneSchedules(LearnDomainId $id): bool;

    /**
     * Листинг групповых доменов для смотрящего.
     *
     * Область видимости — объединение:
     *  - $all === true — без ограничений (admin);
     *  - $ownerIds — домены этих владельцев (создатель/начальник по цепочке);
     *  - $enrolledDomainIds — домены, видимые через активную запись ученика
     *    (или его ребёнка) на план.
     *
     * @param list<int> $ownerIds
     * @param list<int> $enrolledDomainIds
     * @return PaginatedResult<LearnDomain>
     */
    public function paginateGroupDomains(
        bool $all,
        array $ownerIds,
        array $enrolledDomainIds,
        ?string $search,
        int $page,
        int $perPage,
    ): PaginatedResult;
}
