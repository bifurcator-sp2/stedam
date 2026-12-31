<?php

declare(strict_types=1);

namespace App\Application\Learn\Ports;

use App\Domain\Learn\ValueObjects\UserId;
use App\Models\Learn;
use DateTimeImmutable;

/**
 * Read-side: выборка learns ученика для лент расписания.
 *
 * Все методы работают только по конкретному ученику и переданным планам
 * (то есть по доменам, где у ученика есть активные записи на курсы), с
 * неархивными learns. Возвращаются Eloquent-модели с загруженными
 * lesson / learnDomain / planeSchedule / latestGrade — как в других
 * read-портах Learn.
 */
interface StudentLearnRecordsQueryInterface
{
    /**
     * Ближайшие ещё не начатые занятия: status = scheduled, started_at null,
     * schedule_date > now. Сортировка — по возрастанию schedule_date.
     *
     * @param  list<int>  $planIds
     * @return list<Learn>
     */
    public function incoming(UserId $userId, array $planIds, DateTimeImmutable $now, int $limit): array;

    /**
     * Все незавершённые занятия (статусы created/scheduled/in_progress)
     * независимо от schedule_date. Сортировка — по близости к now
     * (эффективное время — schedule_date, иначе status_date/created_at).
     *
     * @param  list<int>  $planIds
     * @return list<Learn>
     */
    public function outdated(UserId $userId, array $planIds, DateTimeImmutable $now, int $limit): array;

    /**
     * Все занятия в статусах done/graded (включая learns без schedule_date).
     * Сортировка — по последнему learn_statuses.status_date (свежие первее).
     *
     * @param  list<int>  $planIds
     * @return list<Learn>
     */
    public function grades(UserId $userId, array $planIds, int $limit): array;

    /**
     * Кандидаты в ленту now: незавершённые занятия (scheduled/in_progress),
     * начавшиеся в интервале [$from, $to]. Финальную проверку попадания
     * текущего момента в интервал делает Application-слой.
     *
     * @param  list<int>  $planIds
     * @return list<Learn>
     */
    public function candidatesForNow(UserId $userId, array $planIds, DateTimeImmutable $from, DateTimeImmutable $to): array;
}
