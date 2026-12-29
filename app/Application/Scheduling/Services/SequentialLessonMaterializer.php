<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Services;

use App\Application\LearningDomains\Ports\LearnDomainRepositoryInterface;
use App\Application\Scheduling\DTOs\CourseLessonEntry;
use App\Application\Scheduling\Ports\CourseCatalogPortInterface;
use App\Application\Scheduling\Ports\LearnSchedulePortInterface;
use App\Application\Scheduling\Ports\PlaneScheduleUserRepositoryInterface;
use App\Domain\Learn\Enums\LearnStatus;
use App\Domain\Learn\ValueObjects\LessonId as LearnLessonId;
use App\Domain\Learn\ValueObjects\UserId as LearnUserId;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\Entities\PlaneSchedule;
use DateTimeImmutable;
use LogicException;

/**
 * Последовательная выдача learns по плану.
 *
 * Уроки курса идут строго по порядку. Ученик получает:
 *   - при записи — всё до первого занятия включительно (задания перед ним
 *     и само первое занятие);
 *   - после прохождения занятия (done) — все задания между ним и следующим
 *     занятием плюс следующее занятие;
 *   - после последнего занятия — оставшиеся задания.
 *
 * Занятия получают scheduled Learn с плановой датой; задания — created Learn
 * без schedule_date (в расписание они не ставятся). Выдача идемпотентна:
 * уроки, по которым уже есть Learn, повторно не создаются, а дата занятия
 * берётся из текущего расчёта плана.
 */
final readonly class SequentialLessonMaterializer
{
    public function __construct(
        private DomainScheduleCalculator $calculator,
        private CourseCatalogPortInterface $catalog,
        private LearnSchedulePortInterface $learns,
        private LearnDomainRepositoryInterface $domains,
        private PlaneScheduleUserRepositoryInterface $enrollments,
    ) {}

    /**
     * Довыдать ученику всё, что открыто по его текущему прогрессу.
     * Безопасно вызывать повторно и после любого события/планового крона.
     */
    public function materializeNext(
        PlaneSchedule $plan,
        UserId $studentId,
        DateTimeImmutable $now,
    ): void {
        if ($plan->isDeleted()) {
            return;
        }

        if (!$plan->object()->isCourse()) {
            throw new LogicException('Sequential materialization supports only courses');
        }

        $planId = $plan->id()
            ?? throw new LogicException('Saved plane schedule must have an id');

        // Ученик мог быть снят с плана — новые learns не выдаём.
        if ($this->enrollments->findActive($planId, $studentId) === null) {
            return;
        }

        $entries = $this->catalog->publishedLessonEntries($plan->object()->objectId);
        if ($entries === null || $entries === []) {
            return;
        }

        $existing = $this->learns->listForPlanUser(
            $planId,
            new LearnUserId($studentId->value),
        );

        $existingLessonIds = [];
        $completedLessonIds = [];

        foreach ($existing as $learn) {
            $lessonId = $learn->lessonId()->value;
            $completed = in_array(
                $learn->status(),
                [LearnStatus::Done, LearnStatus::Graded],
                true,
            );

            if ($completed) {
                $completedLessonIds[$lessonId] = true;
            }

            // Архивный незавершённый learn (например, после снятия ученика)
            // не считается выданным и не мешает выдать урок заново при
            // повторной записи. Завершённые учитываем всегда.
            if (!$learn->isArchived() || $completed) {
                $existingLessonIds[$lessonId] = true;
            }
        }

        $limit = $this->frontierIndex($entries, $completedLessonIds);
        if ($limit === null) {
            return;
        }

        $domain = $this->domains->findById($plan->learnDomainId())
            ?? throw new LogicException('Learn domain for plan not found');

        $schedule = $this->calculator->planForPlan($domain, $plan);

        $sessionStarts = [];
        foreach ($schedule->occurrences() as $occurrence) {
            $sessionStarts[$occurrence->lessonId] ??= $occurrence->interval->start;
        }

        $learnUserId = new LearnUserId($studentId->value);

        for ($index = 0; $index <= $limit; $index++) {
            /** @var CourseLessonEntry $entry */
            $entry = $entries[$index];

            if (isset($existingLessonIds[$entry->lessonId])) {
                continue;
            }

            if ($entry->isScheduled()) {
                $scheduledAt = $sessionStarts[$entry->lessonId] ?? null;
                if ($scheduledAt === null) {
                    throw new LogicException(
                        "No planned occurrence for session lesson {$entry->lessonId}"
                    );
                }

                $this->learns->schedule(
                    studentId: $learnUserId,
                    lessonId: new LearnLessonId($entry->lessonId),
                    learnDomainId: $plan->learnDomainId(),
                    planeScheduleId: $planId,
                    scheduledAt: $scheduledAt,
                    now: $now,
                );

                $existingLessonIds[$entry->lessonId] = true;

                continue;
            }

            $this->learns->assignUnscheduled(
                studentId: $learnUserId,
                lessonId: new LearnLessonId($entry->lessonId),
                learnDomainId: $plan->learnDomainId(),
                planeScheduleId: $planId,
                now: $now,
            );

            $existingLessonIds[$entry->lessonId] = true;
        }
    }

    /**
     * Индекс последнего урока, который уже можно выдать.
     *
     * Граница — следующее занятие после последнего пройденного занятия
     * (включительно) либо конец курса, если занятий больше нет.
     *
     * @param list<CourseLessonEntry> $entries
     * @param array<int, true> $completedLessonIds
     */
    private function frontierIndex(array $entries, array $completedLessonIds): ?int
    {
        $lastCompletedSession = -1;
        $hasSessions = false;

        foreach ($entries as $index => $entry) {
            if (!$entry->isScheduled()) {
                continue;
            }

            $hasSessions = true;

            if (isset($completedLessonIds[$entry->lessonId])) {
                $lastCompletedSession = $index;
            }
        }

        // Курс только из заданий: планировать расписание нечем, но если такой
        // план уже существует, открываем все задания.
        if (!$hasSessions) {
            return count($entries) - 1;
        }

        if ($lastCompletedSession === -1) {
            // Первая порция: задания до первого занятия + само занятие.
            foreach ($entries as $index => $entry) {
                if ($entry->isScheduled()) {
                    return $index;
                }
            }

            return count($entries) - 1;
        }

        // Следующее занятие после последнего пройденного — граница порции.
        for ($index = $lastCompletedSession + 1; $index < count($entries); $index++) {
            if ($entries[$index]->isScheduled()) {
                return $index;
            }
        }

        // Занятий больше нет — открываем оставшиеся задания.
        return count($entries) - 1;
    }
}
