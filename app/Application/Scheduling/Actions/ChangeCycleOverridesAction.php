<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Actions;

use App\Application\LearningDomains\Actions\GetLearnDomainAction;
use App\Application\Scheduling\Ports\CourseCatalogPortInterface;
use App\Application\Scheduling\Ports\PlaneScheduleRepositoryInterface;
use App\Application\Scheduling\Services\DomainScheduleCalculator;
use App\Domain\LearningDomains\Entities\LearnDomain;
use App\Domain\LearningDomains\ValueObjects\LearnDomainId;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\Entities\PlaneSchedule;
use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;
use App\Domain\Scheduling\ValueObjects\CycleOverride;
use App\Domain\Scheduling\ValueObjects\CycleOverrideAction;
use App\Domain\Scheduling\ValueObjects\CycleOverrides;
use App\Domain\Scheduling\ValueObjects\CycleSlot;
use App\Domain\Scheduling\ValueObjects\TimeWindow;
use LogicException;

/**
 * Ручные перестановки уроков в n-недельном штампе периодичного домена
 * (learn_domains.rules.cycleOverrides).
 *
 * Каждая операция адресуется курсу (course_id) и плану (plane_schedule_id)
 * домена, номеру урока в штампе и слотам. После изменения правил домен
 * пересчитывается через UpdateScheduleRuleAction: перепланирование,
 * обновление date_to и scheduled-learns, уведомления и проверка конфликтов.
 *
 * Правки имеют полный приоритет при отрисовке: они применяются к готовому
 * шаблону цикла уже после планировщика и могут нарушать доступность, лимиты
 * и другие правила. Ответственность за итог несёт пользователь.
 */
