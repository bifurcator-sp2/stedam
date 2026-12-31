<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Queries;

use App\Application\Learn\Ports\StudentLearnRecordsQueryInterface;
use App\Domain\Learn\Enums\LearnStatus;
use App\Domain\Learn\ValueObjects\UserId;
use App\Models\Learn as LearnModel;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Eloquent\Builder;

/**
 * Выборка learns ученика для лент incoming/outdated/grades/now.
 *
 * Ограничение — только планы активных записей ученика (их передаёт
 * Application-слой) и неархивные learns. В выборку не попадают
 * standalone-прохождения без плана. Часть методов (incoming/now) требует
 * заполненный schedule_date; outdated/grades включают и learns без даты.
 */
final class EloquentStudentLearnRecordsQuery implements StudentLearnRecordsQueryInterface
{
    /** @var list<string> */
    private const RELATIONS = [
        'lesson:id,title',
        'learnDomain',
        'planeSchedule:id,object,object_id',
        'latestGrade',
    ];

    public function incoming(UserId $userId, array $planIds, DateTimeImmutable $now, int $limit): array
    {
        if ($planIds === []) {
            return [];
        }

        return $this->base($userId, $planIds)
            ->where('status', LearnStatus::Scheduled->value)
            ->whereNull('started_at')
            ->where('schedule_date', '>', $this->utc($now)->format('Y-m-d H:i:sP'))
            ->orderBy('schedule_date')
            ->orderBy('id')
            ->limit(max(1, $limit))
            ->get()
            ->all();
    }

    public function outdated(UserId $userId, array $planIds, DateTimeImmutable $now, int $limit): array
    {
        if ($planIds === []) {
            return [];
        }

        // Все learns в статусах ранее done: created/scheduled/in_progress,
        // независимо от schedule_date. Сортировка — по близости к now;
        // для learns без schedule_date берём status_date/created_at.
        $effectiveTime = 'COALESCE(learns.schedule_date, learns.status_date, learns.created_at)';

        return $this->base($userId, $planIds, false)
            ->whereIn('status', [
                LearnStatus::Created->value,
                LearnStatus::Scheduled->value,
                LearnStatus::InProgress->value,
            ])
            ->orderByRaw(
                "ABS(EXTRACT(EPOCH FROM ({$effectiveTime} - ?::timestamptz))) ASC",
                [$this->utc($now)->format('Y-m-d H:i:sP')],
            )
            ->orderByDesc('learns.id')
            ->limit(max(1, $limit))
            ->get()
            ->all();
    }

    public function grades(UserId $userId, array $planIds, int $limit): array
    {
        if ($planIds === []) {
            return [];
        }

        // Свежие — выше. Источник даты — последнее событие learn_statuses;
        // для legacy-строк без истории падаем на денормализованный status_date.
        $lastStatusDate = '(SELECT MAX(learn_statuses.status_date) '
            .'FROM learn_statuses WHERE learn_statuses.learn_id = learns.id)';

        return $this->base($userId, $planIds, false)
            ->whereIn('status', [
                LearnStatus::Done->value,
                LearnStatus::Graded->value,
            ])
            ->orderByRaw("COALESCE({$lastStatusDate}, learns.status_date) DESC")
            ->orderByDesc('learns.id')
            ->limit(max(1, $limit))
            ->get()
            ->all();
    }

    public function candidatesForNow(UserId $userId, array $planIds, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        if ($planIds === []) {
            return [];
        }

        return $this->base($userId, $planIds)
            ->whereIn('status', [
                LearnStatus::Scheduled->value,
                LearnStatus::InProgress->value,
            ])
            ->whereBetween('schedule_date', [
                $this->utc($from)->format('Y-m-d H:i:sP'),
                $this->utc($to)->format('Y-m-d H:i:sP'),
            ])
            ->orderByDesc('schedule_date')
            ->orderByDesc('id')
            ->get()
            ->all();
    }

    /**
     * @param  list<int>  $planIds
     * @return Builder<LearnModel>
     */
    private function base(UserId $userId, array $planIds, bool $requireScheduleDate = true): Builder
    {
        $query = LearnModel::query()
            ->where('user_id', $userId->value)
            ->whereIn('plane_schedule_id', $planIds)
            ->whereNull('archived_at')
            ->with(self::RELATIONS);

        if ($requireScheduleDate) {
            $query->whereNotNull('schedule_date');
        }

        return $query;
    }

    private function utc(DateTimeImmutable $moment): DateTimeImmutable
    {
        return $moment->setTimezone(new DateTimeZone('UTC'));
    }
}
