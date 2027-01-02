<?php

// app/Providers/AppServiceProvider.php

namespace App\Providers;

use App\Application\Community\Ports\RelationsQueryInterface;
use App\Application\Learn\Context\ContextResolverInterface;
use App\Application\Learn\Ports\ActualLessonGradeQueryInterface;
use App\Application\Learn\Ports\ActualLessonScopeBuilderInterface;
use App\Application\Learn\Ports\LearnAnswersWriterInterface;
use App\Application\Learn\Ports\LearnCommentWriterInterface;
use App\Application\Learn\Ports\LearnQuestionsBuilderInterface;
use App\Application\Learn\Ports\LearnRepositoryInterface;
use App\Application\Learn\Ports\LearnTeacherRelationInterface;
use App\Application\Learn\Ports\LessonRepositoryInterface;
use App\Application\Learn\Ports\LessonSnapshotAssemblerInterface;
use App\Application\Learn\Ports\ProcedureResolverPathInterface;
use App\Application\Learn\Ports\SnapshotReaderInterface;
use App\Application\Learn\Ports\SnapshotResolverInterface;
use App\Application\Learn\Ports\StatusLoggerInterface;
use App\Application\Learn\Ports\StudentLearnRecordsQueryInterface;
use App\Application\Learn\Ports\TeacherStudentsQueryInterface;
use App\Application\LessonBlocks\Ports\LessonBlockRepositoryInterface;
use App\Application\Lessons\Ports\LessonsQueryInterface;
use App\Application\Lessons\Ports\LessonTypeQueryInterface;
use App\Application\Notifications\Ports\NotificationsQueryInterface;
use App\Application\Notifications\Ports\NotificationsWriteInterface;
use App\Application\Shared\Clock;
use App\Application\Shared\TransactionManagerInterface;
use App\Application\Tasks\Ports\TaskRepositoryInterface;
use App\Application\TasksProc\Ports\ProcTaskRepositoryInterface;
use App\Application\Users\Ports\UsersQueryInterface;
use App\Domain\Learn\Events\LearnDone;
use App\Domain\Learn\Events\LearnGraded;
use App\Domain\Learn\Events\LearnStatusChanged;
use App\Infrastructure\Community\Persistence\EloquentRelationsQuery;
use App\Infrastructure\Learn\DbStatusLogger;
use App\Infrastructure\Learn\EloquentLearnQuestionsBuilder;
use App\Infrastructure\Learn\EloquentLessonSnapshotAssembler;
use App\Infrastructure\Learn\EloquentProcedureResolverPath;
use App\Infrastructure\Learn\FileStorageSnapshotReader;
use App\Infrastructure\Learn\HashSnapshotResolver;
use App\Infrastructure\Learn\S3SnapshotReader;
use App\Infrastructure\Learn\S3SnapshotResolver;
use App\Infrastructure\Notifications\EloquentNotificationsWrite;
use App\Infrastructure\Notifications\RequestedActionNotificationsQuery;
use App\Infrastructure\Persistence\Context\EloquentContextResolver;
use App\Infrastructure\Persistence\Queries\EloquentActualLessonGradeQuery;
use App\Infrastructure\Persistence\Queries\EloquentActualLessonScopeBuilder;
use App\Infrastructure\Persistence\Queries\EloquentLearnTeacherRelation;
use App\Infrastructure\Persistence\Queries\EloquentLessonsQuery;
use App\Infrastructure\Persistence\Queries\EloquentLessonTypeQuery;
use App\Infrastructure\Persistence\Queries\EloquentNotificationsQuery;
use App\Infrastructure\Persistence\Queries\EloquentStudentLearnRecordsQuery;
use App\Infrastructure\Persistence\Queries\EloquentTeacherStudentsQuery;
use App\Infrastructure\Persistence\Queries\EloquentUsersQuery;
use App\Infrastructure\Persistence\Repositories\EloquentLearnAnswersWriter;
use App\Infrastructure\Persistence\Repositories\EloquentLearnCommentWriter;
use App\Infrastructure\Persistence\Repositories\EloquentLearnRepository;
use App\Infrastructure\Persistence\Repositories\EloquentLessonAggregateRepository;
use App\Infrastructure\Persistence\Repositories\EloquentLessonBlockRepository;
use App\Infrastructure\Persistence\Repositories\EloquentLessonRepository;
use App\Infrastructure\Persistence\Repositories\EloquentProcTaskRepository;
use App\Infrastructure\Persistence\Repositories\EloquentTaskRepository;
use App\Infrastructure\Shared\EloquentTransactionManager;
use App\Infrastructure\Shared\SystemClock;
use App\Listeners\Course\SendCourseDoneNotification;
use App\Listeners\Learn\SendStudentDoneLearnNotification;
use App\Listeners\Learn\SendStudentGradedLearnNotification;
use App\Support\Testing\EnsureTestingDatabase;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Биндинги FileUrlResolver и FileStorage регистрирует
        // Bifurcator\FileSets\FileSetsServiceProvider (пакет).

        // Контекст просмотра прохождений (роли + граф владения).
        $this->app->bind(
            ContextResolverInterface::class,
            EloquentContextResolver::class,
        );

        // Время.
        $this->app->bind(
            Clock::class,
            SystemClock::class,
        );

        // Границы транзакций для Application-слоя.
        $this->app->bind(
            TransactionManagerInterface::class,
            EloquentTransactionManager::class,
        );

        // Порты контекста Learn → инфраструктурные реализации.
        $this->app->bind(
            LearnRepositoryInterface::class,
            EloquentLearnRepository::class,
        );
        $this->app->bind(
            LessonRepositoryInterface::class,
            EloquentLessonRepository::class,
        );
        // Запись сырых ответов (штрихи) в learns.answers.
        $this->app->bind(
            LearnAnswersWriterInterface::class,
            EloquentLearnAnswersWriter::class,
        );
        // Запись штрихов-комментариев преподавателя в learns.grader_comment.
        $this->app->bind(
            LearnCommentWriterInterface::class,
            EloquentLearnCommentWriter::class,
        );

        // ===== Домен «уроки и задания» (DDD-слои) =====
        //
        // Эти четыре порта — write-side для контекстов Lessons / LessonBlocks /
        // Tasks / TasksProc. Их реализации скрывают физическую схему:
        //   - таблица lesson_blocks играет две роли (own-блок / глобальное задание);
        //   - позиция задания в уроке — в pivot lesson_lesson_block_as_test;
        //   - таксономии задания — в pivot lesson_block_taxonomy;
        //   - порядок блоков требует двухфазного SAFE_OFFSET-сдвига (PostgreSQL UNIQUE).
        //
        // Learn-порт LessonRepositoryInterface (выше) — отдельный, read-only:
        // он отвечает только за isPublished(). Не путать.
        $this->app->bind(
            \App\Application\Lessons\Ports\LessonRepositoryInterface::class,
            EloquentLessonAggregateRepository::class,
        );
        // Read-side: списки/каталог + PostgreSQL-full-text по урокам.
        $this->app->bind(
            LessonsQueryInterface::class,
            EloquentLessonsQuery::class,
        );
        // Read-side справочника типов урока (для select'а `type`).
        $this->app->bind(
            LessonTypeQueryInterface::class,
            EloquentLessonTypeQuery::class,
        );
        // Read-side контекста Users: постраничный список с поиском и ролями.
        $this->app->bind(
            UsersQueryInterface::class,
            EloquentUsersQuery::class,
        );
        // Read-side контекста Community: агрегаты по графу user_relations.
        $this->app->bind(
            RelationsQueryInterface::class,
            EloquentRelationsQuery::class,
        );
        // Read-side: стандартные (database) уведомления получателя.
        // Через декоратор, который подмешивает в `data` RequestedAction
        // актуальные status/decision/recipient_role; базовое чтение
        // `notifications` — EloquentNotificationsQuery.
        $this->app->bind(
            NotificationsQueryInterface::class,
            fn ($app) => new RequestedActionNotificationsQuery(
                $app->make(EloquentNotificationsQuery::class),
            ),
        );
        // Write-side: отметка о прочтении стандартных (database) уведомлений.
        $this->app->bind(
            NotificationsWriteInterface::class,
            EloquentNotificationsWrite::class,
        );
        // Read-side: срез «актуальных уроков» (learns пользователя) по уроку.
        $this->app->bind(
            ActualLessonScopeBuilderInterface::class,
            EloquentActualLessonScopeBuilder::class,
        );
        // Read-side: прямая связь «учитель → ученик» по графу user_relations.
        $this->app->bind(
            LearnTeacherRelationInterface::class,
            EloquentLearnTeacherRelation::class,
        );
        // Read-side: последняя оценка по уроку для пользователя (срез grades).
        $this->app->bind(
            ActualLessonGradeQueryInterface::class,
            EloquentActualLessonGradeQuery::class,
        );
        // Read-side: записи learns для лент занятий ученика
        // (incoming/outdated/grades/now).
        $this->app->bind(
            StudentLearnRecordsQueryInterface::class,
            EloquentStudentLearnRecordsQuery::class,
        );
        $this->app->bind(
            LessonBlockRepositoryInterface::class,
            EloquentLessonBlockRepository::class,
        );
        $this->app->bind(
            TaskRepositoryInterface::class,
            EloquentTaskRepository::class,
        );
        $this->app->bind(
            ProcTaskRepositoryInterface::class,
            EloquentProcTaskRepository::class,
        );

        // Структура урока для снапшота и поиск resolver-пути генератора.
        $this->app->bind(
            ProcedureResolverPathInterface::class,
            EloquentProcedureResolverPath::class,
        );
        $this->app->bind(
            LessonSnapshotAssemblerInterface::class,
            EloquentLessonSnapshotAssembler::class,
        );

        // Генерация уникальных задач прохождения (сид по userId+learnId).
        $this->app->bind(
            LearnQuestionsBuilderInterface::class,
            EloquentLearnQuestionsBuilder::class,
        );
        $this->app->bind(
            SnapshotResolverInterface::class,
            function ($app) {
                if (config('learn.snapshot.driver', 's3') === 'hash') {
                    return new HashSnapshotResolver(
                        assembler: $app->make(LessonSnapshotAssemblerInterface::class),
                        cache: $app->make(Repository::class),
                        prefix: (string) config('learn.snapshot.prefix', 'learns/snapshots'),
                    );
                }

                return new S3SnapshotResolver(
                    assembler: $app->make(LessonSnapshotAssemblerInterface::class),
                    cache: $app->make(Repository::class),
                    filesystems: $app->make(Factory::class),
                    disk: (string) config('learn.snapshot.disk', 's3_private'),
                    prefix: (string) config('learn.snapshot.prefix', 'learns/snapshots'),
                    cacheTtl: (int) config('learn.snapshot.cache_ttl', 3600),
                    lockTtl: (int) config('learn.snapshot.lock_ttl', 10),
                    lockWait: (int) config('learn.snapshot.lock_wait', 5),
                );
            },
        );

        // Чтение зафиксированного снапшота по хэшу (для отдачи в HTTP).
        $this->app->bind(
            SnapshotReaderInterface::class,
            function ($app) {
                $disk = (string) config('learn.snapshot.disk', 's3_private');
                $prefix = (string) config('learn.snapshot.prefix', 'learns/snapshots');

                // S3-режим: приватный диск + fallback на store-диск FileSets.
                // Hash-режим — без S3: снапшоты лежат на store-диске.
                return config('learn.snapshot.driver', 's3') === 's3'
                    ? new S3SnapshotReader(
                        filesystems: $app->make(Factory::class),
                        disk: $disk,
                        prefix: $prefix,
                    )
                    : new FileStorageSnapshotReader(prefix: $prefix);
            },
        );

        // История статусов: синхронная запись в learn_statuses.
        $this->app->bind(
            StatusLoggerInterface::class,
            DbStatusLogger::class,
        );

        // Список учеников учителя с агрегатами.
        $this->app->bind(
            TeacherStudentsQueryInterface::class,
            EloquentTeacherStudentsQuery::class,
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Гейт `artisan test --env=...` / `pest --env=...`: рабочая база
        // защищена от RefreshDatabase. Регистрация через withEvents(discover)
        // не работает (автопоиск смотрит в app/Listeners), а withEvents()
        // в этом релизе принимает только $discover — поэтому Event::listen.
        Event::listen(
            CommandStarting::class,
            [EnsureTestingDatabase::class, 'listen'],
        );

        ResetPassword::createUrlUsing(function (object $notifiable, string $token) {
            return config('app.frontend_url')."/password-reset/$token?email={$notifiable->getEmailForPasswordReset()}";
        });

        // Уведомление учителю в database, когда ученик отправил прохождение
        // на проверку. Браузерный push к нему добавляет WebPushServiceProvider
        // (слушатель NotificationSent).
        Event::listen(LearnDone::class, SendStudentDoneLearnNotification::class);

        // Уведомление ученику CourseDone, когда он завершил последний урок
        // курса (все уроки курса в done/graded): database + mail + push.
        // Оба события приходят на один переход в done — слушатель сам
        // гарантирует однократную обработку перехода.
        Event::listen(LearnStatusChanged::class, SendCourseDoneNotification::class);
        Event::listen(LearnDone::class, SendCourseDoneNotification::class);

        // Уведомление ученику об итоговой отметке (database + авто-push).
        Event::listen(LearnGraded::class, SendStudentGradedLearnNotification::class);

        RateLimiter::for('files-upload', function (Request $request) {
            return Limit::perMinute(30)
                ->by(optional($request->user())->id ?: $request->ip());
        });

        // 1. Лимит для отправки писем (строгий)
        RateLimiter::for('verification-email', function (Request $request) {
            return Limit::perMinute(3) // Не более 3 писем в минуту
                ->by($request->user()?->id ?: $request->ip())
                ->response(function (Request $request, array $headers) {
                    return response()->json([
                        'message' => 'Слишком много запросов на отправку письма. Подождите минуту.',
                        'code' => 'too_many_emails',
                    ], 429, $headers);
                });
        });

        // 2. Лимит для проверки статуса (мягкий, чтобы не сломать Sanctum)
        RateLimiter::for('user-check', function (Request $request) {
            return Limit::perMinute(60) // 60 раз в минуту (1 раз в секунду)
                ->by($request->user()?->id ?: $request->ip())
                ->response(function (Request $request, array $headers) {
                    return response()->json([
                        'message' => 'Слишком много проверок. Подождите немного.',
                        'code' => 'too_many_checks',
                    ], 429, $headers);
                });
        });

        // 3. Вход по одноразовому коду из письма. 6-значный код нельзя
        // перебирать: ограничиваем и пару IP+email, и email целиком
        // (на случай распределённого перебора с разных IP).
        RateLimiter::for('login-code', function (Request $request) {
            $email = Str::lower((string) $request->input('email'));

            return [
                Limit::perMinute(10)->by('ip:'.$request->ip().'|'.$email),
                Limit::perMinute(30)->by('email:'.$email),
            ];
        });
    }
}
