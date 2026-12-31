<?php

declare(strict_types=1);

namespace App\Application\Learn\Actions;

use App\Application\Learn\DTOs\StudentLearnItem;
use App\Application\Learn\DTOs\StudentLearns;
use App\Application\Learn\Ports\StudentLearnRecordsQueryInterface;
use App\Application\LearningDomains\Ports\LearnDomainRepositoryInterface;
use App\Application\Scheduling\Ports\PlaneScheduleRepositoryInterface;
use App\Application\Scheduling\Ports\PlaneScheduleUserRepositoryInterface;
use App\Application\Scheduling\Services\DomainScheduleCalculator;
use App\Application\Shared\Clock;
use App\Domain\Learn\ValueObjects\UserId;
use App\Domain\LearningDomains\Entities\LearnDomain;
use App\Domain\LearningDomains\ValueObjects\UserId as DomainUserId;
use App\Domain\Scheduling\Entities\PlaneSchedule;
use App\Domain\Scheduling\ValueObjects\PlannedSchedule;
use App\Models\Learn as LearnModel;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Лента занятий ученика по всем доменам, где у него есть активные записи
 * на курсы (планы).
 *
 * Возвращает четыре набора:
 *  - incoming — будущие scheduled-learns, ещё не начатые (в ближайшие первыми);
 *  - outdated — непройденные занятия с schedule_date в прошлом (свежие первыми);
 *  - grades  — done/graded, свежие по learn_statuses.status_date первыми;
 *  - now     — занятия, чей плановый интервал покрывает текущий момент
 *              (позже начавшиеся первыми).
 *
 * Каждый набор ограничен 10 элементами. Интервал занятия для now берётся из
 * текущего расчёта расписания плана; для ручных/недоступных расчётов —
 * часовой слот (как у ручных постановок).
 */
