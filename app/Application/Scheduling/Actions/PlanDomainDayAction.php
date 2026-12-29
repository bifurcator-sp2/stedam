<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Actions;

use App\Application\LearningDomains\Ports\LearnDomainRepositoryInterface;
use App\Application\Scheduling\DTOs\PlanDomainDayResult;
use App\Application\Scheduling\Ports\PlaneScheduleRepositoryInterface;
use App\Application\Scheduling\Ports\PlaneScheduleUserRepositoryInterface;
use App\Application\Scheduling\Services\SequentialLessonMaterializer;
use App\Application\Shared\Clock;
use App\Application\Shared\TransactionManagerInterface;
use App\Domain\LearningDomains\Exceptions\LearnDomainNotFound;
use App\Domain\LearningDomains\ValueObjects\LearnDomainId;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\ValueObjects\LocalDate;
use LogicException;

/**
 * Дневное планирование одного домена (docs/scheduler.md §2.5.4).
 *
 * После перехода на последовательную выдачу learns крон больше не выдает
 * уроки «на дату»: он лишь довыдаёт каждому записанному ученику текущий
 * открытый блок (задания и следующее занятие), если его ещё нет. Это
 * страховка/догон после прохождения занятия: штатно следующий блок выдаёт
 * слушатель LearnStatusChanged.
 *
 * Маркер scheduled_date по-прежнему выставляется только после полного
 * успеха — внутри той же транзакции.
 */
final readonly class PlanDomainDayAction
{
    public function __construct(
        private LearnDomainRepositoryInterface $domains,
        private PlaneScheduleRepositoryInterface $plans,
        private PlaneScheduleUserRepositoryInterface $enrollments,
        private SequentialLessonMaterializer $materializer,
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

            $days = 0;
            for ($day = $firstDay; !$day->isAfter($today); $day = $day->addDays(1)) {
                $days++;
            }

            $activePlans = $this->plans->listActiveByDomain($domainId);

            foreach ($activePlans as $plan) {
                $planId = $plan->id()
                    ?? throw new LogicException('Saved plane schedule must have an id');

                foreach ($this->enrollments->listActiveByPlan($planId) as $enrollment) {
                    $this->materializer->materializeNext(
                        $plan,
                        new UserId($enrollment->userId()->value),
                        $now,
                    );
                }
            }

            // Маркер — только после успешного планирования всех дней;
            // падение выше откатывает транзакцию и не оставляет метку.
            $this->domains->save($domain->markScheduledDate($now));

            return new PlanDomainDayResult($days);
        });
    }
}
