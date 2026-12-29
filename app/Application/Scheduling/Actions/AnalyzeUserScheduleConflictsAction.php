<?php

declare(strict_types=1);

namespace App\Application\Scheduling\Actions;

use App\Application\Course\Ports\LessonReaderInterface;
use App\Application\LearningDomains\Actions\EnsurePersonalDomainAction;
use App\Application\LearningDomains\Ports\LearnDomainRepositoryInterface;
use App\Application\Scheduling\DTOs\ScheduleConflictReport;
use App\Application\Scheduling\Ports\CourseCatalogPortInterface;
use App\Application\Scheduling\Ports\PlaneScheduleRepositoryInterface;
use App\Application\Scheduling\Services\ScheduleNotifier;
use App\Application\Shared\Clock;
use App\Domain\Course\ValueObjects\LessonId as CourseLessonId;
use App\Domain\LearningDomains\Entities\LearnDomain;
use App\Domain\LearningDomains\ValueObjects\LearnDomainId;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Domain\Scheduling\ValueObjects\PlaneScheduleId;
use App\Domain\Scheduling\ValueObjects\ScheduleConflict;
use App\Domain\Scheduling\ValueObjects\ScheduleOccurrence;
use Carbon\CarbonImmutable;
use DateTimeZone;

/**
 * Расчет пересечений расписания конкретного пользователя и запекание
 * детализации в personal-домен (docs/scheduler.md §2.5.5).
 *
 * Доступен любому аутентифицированному пользователю для себя. Детализация
 * содержит только домен, курс, урок и интервалы — без служебных данных.
 */