final readonly class GetStudentLearnsAction
{
    public function __construct(
        private StudentLearnRecordsQueryInterface $records,
        private PlaneScheduleUserRepositoryInterface $enrollments,
        private PlaneScheduleRepositoryInterface $plans,
        private LearnDomainRepositoryInterface $domains,
        private DomainScheduleCalculator $calculator,
        private Clock $clock,
    ) {}

    public function execute(UserId $userId): StudentLearns
    {
        $now = $this->clock->now();
        $utcNow = $now->setTimezone(new DateTimeZone('UTC'));

        /** @var array<int, PlaneSchedule> $plansById */
        $plansById = $this->activePlans($userId);
        $planIds = array_keys($plansById);

        $incoming = $this->records->incoming($userId, $planIds, $utcNow, 10);
        $grades = $this->records->grades($userId, $planIds, 10);

        // now: считаем из кандидатов, начавшихся не раньше чем два часа назад.
        // Плановый слот занятия не длиннее часа, запас в два часа покрывает
        // любые переходы/DST и ручные постановки.
        $nowCandidates = $this->records->candidatesForNow(
            $userId,
            $planIds,
            $utcNow->modify('-2 hours'),
            $utcNow,
        );

        /** @var list<array{model: LearnModel, start: DateTimeImmutable}> $currentNow */
        $currentNow = [];
        /** @var array<int, PlannedSchedule|null> $scheduleCache */
        $scheduleCache = [];
        /** @var array<int, ?LearnDomain> $domainCache */
        $domainCache = [];

        foreach ($nowCandidates as $model) {
            $start = DateTimeImmutable::createFromInterface($model->schedule_date);
            $end = $this->sessionEnd($model, $plansById, $scheduleCache, $domainCache);

            if ($start <= $utcNow && $utcNow < $end) {
                $currentNow[] = ['model' => $model, 'start' => $start];
            }
        }

        usort(
            $currentNow,
            static fn (array $a, array $b): int => $b['start']->getTimestamp() <=> $a['start']->getTimestamp()
                ?: (int) $b['model']->id <=> (int) $a['model']->id,
        );
        $currentNow = array_slice($currentNow, 0, 10);

        $outdated = $this->records->outdated(
            $userId,
            $planIds,
            $utcNow,
            10,
        );

        $personal = $this->domains->findPersonalByUser(
            new DomainUserId($userId->value),
        );
        $personalTimezone = $personal?->timezone()->toDateTimeZone()
            ?? new DateTimeZone((string) config('app.timezone', 'UTC'));

        return new StudentLearns(
            incoming: array_map(
                fn (LearnModel $model): StudentLearnItem => $this->toItem($model, $utcNow),
                $incoming,
            ),
            outdated: array_map(
                fn (LearnModel $model): StudentLearnItem => $this->toItem($model, $utcNow),
                $outdated,
            ),
            grades: array_map(
                fn (LearnModel $model): StudentLearnItem => $this->toItem($model, $utcNow),
                $grades,
            ),
            now: array_map(
                fn (array $entry): StudentLearnItem => $this->toItem($entry['model'], $utcNow),
                $currentNow,
            ),
            currentTime: $this->currentTimeLabel($now, $personalTimezone),
        );
    }

    /**
     * Активные планы ученика: только не удалённые планы, на которые есть
     * активная запись. Это и есть «домены, где у него есть записи на курсы».
     *
     * @return array<int, PlaneSchedule>
     */
    private function activePlans(UserId $userId): array
    {
        $studentId = new DomainUserId($userId->value);
        $plans = [];

        foreach ($this->enrollments->listActiveByUser($studentId) as $enrollment) {
            $plan = $this->plans->findById($enrollment->planeScheduleId());

            if ($plan === null || $plan->isDeleted() || $plan->id() === null) {
                continue;
            }

            $plans[$plan->id()->value] = $plan;
        }

        return $plans;
    }

    /**
     * Конец планового интервала конкретного learn.
     *
     * @param  array<int, PlaneSchedule>  $plansById
     * @param  array<int, PlannedSchedule|null>  $scheduleCache
     * @param  array<int, ?LearnDomain>  $domainCache
     */
    private function sessionEnd(
        LearnModel $model,
        array $plansById,
        array &$scheduleCache,
        array &$domainCache,
    ): DateTimeImmutable {
        $start = DateTimeImmutable::createFromInterface($model->schedule_date);
        $planId = $model->plane_schedule_id;
        $plan = $planId !== null ? ($plansById[$planId] ?? null) : null;

        if ($plan === null) {
            return $start->modify('+1 hour');
        }

        $domainId = $plan->learnDomainId()->value;
        $domain = $domainCache[$domainId] ??= $this->domains->findById(
            $plan->learnDomainId(),
        );

        if ($domain === null) {
            return $start->modify('+1 hour');
        }

        if (! array_key_exists($planId, $scheduleCache)) {
            try {
                $scheduleCache[$planId] = $this->calculator->planForPlan($domain, $plan);
            } catch (\Throwable) {
                // План мог быть уже удалён/курс снят с публикации. Лента не
                // должна падать из-за одного плана — используем часовой слот.
                $scheduleCache[$planId] = null;
            }
        }

        $planned = $scheduleCache[$planId];
        if ($planned === null) {
            return $start->modify('+1 hour');
        }

        foreach ($planned->occurrences() as $occurrence) {
            if ($occurrence->lessonId === (int) $model->lesson_id
                && $occurrence->interval->start->getTimestamp() === $start->getTimestamp()
            ) {
                return $occurrence->interval->end;
            }
        }

        return $start->modify('+1 hour');
    }

    private function toItem(LearnModel $model, DateTimeImmutable $now): StudentLearnItem
    {
        $scheduleDate = $model->schedule_date !== null
            ? DateTimeImmutable::createFromInterface($model->schedule_date)
            : null;
        $timezoneName = $model->learnDomain?->timezone
            ?? (string) config('app.timezone', 'UTC');
        $timezone = new DateTimeZone($timezoneName);
        $local = $scheduleDate?->setTimezone($timezone);
        $anchorSource = $model->status_date ?? $model->created_at;
        $anchor = $scheduleDate
            ?? ($anchorSource !== null
                ? DateTimeImmutable::createFromInterface($anchorSource)
                : $now);
        $latestGrade = $model->latestGrade;

        return new StudentLearnItem(
            learnId: (int) $model->id,
            lessonId: (int) $model->lesson_id,
            lessonTitle: $model->lesson?->title,
            learnDomainId: $model->learn_domain_id,
            domainTitle: $model->learnDomain?->title,
            domainType: $model->learnDomain?->type?->value,
            timezone: $timezoneName,
            planeScheduleId: $model->plane_schedule_id,
            object: $model->planeSchedule?->object,
            objectId: $model->planeSchedule?->object_id,
            status: $model->status->value,
            preGrade: $latestGrade?->pre_grade !== null
                ? (float) $latestGrade->pre_grade
                : null,
            grade: $latestGrade?->grade !== null
                ? (float) $latestGrade->grade
                : null,
            scheduleDate: $scheduleDate,
            localDate: $local?->format('Y-m-d'),
            startLocal: $local?->format('H:i'),
            relativeTime: $this->relativeTime($anchor, $now),
        );
    }

    private function relativeTime(DateTimeImmutable $moment, DateTimeImmutable $now): string
    {
        $locale = app()->getLocale() ?: 'ru';

        if (abs($now->getTimestamp() - $moment->getTimestamp()) < 60) {
            return str_starts_with($locale, 'ru') ? 'сейчас' : 'now';
        }

        return CarbonImmutable::instance($moment)
            ->locale($locale)
            ->diffForHumans($now, [
                'syntax' => CarbonInterface::DIFF_RELATIVE_TO_NOW,
                'parts' => 1,
            ]);
    }

    private function currentTimeLabel(DateTimeImmutable $now, DateTimeZone $timezone): string
    {
        $locale = app()->getLocale() ?: 'ru';
        $formatted = CarbonImmutable::instance($now->setTimezone($timezone))
            ->locale($locale)
            ->translatedFormat('l, j F Y');

        return str_starts_with($locale, 'ru') ? $formatted.' г.' : $formatted;
    }
}
