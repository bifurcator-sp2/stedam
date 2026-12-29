<?php

declare(strict_types=1);

namespace App\Listeners\Course;

use App\Domain\Learn\Enums\LearnStatus;
use App\Domain\Learn\Events\LearnDone;
use App\Domain\Learn\Events\LearnStatusChanged;
use App\Domain\LearningDomains\Enums\DomainType;
use App\Models\Course as CourseModel;
use App\Models\Learn as LearnModel;
use App\Models\LearnDomain as LearnDomainModel;
use App\Models\PlaneSchedule as PlaneScheduleModel;
use App\Models\User;
use App\Notifications\Courses\CourseDoneNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Уведомление ученику о прохождении курса (CourseDone).
 *
 * Срабатывает на LearnStatusChanged(done) и LearnDone — переход прохождения
 * в done. Если этот урок оказался последним непройденным уроком курса (все
 * уроки курса имеют прохождение в статусе done/graded), ученику уходит
 * CourseDoneNotification по всем доступным каналам: database, mail и
 * браузерный push с типом CourseDone.
 *
 * Курс и домен берутся из контекста прохождения: план (plane_schedules,
 * object = course) и learn_domain. Для legacy-прохождений без плана курс
 * ищется по составу (course_theme_lessons), содержащему урок, а домен —
 * по learns.learn_domain_id (либо personal-домен ученика).
 */
final class SendCourseDoneNotification implements ShouldQueue
{
    public int $tries = 3;

    public int $backoff = 10;

    public function handle(LearnDone|LearnStatusChanged $event): void
    {
        if ($event instanceof LearnStatusChanged && $event->status !== LearnStatus::Done) {
            return;
        }

        // Оба события (статус и действие done) приходят на один переход
        // learn → done. Обрабатываем переход ровно один раз на learn.
        $guardKey = 'course-done-notification:'.$event->learnId->value;

        if (! Cache::add($guardKey, true, 3600)) {
            return;
        }

        try {
            $this->notify((int) $event->learnId->value);
        } catch (\Throwable $e) {
            // Даём очереди повторить обработку — иначе уведомление потеряется.
            Cache::forget($guardKey);

            throw $e;
        }
    }

    private function notify(int $learnId): void
    {
        $learn = LearnModel::query()->find($learnId);

        if ($learn === null) {
            return;
        }

        $student = User::query()->find((int) $learn->user_id);

        if ($student === null) {
            return;
        }

        foreach ($this->targetsFor($learn) as $target) {
            $course = CourseModel::query()->find($target['course_id']);

            if ($course === null) {
                continue;
            }

            if (! $this->isCourseDone((int) $learn->user_id, (int) $course->id)) {
                continue;
            }

            $domain = $this->resolveDomain((int) $learn->user_id, $target['domain_id']);

            $student->notify(CourseDoneNotification::forTokens(
                course: [
                    'id' => (int) $course->id,
                    'title' => (string) $course->title,
                ],
                domain: $domain?->token() ?? [
                    'id' => null,
                    'title' => '',
                ],
            ));
        }
    }

    /**
     * Курсы (и домены), к которым относится прохождение.
     *
     * @return list<array{course_id: int, domain_id: int|null}>
     */
    private function targetsFor(LearnModel $learn): array
    {
        if ($learn->plane_schedule_id !== null) {
            $plan = PlaneScheduleModel::query()
                ->withTrashed()
                ->find($learn->plane_schedule_id);

            if ($plan !== null && $plan->object === 'course') {
                return [[
                    'course_id' => (int) $plan->object_id,
                    'domain_id' => (int) ($plan->learn_domain_id ?? $learn->learn_domain_id),
                ]];
            }
        }

        // Legacy/standalone-прохождение: курс определяем по составу.
        $courseIds = DB::table('course_theme_lessons as ctl')
            ->join('course_themes as ct', 'ct.id', '=', 'ctl.theme_id')
            ->join('courses as c', 'c.id', '=', 'ct.course_id')
            ->where('ctl.lesson_id', $learn->lesson_id)
            ->whereNull('c.deleted_at')
            ->distinct()
            ->pluck('c.id');

        $targets = [];

        foreach ($courseIds as $courseId) {
            $targets[] = [
                'course_id' => (int) $courseId,
                'domain_id' => $learn->learn_domain_id !== null
                    ? (int) $learn->learn_domain_id
                    : null,
            ];
        }

        return $targets;
    }

    /**
     * Все уроки курса имеют прохождение в done/graded у ученика.
     */
    private function isCourseDone(int $studentId, int $courseId): bool
    {
        $lessonIds = DB::table('course_theme_lessons as ctl')
            ->join('course_themes as ct', 'ct.id', '=', 'ctl.theme_id')
            ->where('ct.course_id', $courseId)
            ->pluck('ctl.lesson_id')
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        if ($lessonIds === []) {
            return false;
        }

        $doneLessonIds = LearnModel::query()
            ->where('user_id', $studentId)
            ->whereIn('lesson_id', $lessonIds)
            ->whereIn('status', [
                LearnStatus::Done->value,
                LearnStatus::Graded->value,
            ])
            ->distinct()
            ->pluck('lesson_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        return array_diff($lessonIds, $doneLessonIds) === [];
    }

    private function resolveDomain(int $studentId, ?int $domainId): ?LearnDomainModel
    {
        if ($domainId !== null) {
            return LearnDomainModel::query()->find($domainId);
        }

        return LearnDomainModel::query()
            ->where('user_id', $studentId)
            ->where('type', DomainType::Personal->value)
            ->first();
    }
}