final readonly class AnalyzeUserScheduleConflictsAction
{
    public function __construct(
        private DetectScheduleConflictsAction $detect,
        private PlaneScheduleRepositoryInterface $plans,
        private LearnDomainRepositoryInterface $domains,
        private CourseCatalogPortInterface $catalog,
        private LessonReaderInterface $lessons,
        private EnsurePersonalDomainAction $ensurePersonal,
        private ScheduleNotifier $notifier,
        private ?Clock $clock = null,
    ) {}

    /**
     * @param bool $notifyIfUnchanged уведомлять, даже если конфликты не
     *        изменились с прошлого сохранения. Сканер изменений передаёт
     *        false, чтобы не дублировать уже отправленные уведомления.
     */
    public function execute(
        UserId $userId,
        bool $notifyIfUnchanged = true,
    ): ScheduleConflictReport {
        $conflicts = $this->detect->forUser($userId);
        $details = $this->detail($conflicts);

        $personal = $this->ensurePersonal->execute($userId);
        $previous = $personal->conflicts();
        $changed = $this->signature($previous ?? []) !== $this->signature($details);

        $this->domains->saveConflicts($personal->withConflicts($details));

        if ($details !== [] && ($notifyIfUnchanged || $changed)) {
            $this->notifier->notifyConflictReport($userId->value, $details);
        }

        $message = $details === []
            ? __('scheduler.conflicts.none')
            : __('scheduler.conflicts.found', ['count' => count($details)]);

        return new ScheduleConflictReport(
            hasConflicts: $details !== [],
            message: $message,
            report: $this->report($details, $personal),
            conflicts: $details,
        );
    }

    /**
     * @param list<ScheduleConflict> $conflicts
     * @return list<array<string, mixed>>
     */
    private function detail(array $conflicts): array
    {
        if ($conflicts === []) {
            return [];
        }

        $planIds = [];
        $domainIds = [];
        $lessonIds = [];

        foreach ($conflicts as $conflict) {
            foreach ([$conflict->first, $conflict->second] as $occurrence) {
                $planIds[$occurrence->planeScheduleId] = true;
                $domainIds[$occurrence->learnDomainId] = true;
                $lessonIds[$occurrence->lessonId] = true;
            }
        }

        /** @var array<int, \App\Domain\Scheduling\Entities\PlaneSchedule> $plans */
        $plans = [];
        $courseIds = [];

        foreach (array_keys($planIds) as $planId) {
            $plan = $this->plans->findById(new PlaneScheduleId((int) $planId));
            if ($plan === null) {
                continue;
            }

            $plans[(int) $planId] = $plan;
            $courseIds[$plan->object()->objectId] = true;
        }

        /** @var array<int, string|null> $domainTitles */
        $domainTitles = [];
        foreach (array_keys($domainIds) as $domainId) {
            $domain = $this->domains->findById(new LearnDomainId((int) $domainId));
            $domainTitles[(int) $domainId] = $domain?->title()->value;
        }

        /** @var array<int, string|null> $courseTitles */
        $courseTitles = [];
        foreach (array_keys($courseIds) as $courseId) {
            $courseTitles[(int) $courseId] = $this->catalog
                ->course((int) $courseId)
                ?->title()
                ->value;
        }

        $summaries = $this->lessons->summariesOf(array_map(
            static fn (int $lessonId): CourseLessonId => new CourseLessonId($lessonId),
            array_map('intval', array_keys($lessonIds)),
        ));

        /** @var array<int, string|null> $lessonTitles */
        $lessonTitles = [];
        foreach ($summaries as $lessonId => $summary) {
            $lessonTitles[(int) $lessonId] = $summary['title'] ?? null;
        }

        $result = [];

        foreach ($conflicts as $conflict) {
            $result[] = [
                'first' => $this->occurrenceDetail(
                    $conflict->first,
                    $plans,
                    $domainTitles,
                    $courseTitles,
                    $lessonTitles,
                ),
                'second' => $this->occurrenceDetail(
                    $conflict->second,
                    $plans,
                    $domainTitles,
                    $courseTitles,
                    $lessonTitles,
                ),
                'overlap' => [
                    'start' => $conflict->overlap->start->format(DATE_ATOM),
                    'end' => $conflict->overlap->end->format(DATE_ATOM),
                ],
            ];
        }

        return $result;
    }

    /**
     * @param array<int, \App\Domain\Scheduling\Entities\PlaneSchedule> $plans
     * @param array<int, string|null> $domainTitles
     * @param array<int, string|null> $courseTitles
     * @param array<int, string|null> $lessonTitles
     * @return array<string, mixed>
     */
    private function occurrenceDetail(
        ScheduleOccurrence $occurrence,
        array $plans,
        array $domainTitles,
        array $courseTitles,
        array $lessonTitles,
    ): array {
        $plan = $plans[$occurrence->planeScheduleId] ?? null;
        $courseId = $plan?->object()->objectId;

        return [
            'domain' => [
                'id' => $occurrence->learnDomainId,
                'title' => $domainTitles[$occurrence->learnDomainId] ?? null,
            ],
            'course' => [
                'id' => $courseId,
                'title' => $courseId !== null
                    ? ($courseTitles[$courseId] ?? null)
                    : null,
            ],
            'lesson' => [
                'id' => $occurrence->lessonId,
                'title' => $lessonTitles[$occurrence->lessonId] ?? null,
            ],
            'start' => $occurrence->interval->start->format(DATE_ATOM),
            'end' => $occurrence->interval->end->format(DATE_ATOM),
        ];
    }

    /**
     * @param list<array<string, mixed>> $details
     */
    private function report(array $details, LearnDomain $personal): string
    {
        if ($details === []) {
            return '';
        }

        $locale = app()->getLocale();
        $timezone = $personal->timezone()->toDateTimeZone();
        $lines = [];

        foreach ($details as $detail) {
            $first = $detail['first'];
            $second = $detail['second'];
            $overlap = $detail['overlap'];

            $lines[] = __('scheduler.conflicts.line', [
                'course' => $this->label($first['course'], 'course_fallback'),
                'lesson' => $this->label($first['lesson'], 'lesson_fallback'),
                'domain' => $this->label($first['domain'], 'domain_fallback'),
                'first_start' => $this->moment($first['start'], $timezone, $locale),
                'first_end' => $this->moment($first['end'], $timezone, $locale),

                'course2' => $this->label($second['course'], 'course_fallback'),
                'lesson2' => $this->label($second['lesson'], 'lesson_fallback'),
                'domain2' => $this->label($second['domain'], 'domain_fallback'),
                'second_start' => $this->moment($second['start'], $timezone, $locale),
                'second_end' => $this->moment($second['end'], $timezone, $locale),

                'overlap_start' => $this->moment($overlap['start'], $timezone, $locale),
                'overlap_end' => $this->moment($overlap['end'], $timezone, $locale),
            ]);
        }

        return implode("\n", $lines);
    }

    /**
     * @param array{id: int|null, title: string|null} $entity
     */
    private function label(array $entity, string $fallbackKey): string
    {
        $title = $entity['title'];

        if ($title !== null && $title !== '') {
            return $title;
        }

        return $entity['id'] !== null
            ? __('scheduler.conflicts.' . $fallbackKey, ['id' => $entity['id']])
            : '';
    }

    private function moment(string $iso, DateTimeZone $timezone, string $locale): string
    {
        return CarbonImmutable::parse($iso)
            ->setTimezone($timezone)
            ->locale($locale)
            ->translatedFormat('j F Y, H:i');
    }

    /**
     * Не зависит от порядка ключей (JSONB) и порядка конфликтов.
     *
     * @param list<array<string, mixed>> $details
     */
    private function signature(array $details): string
    {
        $rows = [];

        foreach ($details as $detail) {
            $first = $detail['first'] ?? [];
            $second = $detail['second'] ?? [];
            $overlap = $detail['overlap'] ?? [];

            $rows[] = implode('|', [
                $first['domain']['id'] ?? '',
                $first['course']['id'] ?? '',
                $first['lesson']['id'] ?? '',
                $first['start'] ?? '',
                $first['end'] ?? '',
                $second['domain']['id'] ?? '',
                $second['course']['id'] ?? '',
                $second['lesson']['id'] ?? '',
                $second['start'] ?? '',
                $second['end'] ?? '',
                $overlap['start'] ?? '',
                $overlap['end'] ?? '',
            ]);
        }

        sort($rows);

        return implode("\n", $rows);
    }
}
