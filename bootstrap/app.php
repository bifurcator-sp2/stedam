<?php

use App\Application\Course\Exceptions\CourseAccessDenied;
use App\Application\Course\Exceptions\CourseNotFound;
use App\Application\Learn\Exceptions\LearnAccessDenied;
use App\Application\Learn\Exceptions\LessonNotFound;
use App\Application\Learn\Exceptions\SnapshotUnavailable;
use App\Domain\Course\Exceptions\CourseAlreadyAssigned;
use App\Domain\Course\Exceptions\CourseIsPublishedEdit;
use App\Domain\Course\Exceptions\CourseLessonAlreadyInCourse;
use App\Domain\Course\Exceptions\CourseLessonNotInTheme;
use App\Domain\Course\Exceptions\CourseLocaleChangeDenied;
use App\Domain\Course\Exceptions\CourseTaxonomyChangeDenied;
use App\Domain\CourseImport\Exceptions\CourseImportExpired;
use App\Domain\CourseImport\Exceptions\CourseImportNotFound;
use App\Domain\CourseImport\Exceptions\InvalidCourseImportTransition;
use App\Domain\Course\Exceptions\CourseThemeNotFound;
use App\Domain\Course\Exceptions\InvalidCompletion;
use App\Domain\Course\Exceptions\InvalidCourseGrade;
use App\Domain\Course\Exceptions\InvalidCourseOrder;
use App\Domain\Course\Exceptions\InvalidCourseTitle;
use App\Domain\Course\Exceptions\InvalidLocale;
use App\Domain\Course\Exceptions\InvalidNextLessonThreshold;
use App\Domain\Learn\Exceptions\InvalidStatusTransition;
use App\Domain\Learn\Exceptions\LearnAlreadyGraded;
use App\Domain\Learn\Exceptions\LearnNotFound;
use App\Domain\LearningDomains\Exceptions\DomainAccessDenied;
use App\Domain\LearningDomains\Exceptions\DomainHasPlaneSchedules;
use App\Domain\LearningDomains\Exceptions\DomainTypeUnavailable;
use App\Domain\LearningDomains\Exceptions\DuplicateDomain;
use App\Domain\LearningDomains\Exceptions\InvalidDomainDescription;
use App\Domain\LearningDomains\Exceptions\InvalidDomainTitle;
use App\Domain\LearningDomains\Exceptions\InvalidId;
use App\Domain\LearningDomains\Exceptions\InvalidTimezone;
use App\Domain\LearningDomains\Exceptions\LearnDomainNotFound;
use App\Domain\LearningDomains\Exceptions\PersonalDomainNotEditable;
use App\Domain\Scheduling\Exceptions\InvalidPlan;
use App\Domain\Scheduling\Exceptions\InvalidScheduleConstraint;
use App\Domain\Scheduling\Exceptions\InvalidScheduleId;
use App\Domain\Scheduling\Exceptions\PlaneScheduleNotFound;
use App\Domain\Scheduling\Exceptions\PlaneScheduleUserNotFound;
use App\Domain\Scheduling\Exceptions\ScheduleAccessDenied;
use App\Domain\Scheduling\Exceptions\ScheduleRuleNotFound;
use App\Domain\Scheduling\Exceptions\ScheduleSlotNotFound;
use App\Application\Scheduling\Exceptions\LessonNotAvailable;
use App\Domain\RequestedActions\Exceptions\AlreadyVotedException;
use App\Domain\RequestedActions\Exceptions\AlreadyStudentOfTeacherException;
use App\Domain\RequestedActions\Exceptions\AlreadyTeacherOfStudentException;
use App\Domain\RequestedActions\Exceptions\ConcurrentModificationException;
use App\Domain\RequestedActions\Exceptions\NotAConsumerException;
use App\Domain\RequestedActions\Exceptions\RequestedActionAlreadyClosedException;
use App\Domain\RequestedActions\Exceptions\RequestedActionAlreadyExistsException;
use App\Domain\RequestedActions\Exceptions\RequestedActionDomainException;
use App\Domain\RequestedActions\Exceptions\RequestedActionNotFoundException;
use App\Domain\Shared\Exceptions\RedirectConflict;
use App\Http\Middleware\EnsureEmailIsVerified;
use App\Http\Middleware\ImpersonateFromHeader;
use App\Http\Middleware\SetLocale;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    // Слушатели событий регистрируются явно через Event::listen в
    // сервис-провайдерах (AppServiceProvider, CourseServiceProvider,
    // RequestedActionServiceProvider, WebPushServiceProvider). Автопоиск
    // Laravel дополнительно регистрирует каждый listener из app/Listeners
    // как `Class@handle`, из-за чего каждый слушатель выполнялся ДВАЖДЫ
    // (дубли уведомлений RequestedActions, двойной браузерный push,
    // повторные пересчёты курсов). Отключаем автопоиск, оставляя ручную
    // регистрацию единственным источником истины.
    ->withEvents(discover: false)
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->api(prepend: [
            // ВАЖНО: ImpersonateFromHeader идёт ПЕРВЫМ — до SetLocale и до
            // throttle. Он подменяет пользователя запроса на target, чтобы
            // rate-limit'ы (user-check, files-upload) и все контроллеры
            // считали лимиты/данные от лица target, а не админа.
            // Подробно см. app/Http/Middleware/ImpersonateFromHeader.php.
            ImpersonateFromHeader::class,
            SetLocale::class,
            EnsureFrontendRequestsAreStateful::class,
        ]);

        $middleware->alias([
            'verified' => EnsureEmailIsVerified::class,
        ]);

        // Прод работает за reverse proxy (Caddy / nginx / Cloudflare) и
        // приходит по HTTPS. Без доверия X-Forwarded-* Laravel считает
        // запрос http (ссылки, cookie, редиректы) и видит IP прокси вместо
        // клиента, из-за чего ломаются rate-limit'ы. Включается только
        // явно — локальная разработка не меняется.
        if ($proxies = env('TRUSTED_PROXIES')) {
            $middleware->trustProxies(at: $proxies);
        }
    })
    // Не даём `artisan test` / pest прогоняться по рабочей базе: RefreshDatabase
    // сотрёт её (так 26–27.11.2026 потерялись данные laravel). Регистрация
    // через withEvents(discover: [...]) не срабатывает — автопоиск смотрит
    // в app/Listeners, поэтому слушатель CommandStarting подключается явно
    // в AppServiceProvider::boot().
    ->withExceptions(function (Exceptions $exceptions): void {
        // Универсальный конфликт с указанием, куда уйти клиенту:
        // 409 + заголовок X-Redirect-To. Путь читает фронт и передаёт
        // своему роутеру.
        $exceptions->render(function (RedirectConflict $e) {
            return response('', 409)->header('X-Redirect-To', $e->to);
        });

        // RedirectConflict — штатный сценарий бизнес-логики, а не ошибка:
        // в логи не пишем (иначе каждый 409 засоряет error-лог).
        $exceptions->dontReport([
            RedirectConflict::class,
        ]);

        // Импорт курсов: контракт ошибок — docs/courses-extarctor.md.
        $exceptions->render(function (CourseImportNotFound $e) {
            return response()->json([
                'message' => 'Импорт курса не найден.',
                'code' => 'course_import_not_found',
            ], 404);
        });
        $exceptions->render(function (InvalidCourseImportTransition $e) {
            return response()->json([
                'message' => 'Операция недоступна в текущем статусе импорта.',
                'code' => 'invalid_status',
            ], 409);
        });
        $exceptions->render(function (CourseImportExpired $e) {
            return response()->json([
                'message' => 'Срок хранения импорта истёк. Загрузите файл заново.',
                'code' => 'import_expired',
            ], 410);
        });

        // Application-исключения контекста Learn → HTTP.
        $exceptions->render(function (LearnNotFound $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        });
        $exceptions->render(function (LessonNotFound $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        });
        $exceptions->render(function (LearnAccessDenied $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        });
        $exceptions->render(function (SnapshotUnavailable $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        });
        $exceptions->render(function (InvalidStatusTransition $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        });
        $exceptions->render(function (LearnAlreadyGraded $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        });

        // Исключения контекста Courses → HTTP (docs/course-api-spec.md §0.5).
        // Формат: {message, code, ...extra}. code — машиночитаемый идентификатор,
        // чтобы фронт не парсил текст сообщения.
        $courseErrors = [
            // 403
            CourseAccessDenied::class => [403, 'course_access_denied'],
            // 404
            CourseNotFound::class => [404, 'course_not_found'],
            App\Domain\Course\Exceptions\CourseNotFound::class => [404, 'course_not_found'],
            CourseThemeNotFound::class => [404, 'course_theme_not_found'],
            CourseLessonNotInTheme::class => [404, 'course_lesson_not_in_theme'],
            // 409
            CourseAlreadyAssigned::class => [409, 'course_already_assigned'],
            CourseLessonAlreadyInCourse::class => [409, 'course_lesson_already_in_course'],
            // 422
            CourseLocaleChangeDenied::class => [422, 'course_locale_change_denied'],
            CourseIsPublishedEdit::class => [422, 'course_is_published_edit'],
            CourseTaxonomyChangeDenied::class => [422, 'course_taxonomy_change_denied'],
            InvalidCourseOrder::class => [422, 'invalid_course_order'],
            InvalidCourseGrade::class => [422, 'invalid_course_grade'],
            InvalidCompletion::class => [422, 'invalid_completion'],
            InvalidNextLessonThreshold::class => [422, 'invalid_next_lesson_threshold'],
            // VO-исключения: голый InvalidArgumentException давал бы 500.
            InvalidLocale::class => [422, 'invalid_locale'],
            InvalidCourseTitle::class => [422, 'invalid_course_title'],
        ];

        foreach ($courseErrors as $exceptionClass => [$status, $code]) {
            $exceptions->render(function (Throwable $e) use ($exceptionClass, $status, $code) {
                if (! $e instanceof $exceptionClass) {
                    return null;
                }

                return response()->json([
                    'message' => $e->getMessage(),
                    'code' => $code,
                ], $status);
            });
        }

        // Исключения контекстов LearningDomains/Scheduling → HTTP
        // (docs/scheduler-api-spec.md §0.4). Формат — как у курсов:
        // {message, code}.
        $scheduleErrors = [
            // 403
            DomainAccessDenied::class => [403, 'learn_domain_access_denied'],
            ScheduleAccessDenied::class => [403, 'schedule_access_denied'],
            // 404
            LearnDomainNotFound::class => [404, 'learn_domain_not_found'],
            PlaneScheduleNotFound::class => [404, 'plane_schedule_not_found'],
            PlaneScheduleUserNotFound::class => [404, 'plane_schedule_user_not_found'],
            ScheduleRuleNotFound::class => [404, 'schedule_rule_not_found'],
            ScheduleSlotNotFound::class => [404, 'schedule_slot_not_found'],
            // 409
            DomainHasPlaneSchedules::class => [409, 'domain_has_plane_schedules'],
            DuplicateDomain::class => [409, 'duplicate_learn_domain'],
            // 422
            DomainTypeUnavailable::class => [422, 'domain_type_unavailable'],
            PersonalDomainNotEditable::class => [422, 'personal_domain_not_editable'],
            InvalidDomainTitle::class => [422, 'invalid_learn_domain_title'],
            InvalidDomainDescription::class => [422, 'invalid_learn_domain_description'],
            InvalidTimezone::class => [422, 'invalid_timezone'],
            InvalidId::class => [422, 'invalid_schedule_id'],
            InvalidPlan::class => [422, 'invalid_plan'],
            InvalidScheduleConstraint::class => [422, 'invalid_schedule_constraint'],
            InvalidScheduleId::class => [422, 'invalid_schedule_id'],
            LessonNotAvailable::class => [422, 'lesson_not_available'],
        ];

        foreach ($scheduleErrors as $exceptionClass => [$status, $code]) {
            $exceptions->render(function (Throwable $e) use ($exceptionClass, $status, $code) {
                if (! $e instanceof $exceptionClass) {
                    return null;
                }

                return response()->json([
                    'message' => $e->getMessage(),
                    'code' => $code,
                ], $status);
            });
        }

        // RequestedActions (2.13, 2.15 п.9/10/14/26). Порядок важен:        // специализированные исключения проверяются раньше общего
        // RequestedActionDomainException (он их родитель в части случаев).
        $requestedActionErrors = [
            // 403 — пользователь не входит в payload.consumers
            NotAConsumerException::class => [403, 'NOT_A_CONSUMER'],
            // 404 — агрегат не найден
            RequestedActionNotFoundException::class => [404, 'REQUESTED_ACTION_NOT_FOUND'],
            // 409 — закрыт или повторный голос
            AlreadyVotedException::class => [409, 'ALREADY_VOTED'],
            RequestedActionAlreadyClosedException::class => [409, 'REQUESTED_ACTION_CLOSED'],
            ConcurrentModificationException::class => [409, 'CONCURRENT_MODIFICATION'],
            // 409 — форма запроса не нужна: уже ученик этого преподавателя
            AlreadyStudentOfTeacherException::class => [409, 'ALREADY_STUDENT_OF_TEACHER'],
            // 409 — приглашение не нужно: пользователь уже ученик
            AlreadyTeacherOfStudentException::class => [409, 'ALREADY_TEACHER_OF_STUDENT'],
            // 409 — уже есть активная заявка этого типа
            RequestedActionAlreadyExistsException::class => [409, 'REQUESTED_ACTION_ALREADY_EXISTS'],
            // 422 — доменные ошибки валидации ввода
            RequestedActionDomainException::class => [422, 'REQUESTED_ACTION_INVALID'],
        ];

        foreach ($requestedActionErrors as $exceptionClass => [$status, $code]) {
            $exceptions->render(function (Throwable $e) use ($exceptionClass, $status, $code) {
                if (! $e instanceof $exceptionClass) {
                    return null;
                }

                $payload = [
                    'message' => $e->getMessage(),
                    'code' => $code,
                ];

                // 409 «уже ученик» несёт данные преподавателя для фронта.
                if ($e instanceof AlreadyStudentOfTeacherException) {
                    $payload['user'] = ['id' => $e->teacherId, 'name' => $e->teacherName];
                }

                // 409 «уже есть заявка» — расшифровка токена `$user`: фронт
                // подставляет его ссылкой и рисует по нему кнопки действий.
                if ($e instanceof RequestedActionAlreadyExistsException) {
                    $payload['user'] = ['id' => $e->userId, 'name' => $e->userName];
                }

                // 409 «пользователь уже ученик» несёт данные ученика для фронта.
                if ($e instanceof AlreadyTeacherOfStudentException) {
                    $payload['user'] = ['id' => $e->studentId, 'name' => $e->studentName];
                }

                return response()->json($payload, $status);
            });
        }
    })->create();
