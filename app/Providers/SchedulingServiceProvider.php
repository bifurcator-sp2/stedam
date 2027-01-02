<?php

declare(strict_types=1);

namespace App\Providers;

use App\Application\Learn\Ports\LearnStartPolicyInterface;
use App\Application\Scheduling\Ports\CourseCatalogPortInterface;
use App\Application\Scheduling\Ports\LearnProgressPortInterface;
use App\Application\Scheduling\Ports\LearnSchedulePortInterface;
use App\Application\Scheduling\Ports\LessonWeightPortInterface;
use App\Application\Scheduling\Ports\PlaneScheduleRepositoryInterface;
use App\Application\Scheduling\Ports\PlaneScheduleUserRepositoryInterface;
use App\Application\Scheduling\Ports\ScheduleNotificationPortInterface;
use App\Application\Scheduling\Ports\StudentEnrollmentNotifierInterface;
use App\Application\Scheduling\Ports\UserDirectoryPortInterface;
use App\Application\Scheduling\Queries\GetScheduleSandboxPreviewQuery;
use App\Application\Scheduling\Services\DomainScheduleCalculator;
use App\Application\Scheduling\Support\HolidayNameResolver;
use App\Domain\Learn\Events\LearnStatusChanged;
use App\Domain\Scheduling\Services\CoursePlanner;
use App\Domain\Scheduling\Services\SchedulePlanner;
use App\Domain\Scheduling\Services\WorkingCalendar;
use App\Infrastructure\Scheduling\Adapters\EloquentCourseCatalogAdapter;
use App\Infrastructure\Scheduling\Adapters\EloquentLearnProgressAdapter;
use App\Infrastructure\Scheduling\Adapters\EloquentLearnScheduleAdapter;
use App\Infrastructure\Scheduling\Adapters\EloquentLessonWeightAdapter;
use App\Infrastructure\Scheduling\Adapters\EloquentUserDirectoryAdapter;
use App\Infrastructure\Scheduling\Adapters\SequentialLearnStartPolicy;
use App\Infrastructure\Scheduling\Notifications\EloquentScheduleNotificationPort;
use App\Infrastructure\Scheduling\Notifications\EloquentStudentEnrollmentNotifier;
use App\Infrastructure\Scheduling\Persistence\EloquentPlaneScheduleRepository;
use App\Infrastructure\Scheduling\Persistence\EloquentPlaneScheduleUserRepository;
use App\Listeners\Scheduling\RecalculatePlanProgressOnLearnGraded;
use App\Listeners\Scheduling\ScheduleNextLessonOnLearnDone;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Биндинги контекста Scheduling (docs/scheduler.md §2.6, этап 2).
 */
final class SchedulingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(
            PlaneScheduleRepositoryInterface::class,
            EloquentPlaneScheduleRepository::class,
        );
        $this->app->bind(
            PlaneScheduleUserRepositoryInterface::class,
            EloquentPlaneScheduleUserRepository::class,
        );
        $this->app->bind(
            CourseCatalogPortInterface::class,
            EloquentCourseCatalogAdapter::class,
        );
        $this->app->bind(
            LearnSchedulePortInterface::class,
            EloquentLearnScheduleAdapter::class,
        );
        $this->app->bind(
            LearnProgressPortInterface::class,
            EloquentLearnProgressAdapter::class,
        );
        $this->app->bind(
            LessonWeightPortInterface::class,
            EloquentLessonWeightAdapter::class,
        );
        $this->app->bind(
            LearnStartPolicyInterface::class,
            SequentialLearnStartPolicy::class,
        );
        $this->app->bind(
            ScheduleNotificationPortInterface::class,
            EloquentScheduleNotificationPort::class,
        );
        $this->app->bind(
            StudentEnrollmentNotifierInterface::class,
            EloquentStudentEnrollmentNotifier::class,
        );
        $this->app->bind(
            UserDirectoryPortInterface::class,
            EloquentUserDirectoryAdapter::class,
        );

        $this->app->singleton(WorkingCalendar::class, function (): WorkingCalendar {
            /** @var array<string, mixed> $calendar */
            $calendar = (array) config('scheduling.calendar', []);

            return WorkingCalendar::fromConfigArray($calendar);
        });

        $this->app->bind(DomainScheduleCalculator::class, function ($app): DomainScheduleCalculator {
            return new DomainScheduleCalculator(
                $app->make(PlaneScheduleRepositoryInterface::class),
                $app->make(CourseCatalogPortInterface::class),
                $app->make(CoursePlanner::class),
                $app->make(LessonWeightPortInterface::class),
                (int) config('scheduling.horizon_days', 730),
            );
        });

        $this->app->bind(
            GetScheduleSandboxPreviewQuery::class,
            function ($app): GetScheduleSandboxPreviewQuery {
                return new GetScheduleSandboxPreviewQuery(
                    $app->make(PlaneScheduleRepositoryInterface::class),
                    $app->make(CourseCatalogPortInterface::class),
                    $app->make(DomainScheduleCalculator::class),
                    $app->make(CoursePlanner::class),
                    $app->make(SchedulePlanner::class),
                    (int) config('scheduling.horizon_days', 730),
                    366,
                    new HolidayNameResolver(
                        (array) config('scheduling.holiday_sets', []),
                    ),
                    $app->make(LessonWeightPortInterface::class),
                );
            },
        );
    }

    public function boot(): void
    {
        // Прогресс плана пересчитывается после оценки learn
        // (docs/scheduler.md §2.3.3, §2.3.6). Автопоиск слушателей
        // отключён (bootstrap/app.php), поэтому регистрируем явно.
        Event::listen(LearnStatusChanged::class, RecalculatePlanProgressOnLearnGraded::class);
        // Последовательная выдача: после прохождения занятия — следующий
        // блок learns (задания + следующее занятие).
        Event::listen(LearnStatusChanged::class, ScheduleNextLessonOnLearnDone::class);
    }
}
