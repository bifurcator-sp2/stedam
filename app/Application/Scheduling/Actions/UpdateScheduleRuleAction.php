<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Actions;

use App\Application\LearningDomains\Ports\DomainAccessPortInterface;
use App\Application\LearningDomains\Ports\LearnDomainRepositoryInterface;
use App\Application\Scheduling\DTOs\RescheduledPlan;
use App\Application\Scheduling\Ports\PlaneScheduleRepositoryInterface;
use App\Application\Scheduling\Services\DomainRescheduler;
use App\Application\Scheduling\Services\ScheduleConflictMonitor;
use App\Application\Scheduling\Services\ScheduleNotifier;
use App\Application\Shared\Clock;
use App\Application\Shared\TransactionManagerInterface;
use App\Domain\LearningDomains\Entities\LearnDomain;
use App\Domain\LearningDomains\Exceptions\DomainTypeUnavailable;
use App\Domain\LearningDomains\Exceptions\LearnDomainNotFound;
use App\Domain\LearningDomains\ValueObjects\LearnDomainId;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;
use App\Domain\Scheduling\Exceptions\ScheduleAccessDenied;
use App\Domain\Scheduling\ValueObjects\PlaneScheduleId;
use App\Domain\Scheduling\ValueObjects\ScheduleRules;

/**
 * Правка правил расписания домена (learn_domains.rules,
 * docs/scheduler.md §2.3.4, §2.6, S6).
 *
 * personal — только владелец; group.teacher — владелец и его начальники по
 * цепочке. Обязателен хотя бы один активный лимит (больше 0); лимит
 * max_minutes_per_day не может превышать 720 минут (0 — без ограничения).
 * Изменение правила запускает перепланирование домена и уведомления.
 */
final readonly class UpdateScheduleRuleAction
{
    private const MAX_MINUTES_PER_DAY = 720;

    public function __construct(
        private LearnDomainRepositoryInterface $domains,
        private PlaneScheduleRepositoryInterface $plans,
        private DomainAccessPortInterface $access,
        private DomainRescheduler $rescheduler,
        private ScheduleNotifier $notifier,
        private ScheduleConflictMonitor $conflicts,
        private TransactionManagerInterface $transaction,
        private Clock $clock,
    ) {}

    /**
     * @return list<int> id затронутых планов (их расписание изменилось)
     */
    public function execute(
        UserId $actorId,
        LearnDomainId $domainId,
        ScheduleRules $rules,
    ): array {
        $this->assertAllowedLimit($rules);

        /** @var array{domain: LearnDomain, changed: list<int>} $result */
        $result = $this->transaction->transactional(function () use (
            $actorId,
            $domainId,
            $rules,
        ): array {
            $domain = $this->domains->findById($domainId)
                ?? throw LearnDomainNotFound::withId($domainId->value);

            $this->assertCanManage($actorId, $domain);
            $conflictsBefore = $this->conflicts->capture($domain);

            $now = $this->clock->now();
            $updated = $domain->changeRules($rules, $now);
            $this->domains->save($updated);

            if ($rules->periodical()->enabled) {
                foreach ($this->plans->listActiveByDomain($domainId) as $plan) {
                    $planRules = $plan->rules();

                    if ($planRules->manualSchedules()->isEmpty()) {
                        continue;
                    }

                    $this->plans->save(
                        $plan->changeRules($planRules->withoutManualSchedules(), $now),
                    );
                }
            }

            $changed = $this->changedPlanIds($this->rescheduler->reschedule($updated));
            $this->conflicts->notifyNew($updated, $conflictsBefore);

            return ['domain' => $updated, 'changed' => $changed];
        });

        $this->notifyChanged($result['domain'], $result['changed']);

        return $result['changed'];
    }

    private function assertAllowedLimit(ScheduleRules $rules): void
    {
        $max = $rules->maxMinutesPerDay();

        if ($max !== null && $max > self::MAX_MINUTES_PER_DAY) {
            throw new InvalidScheduleConstraint(
                'max_minutes_per_day must not exceed 720 minutes',
            );
        }
    }

    private function assertCanManage(UserId $actorId, LearnDomain $domain): void
    {
        if ($domain->isPersonal()) {
            if (!$domain->userId()->equals($actorId)) {
                throw ScheduleAccessDenied::forDomain($domain->id()?->value ?? 0);
            }

            return;
        }

        if ($domain->isTeacherGroup()) {
            if (!$this->access->canManageOwnedDomain($actorId->value, $domain->userId()->value)) {
                throw ScheduleAccessDenied::forDomain($domain->id()?->value ?? 0);
            }

            return;
        }

        throw DomainTypeUnavailable::forType($domain->type()->value);
    }

    /**
     * @param list<RescheduledPlan> $results
     * @return list<int>
     */
    private function changedPlanIds(array $results): array
    {
        $ids = [];

        foreach ($results as $result) {
            if ($result->changed()) {
                $ids[] = $result->planeScheduleId->value;
            }
        }

        return $ids;
    }

    /**
     * @param list<int> $planIds
     */
    private function notifyChanged(LearnDomain $domain, array $planIds): void
    {
        $plans = [];

        foreach ($planIds as $planId) {
            $plan = $this->plans->findById(new PlaneScheduleId($planId));
            if ($plan !== null) {
                $plans[] = $plan;
            }
        }

        if ($plans !== []) {
            $this->notifier->notifyScheduleChanged($domain, $plans);
        }
    }
}
