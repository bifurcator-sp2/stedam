<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Actions;

use App\Application\LearningDomains\Ports\LearnDomainRepositoryInterface;
use App\Application\Scheduling\DTOs\PlanDomainDayResult;
use App\Application\Scheduling\Ports\LearnSchedulePortInterface;
use App\Application\Scheduling\Ports\PlaneScheduleRepositoryInterface;
use App\Application\Scheduling\Ports\PlaneScheduleUserRepositoryInterface;
use App\Application\Scheduling\Services\DomainScheduleCalculator;
use App\Application\Shared\Clock;
use App\Application\Shared\TransactionManagerInterface;
use App\Domain\Learn\ValueObjects\LessonId as LearnLessonId;
use App\Domain\Learn\ValueObjects\UserId as LearnUserId;
use App\Domain\LearningDomains\Exceptions\LearnDomainNotFound;
use App\Domain\LearningDomains\ValueObjects\LearnDomainId;
use App\Domain\Scheduling\ValueObjects\LocalDate;
use App\Domain\Scheduling\ValueObjects\PlannedLesson;
use DateTimeImmutable;
use LogicException;

/**
 * Дневное планирование одного домена (docs/scheduler.md §2.5.4, S5).
 *
 * Обрабатывает все локальные дни от следующего после scheduled_date до
 * текущей локальной даты включительно. Для каждого дня берёт рассчитанные
 * вхождения всех активных планов домена и идемпотентно материализует
 * scheduled Learns для записанных учеников. Маркер scheduled_date
 * выставляется только после полного успеха — внутри той же транзакции.
 */
final readonly class PlanDomainDayAction
{
    public function __construct(
        private LearnDomainRepositoryInterface $domains,
        private PlaneScheduleRepositoryInterface $plans,
        private PlaneScheduleUserRepositoryInterface $enrollments,
        private DomainScheduleCalculator $calculator,
        private LearnSchedulePortInterface $learns,
        private TransactionManagerInterface $transaction,
        private Clock $clock,
    ) {}

    public function execute(LearnDomainId $domainId): PlanDomainDayResult
    {
        return $this->transaction->transactional(function () use ($domainId): PlanDomainDayResult {
            $domain = $this->domains->lockById($domainId)
                ?? throw LearnDomainNotFound::withId($domainId->value);

            $now = $this->clock->now();
            $timezone = $domain->timezone()->toDateTimeZone();
            $today = LocalDate::fromDateTime($now, $timezone);
            $marker = $domain->scheduledDate();

            // Первый запуск (метки нет): исторический бэклог не создаём,
            // начинаем с текущего локального дня. Иначе догоняем все
            // пропущенные локальные дни включительно по сегодня.
            $firstDay = $marker === null
                ? $today
                : LocalDate::fromDateTime($marker, $timezone)->addDays(1);

            if ($firstDay->isAfter($today)) {
                return new PlanDomainDayResult(0);
            }

            $days = [];
            for ($day = $firstDay; !$day->isAfter($today); $day = $day->addDays(1)) {
                $days[] = $day;
            }

            $schedules = $this->calculator->planAll($domain);
            $activePlans = $this->plans->listActiveByDomain($domainId);

            /** @var array<int, list<\App\Domain\Scheduling\Entities\PlaneScheduleUser>> $studentsByPlan */
            $studentsByPlan = [];
            foreach ($activePlans as $plan) {
                $planId = $plan->id()
                    ?? throw new LogicException('Saved plane schedule must have an id');
                $studentsByPlan[$planId->value] = $this->enrollments->listActiveByPlan($planId);
            }

            foreach ($days as $day) {
                foreach ($activePlans as $plan) {
                    $planId = $plan->id()
                        ?? throw new LogicException('Saved plane schedule must have an id');
                    $planned = $schedules[$planId->value] ?? null;

                    if ($planned === null) {
                        continue;
                    }

                    $students = $studentsByPlan[$planId->value] ?? [];
                    if ($students === []) {
                        continue;
                    }

                    $occurrences = array_values(array_filter(
                        $planned->occurrences(),
                        static fn (PlannedLesson $occurrence): bool =>
                            LocalDate::fromDateTime($occurrence->interval->start, $timezone)
                                ->equals($day),
                    ));

                    if ($occurrences === []) {
                        continue;
                    }

                    foreach ($occurrences as $occurrence) {
                        foreach ($students as $enrollment) {
                            $this->learns->schedule(
                                studentId: new LearnUserId($enrollment->userId()->value),
                                lessonId: new LearnLessonId($occurrence->lessonId),
                                learnDomainId: $plan->learnDomainId(),
                                planeScheduleId: $planId,
                                scheduledAt: $occurrence->interval->start,
                                now: $now,
                            );
                        }
                    }
                }
            }

            // Маркер — только после успешного планирования всех дней;
            // падение выше откатывает транзакцию и не оставляет метку.
            $this->domains->save($domain->markScheduledDate($now));

            return new PlanDomainDayResult(count($days));
        });
    }
}