final readonly class ChangeCycleOverridesAction
{
    private const array OPERATION_KEYS = [
        'plane_schedule_id',
        'course_id',
        'lesson_number',
        'action',
        'from',
        'to',
    ];

    public function __construct(
        private GetLearnDomainAction $getDomain,
        private PlaneScheduleRepositoryInterface $plans,
        private CourseCatalogPortInterface $catalog,
        private DomainScheduleCalculator $calculator,
        private UpdateScheduleRuleAction $updateRule,
    ) {}

    /**
     * @return list<int> id планов, чьё расписание изменилось
     */
    public function clear(UserId $actorId, LearnDomainId $domainId): array
    {
        $domain = $this->load($actorId, $domainId);

        return $this->saveOverrides($actorId, $domain, CycleOverrides::empty());
    }

    /**
     * @return list<int> id планов, чьё расписание изменилось
     */
    public function move(
        UserId $actorId,
        LearnDomainId $domainId,
        ?int $planeScheduleId,
        ?int $courseId,
        int $lessonNumber,
        ?CycleSlot $from,
        CycleSlot $to,
    ): array {
        $domain = $this->load($actorId, $domainId);
        $plan = $this->activePlan($domain, $planeScheduleId, $courseId);
        $current = $domain->rules()->cycleOverrides();
        $slots = $this->calculator->previewCycleStamp($domain, $plan, $current);

        $from ??= $this->slotAt($slots, $lessonNumber);
        $override = $this->override(
            $plan,
            $lessonNumber,
            CycleOverrideAction::Move,
            $from,
            $to,
        );
        $next = $current->with($override);

        $this->calculator->previewCycleStamp($domain, $plan, $next);

        return $this->saveOverrides($actorId, $domain, $next);
    }

    /**
     * @return list<int> id планов, чьё расписание изменилось
     */
    public function remove(
        UserId $actorId,
        LearnDomainId $domainId,
        ?int $planeScheduleId,
        ?int $courseId,
        int $lessonNumber,
        ?CycleSlot $from,
    ): array {
        $domain = $this->load($actorId, $domainId);
        $plan = $this->activePlan($domain, $planeScheduleId, $courseId);
        $current = $domain->rules()->cycleOverrides();
        $slots = $this->calculator->previewCycleStamp($domain, $plan, $current);

        $from ??= $this->slotAt($slots, $lessonNumber);
        $override = $this->override(
            $plan,
            $lessonNumber,
            CycleOverrideAction::Remove,
            $from,
            null,
        );
        $next = $current->with($override);

        $this->calculator->previewCycleStamp($domain, $plan, $next);

        return $this->saveOverrides($actorId, $domain, $next);
    }

    /**
     * Добавить урок курса в штамп. lessonNumber — позиция вставки в штампе
     * (1..C+1, где C — текущее число слотов плана) и одновременно номер
     * урока курса. Урок должен существовать в опубликованном курсе.
     *
     * @return list<int> id планов, чьё расписание изменилось
     */
    public function add(
        UserId $actorId,
        LearnDomainId $domainId,
        ?int $planeScheduleId,
        ?int $courseId,
        int $lessonNumber,
        CycleSlot $to,
    ): array {
        $domain = $this->load($actorId, $domainId);
        $plan = $this->activePlan($domain, $planeScheduleId, $courseId);
        $current = $domain->rules()->cycleOverrides();

        $object = $plan->object();
        $lessonIds = $object->isCourse()
            ? $this->catalog->publishedScheduledLessonIds($object->objectId)
            : null;
        if ($lessonIds === null) {
            throw new InvalidScheduleConstraint(
                "Course {$object->objectId} is not available for planning"
            );
        }

        $override = $this->override(
            $plan,
            $lessonNumber,
            CycleOverrideAction::Add,
            null,
            $to,
        );
        $next = $current->with($override);

        $this->calculator->previewCycleStamp($domain, $plan, $next);

        return $this->saveOverrides($actorId, $domain, $next);
    }

    /**
     * Поменять два урока (одного или разных курсов) местами. В штамп
     * записываются две операции move: из слота A в B и из B в A.
     *
     * @return list<int> id планов, чьё расписание изменилось
     */
    public function swap(
        UserId $actorId,
        LearnDomainId $domainId,
        ?int $firstPlaneScheduleId,
        ?int $firstCourseId,
        int $firstLessonNumber,
        ?CycleSlot $firstSlot,
        ?int $secondPlaneScheduleId,
        ?int $secondCourseId,
        int $secondLessonNumber,
        ?CycleSlot $secondSlot,
    ): array {
        $domain = $this->load($actorId, $domainId);
        $firstPlan = $this->activePlan($domain, $firstPlaneScheduleId, $firstCourseId);
        $secondPlan = $this->activePlan($domain, $secondPlaneScheduleId, $secondCourseId);
        $current = $domain->rules()->cycleOverrides();

        $firstPlanId = $this->planId($firstPlan);
        $secondPlanId = $this->planId($secondPlan);
        if ($firstPlanId === $secondPlanId && $firstLessonNumber === $secondLessonNumber) {
            throw new InvalidScheduleConstraint('Cannot swap a lesson with itself');
        }

        $firstSlots = $this->calculator->previewCycleStamp($domain, $firstPlan, $current);
        $secondSlots = $firstPlanId === $secondPlanId
            ? $firstSlots
            : $this->calculator->previewCycleStamp($domain, $secondPlan, $current);

        $actualA = $this->slotAt($firstSlots, $firstLessonNumber);
        $actualB = $this->slotAt($secondSlots, $secondLessonNumber);

        if ($firstSlot !== null && ! $firstSlot->equals($actualA)) {
            throw new InvalidScheduleConstraint('First swap source slot does not match the lesson');
        }
        if ($secondSlot !== null && ! $secondSlot->equals($actualB)) {
            throw new InvalidScheduleConstraint('Second swap source slot does not match the lesson');
        }

        $slotA = $actualA;
        $slotB = $actualB;

        $next = $current->with(
            $this->override(
                $firstPlan,
                $firstLessonNumber,
                CycleOverrideAction::Move,
                $slotA,
                $slotB,
            ),
            $this->override(
                $secondPlan,
                $secondLessonNumber,
                CycleOverrideAction::Move,
                $slotB,
                $slotA,
            ),
        );

        $this->calculator->previewCycleStamp($domain, $firstPlan, $next);
        if ($secondPlanId !== $firstPlanId) {
            $this->calculator->previewCycleStamp($domain, $secondPlan, $next);
        }

        return $this->saveOverrides($actorId, $domain, $next);
    }

    /**
     * Полностью заменить список правок (например, для отмены/импорта).
     * Операции применяются последовательно от автоматического штампа.
     *
     * @param  list<array<string, mixed>>  $rawOverrides
     * @return list<int> id планов, чьё расписание изменилось
     */
    public function replace(
        UserId $actorId,
        LearnDomainId $domainId,
        array $rawOverrides,
    ): array {
        $domain = $this->load($actorId, $domainId);
        $working = CycleOverrides::empty();

        foreach (array_values($rawOverrides) as $raw) {
            if (! is_array($raw)) {
                throw new InvalidScheduleConstraint('Cycle override must be an object');
            }

            TimeWindow::assertKnownKeys($raw, self::OPERATION_KEYS);

            $actionValue = $raw['action'] ?? null;
            $action = is_string($actionValue)
                ? CycleOverrideAction::tryFrom($actionValue)
                : null;
            if ($action === null) {
                throw new InvalidScheduleConstraint(
                    'Cycle override action must be move, remove or add'
                );
            }

            $lessonNumber = $raw['lesson_number'] ?? null;
            if (! is_int($lessonNumber) || $lessonNumber < 1) {
                throw new InvalidScheduleConstraint(
                    'Cycle override lesson_number must be a positive integer'
                );
            }

            $plan = $this->activePlan(
                $domain,
                isset($raw['plane_schedule_id']) ? (int) $raw['plane_schedule_id'] : null,
                isset($raw['course_id']) ? (int) $raw['course_id'] : null,
            );

            $current = $working;
            $slots = $this->calculator->previewCycleStamp($domain, $plan, $current);

            $from = array_key_exists('from', $raw) && $raw['from'] !== null
                ? CycleSlot::fromArray($raw['from'])
                : null;
            $to = array_key_exists('to', $raw) && $raw['to'] !== null
                ? CycleSlot::fromArray($raw['to'])
                : null;

            if ($action === CycleOverrideAction::Add) {
                if ($from !== null) {
                    throw new InvalidScheduleConstraint('add must not contain from');
                }
            } else {
                $from ??= $this->slotAt($slots, $lessonNumber);
                if ($action === CycleOverrideAction::Remove) {
                    if ($to !== null) {
                        throw new InvalidScheduleConstraint('remove must not contain to');
                    }
                    $to = null;
                }
            }

            $working = $current->with($this->override(
                $plan,
                $lessonNumber,
                $action,
                $from,
                $to,
            ));

            $this->calculator->previewCycleStamp($domain, $plan, $working);
        }

        return $this->saveOverrides($actorId, $domain, $working);
    }

    private function load(UserId $actorId, LearnDomainId $domainId): LearnDomain
    {
        return $this->getDomain->execute($actorId, $domainId);
    }

    private function activePlan(
        LearnDomain $domain,
        ?int $planeScheduleId,
        ?int $courseId,
    ): PlaneSchedule {
        $domainId = $domain->id()
            ?? throw new LogicException('Saved learn domain must have an id');
        $plans = $this->plans->listActiveByDomain($domainId);

        if ($planeScheduleId !== null) {
            foreach ($plans as $plan) {
                $id = $plan->id()
                    ?? throw new LogicException('Active plane schedule must have an id');
                if ($id->value !== $planeScheduleId) {
                    continue;
                }

                if ($courseId !== null && $plan->object()->objectId !== $courseId) {
                    throw new InvalidScheduleConstraint(
                        "Plane schedule {$planeScheduleId} does not belong to course {$courseId}"
                    );
                }

                return $plan;
            }

            throw new InvalidScheduleConstraint(
                "Active plane schedule {$planeScheduleId} was not found in the domain"
            );
        }

        if ($courseId === null) {
            throw new InvalidScheduleConstraint(
                'plane_schedule_id or course_id is required'
            );
        }

        $matches = array_values(array_filter(
            $plans,
            static fn (PlaneSchedule $plan): bool => $plan->object()->isCourse() && $plan->object()->objectId === $courseId,
        ));

        if ($matches === []) {
            throw new InvalidScheduleConstraint(
                "Course {$courseId} is not scheduled in the domain"
            );
        }
        if (count($matches) > 1) {
            throw new InvalidScheduleConstraint(
                "Several plans use course {$courseId}; plane_schedule_id is required"
            );
        }

        return $matches[0];
    }

    private function planId(PlaneSchedule $plan): int
    {
        return $plan->id()?->value
            ?? throw new LogicException('Active plane schedule must have an id');
    }

    /**
     * @param  list<CycleSlot>  $slots
     */
    private function slotAt(array $slots, int $lessonNumber): CycleSlot
    {
        return $slots[$lessonNumber - 1]
            ?? throw new InvalidScheduleConstraint(
                "Lesson {$lessonNumber} is outside the stamp"
            );
    }

    private function override(
        PlaneSchedule $plan,
        int $lessonNumber,
        CycleOverrideAction $action,
        ?CycleSlot $from,
        ?CycleSlot $to,
    ): CycleOverride {
        $object = $plan->object();
        if (! $object->isCourse()) {
            throw new InvalidScheduleConstraint(
                'Cycle overrides are supported only for course plans'
            );
        }

        return new CycleOverride(
            planeScheduleId: $this->planId($plan),
            courseId: $object->objectId,
            lessonNumber: $lessonNumber,
            action: $action,
            from: $from,
            to: $to,
        );
    }

    /**
     * @return list<int>
     */
    private function saveOverrides(
        UserId $actorId,
        LearnDomain $domain,
        CycleOverrides $overrides,
    ): array {
        $domainId = $domain->id()
            ?? throw new LogicException('Saved learn domain must have an id');

        return $this->updateRule->execute(
            $actorId,
            $domainId,
            $domain->rules()->withCycleOverrides($overrides),
        );
    }
}
