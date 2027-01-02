<?php

use App\Http\Controllers\Api\BlockController;
use App\Http\Controllers\Api\BlocksIndexController;
use App\Http\Controllers\Api\BlockTypeController;
use App\Http\Controllers\Api\CityController;
use App\Http\Controllers\Api\CommunityController;
use App\Http\Controllers\Api\CountryController;
use App\Http\Controllers\Api\CourseImportController;
use App\Http\Controllers\Api\CoursesController;
use App\Http\Controllers\Api\CycleOverridesController;
use App\Http\Controllers\Api\DeviceAccessController;
use App\Http\Controllers\Api\DocumentController;
use App\Http\Controllers\Api\ImpersonationController;
use App\Http\Controllers\Api\LearnController;
use App\Http\Controllers\Api\LearnDomainsController;
use App\Http\Controllers\Api\LessonController;
use App\Http\Controllers\Api\NotificationsController;
use App\Http\Controllers\Api\PlaneSchedulesController;
use App\Http\Controllers\Api\PreGradeEstimationController;
use App\Http\Controllers\Api\PushSubscriptionsController;
use App\Http\Controllers\Api\RequestedActionsController;
use App\Http\Controllers\Api\ResolversController;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\ScheduleController;
use App\Http\Controllers\Api\TaskForLearnController;
use App\Http\Controllers\Api\TaskGenerateController;
use App\Http\Controllers\Api\TaskResolversCatalogController;
use App\Http\Controllers\Api\TaxonomyController;
use App\Http\Controllers\Api\TestsController;
use App\Http\Controllers\Api\UserAvatarController;
use App\Http\Controllers\Api\UserDataController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\LoginCodeController;
use App\Http\Controllers\Auth\NewPasswordController;
use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Http\Controllers\Auth\RegisteredUserController;
use App\Http\Controllers\FilesController;
use App\Models\AllowedDevice;
use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Запрос кода на почту
Route::post('/auth/request-code', [LoginCodeController::class, 'requestCode'])
    ->middleware('throttle:6,1'); // Защита от спама (6 попыток в минуту)

// Проверка кода и вход. Лимит против перебора 6-значного кода.
Route::post('/auth/login-with-code', [LoginCodeController::class, 'login'])
    ->middleware('throttle:login-code');

Route::post('/register', [RegisteredUserController::class, 'store']);
Route::post('/login', [AuthenticatedSessionController::class, 'store']);
Route::post('/forgot-password', [PasswordResetLinkController::class, 'store']);
Route::post('/reset-password', [NewPasswordController::class, 'store']);
// Ссылка из письма — БЕЗ auth (юзер может быть на другом устройстве)
Route::get('/email/verify/{id}/{hash}', function (Request $request) {
    $user = User::findOrFail($request->route('id'));

    abort_unless(
        hash_equals(sha1($user->getEmailForVerification()), (string) $request->route('hash')),
        403
    );

    if (! $user->hasVerifiedEmail()) {
        $user->markEmailAsVerified();
        event(new Verified($user));
    }

    return redirect(
        rtrim(env('APP_URL'), '/').'/app/verify-email?verified=1'
    );
})->middleware('signed')->name('verification.verify.api');

// Публичная проверка устройства (доступна без авторизации)
Route::get('/devices/{deviceId}/check', [DeviceAccessController::class, 'check']);

// --- Публичные HTML-документы (доступны без авторизации) ---
// Путь строится из slug-ов от корня: /api/documents/legal/privacy.
Route::get('/documents/{path?}', [DocumentController::class, 'show'])
    ->where('path', '.*')
    ->name('api.documents.show');

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthenticatedSessionController::class, 'destroy']);
    Route::get('/user', function (Request $request) {
        $user = $request->user();
        $data = $user->toAuthArray();

        // Читаем ID устройства из заголовка, который пришлет фронтенд
        $deviceId = $request->header('X-Device-Id');

        // Проверяем в белом списке (если заголовка нет — возвращаем false)
        $data['allow_password_auth'] = $deviceId
            ? AllowedDevice::where('device_id', $deviceId)->exists()
            : false;

        return $data;
    })->middleware('throttle:user-check');

    Route::post('/email/verification-notification', function (Request $request) {
        if ($request->user()->hasVerifiedEmail()) {
            return response()->json(['message' => 'Email already verified.']);
        }
        $request->user()->sendEmailVerificationNotification();

        return response()->json(['message' => 'Verification email sent.']);
    })->middleware('throttle:verification-email');

    Route::get('/roles', [RoleController::class, 'index']);
    Route::post('/set-user-roles', [RegisteredUserController::class, 'setPublicRoles']);

    Route::get('/user-data', [UserDataController::class, 'show']);
    Route::post('/user-data', [UserDataController::class, 'store']);
    Route::put('/user-data', [UserDataController::class, 'update']);
    Route::patch('/user-data', [UserDataController::class, 'update']);
    Route::delete('/user-data', [UserDataController::class, 'destroy']);

    Route::post('/user/avatar', [UserAvatarController::class, 'store'])
        ->middleware('throttle:files-upload');
    Route::delete('/user/avatar', [UserAvatarController::class, 'destroy']);

    Route::post('/user/avatar/regenerate', [UserAvatarController::class, 'regenerate'])
        ->middleware('throttle:files-upload');
    Route::post('/user/avatar/regenerate-all', [UserAvatarController::class, 'regenerateAll']);

    Route::get('/taxonomies/tree', [TaxonomyController::class, 'tree']);

    Route::get('/blocks-index', BlocksIndexController::class);

    // --- Блоки и типы ---
    Route::get('/block-types/struct', [BlockTypeController::class, 'struct']);
    Route::get('/block-types', [BlockTypeController::class, 'index']);

    Route::apiResource('blocks', BlockController::class);
    Route::get('/block/template/{code}', [BlockController::class, 'template']);

    // --- Уроки ---

    // 1. Статические GET — строго до /lessons/{lesson}
    Route::get('/lessons/types', [LessonController::class, 'types']);
    Route::get('/lessons/learn', [LearnController::class, 'list_learn']);

    Route::get('/lessons/actual', [LearnController::class, 'getActualLessons']);
    Route::post('/learn/begin', [LearnController::class, 'beginLearnLesson']);
    Route::patch('/learn/save', [LearnController::class, 'saveLearn']);
    Route::get('/learn/snapshot/{learn}', [LearnController::class, 'snapshot'])->whereNumber('learn');
    Route::post('/learns/{learn}/done', [LearnController::class, 'markDone'])->whereNumber('learn');

    // Прохождения: чтение и действия (контекстные).
    Route::get('/teacher/learns', [LearnController::class, 'teacherLearns']);

    Route::get('/teacher/students', [LearnController::class, 'teacherStudents']);
    Route::get('/parent/children', [LearnController::class, 'parentChildren']);
    Route::get('/parent/learns', [LearnController::class, 'parentLearns']);
    Route::post('/learns/schedule', [LearnController::class, 'schedule']);
    Route::get('/learns/{learn}', [LearnController::class, 'show'])->whereNumber('learn');

    Route::post('/learns/{learn}/grade', [LearnController::class, 'grade'])->whereNumber('learn');
    Route::post('/learns/{learn}/save-comments', [LearnController::class, 'save_comments'])->whereNumber('learn');
    Route::post('/learns/{learn}/cancel', [LearnController::class, 'cancel'])->whereNumber('learn');
    // Предварительная (средневзвешенная) оценка по pre-grade данным —
    // только вычисления, без БД. Статический путь обязан идти до {courseId}.
    Route::post('/pre-grade-estimate', PreGradeEstimationController::class);

    // 2. Статический POST (не конфликтует по методу, но пусть будет рядом)
    Route::post('/lessons/make', [LessonController::class, 'make']);

    // 3. Список
    Route::get('/lessons', [LessonController::class, 'list']);

    // 4. Динамические — здесь и только здесь {lesson}
    Route::get('/lessons/{lesson}', [LessonController::class, 'show']);
    Route::post('/lessons/{lesson}/blocks', [LessonController::class, 'storeBlock']);
    Route::put('/lessons/{lesson}', [LessonController::class, 'save']);

    Route::get('/teacher-tests', [TestsController::class, 'list']);
    Route::get('/tests-proc', [TestsController::class, 'list_proc']);
    Route::get('/teacher-tests/templates', [TestsController::class, 'templates']);
    Route::apiResource('teacher-test', TestsController::class)
        ->parameters(['teacher-test' => 'lessonBlock'])
        ->only(['store', 'show', 'update', 'destroy']);

    Route::get('/admin/devices', [DeviceAccessController::class, 'index']);
    Route::post('/admin/devices/{deviceId}', [DeviceAccessController::class, 'store']);
    Route::delete('/admin/devices/{deviceId}', [DeviceAccessController::class, 'destroy']);

    Route::get('/tasks/catalog', TaskResolversCatalogController::class)
        ->name('api.catalog');

    Route::get('/tasks/resolvers', ResolversController::class)
        ->name('api.resolvers');

    Route::get('/tasks/forlearn', TaskForLearnController::class)
        ->name('api.tasks.forlearn');

    Route::get('/tasks/random', TaskGenerateController::class)
        ->name('api.tasks.random');

});

Route::middleware('auth:sanctum')->prefix('files')->group(function () {
    Route::post('/preload/{modelName}/{modelId}', [FilesController::class, 'preload'])
        ->middleware('throttle:files-upload');

    Route::get('/preload/{modelName}/{modelId}', [FilesController::class, 'list']);
    Route::delete('/preload/{modelName}/{modelId}', [FilesController::class, 'deleteTemp']);
});

// --- Импорт курсов из файлов (docs/courses-extarctor.md) ---
Route::middleware('auth:sanctum')->prefix('course-imports')->group(function () {
    $ci = CourseImportController::class;
    Route::get('/', [$ci, 'index'])->name('api.course-imports.index');
    Route::post('/', [$ci, 'store'])
        ->middleware('throttle:files-upload')
        ->name('api.course-imports.store');
    Route::post('/async', [$ci, 'storeAsync'])
        ->middleware('throttle:files-upload')
        ->name('api.course-imports.store-async');
    Route::get('/{importId}', [$ci, 'show'])->whereUuid('importId')->name('api.course-imports.show');
    Route::post('/{importId}/approve', [$ci, 'approve'])
        ->whereUuid('importId')
        ->middleware('throttle:files-upload')
        ->name('api.course-imports.approve');
    Route::post('/{importId}/cancel', [$ci, 'cancel'])
        ->whereUuid('importId')
        ->name('api.course-imports.cancel');
    Route::delete('/{importId}', [$ci, 'destroy'])
        ->whereUuid('importId')
        ->name('api.course-imports.destroy');
    Route::get('/{importId}/course', [$ci, 'course'])
        ->whereUuid('importId')
        ->name('api.course-imports.course');
    Route::get('/{importId}/images/{file}', [$ci, 'image'])
        ->whereUuid('importId')
        ->where('file', '[A-Za-z0-9._-]+')
        ->name('api.course-imports.image');
    Route::get('/{importId}/archive', [$ci, 'archive'])
        ->whereUuid('importId')
        ->name('api.course-imports.archive');
});

// --- Community: социальный граф (связи между пользователями) ---
Route::middleware('auth:sanctum')->group(function () {
    // Типы связей текущего пользователя с количеством по каждому.
    Route::get('/my-relations', [CommunityController::class, 'myRelations'])
        ->name('api.my-relations');

    // Пользователи из связей: ?relation=teacher&counterpart_role=student.
    Route::get('/users', [CommunityController::class, 'users'])
        ->name('api.users');
});

// --- RequestedActions (раздел 1 «http слой», 2.13) ---
Route::middleware('auth:sanctum')->group(function () {
    $ra = RequestedActionsController::class;
    Route::get('/requested-actions', [$ra, 'index'])->name('api.request-actions.index');
    Route::get('/request-action/form', [$ra, 'form'])->name('api.request-action.form');
    Route::post('/request-action/request', [$ra, 'request'])->name('api.request-action.request');
    Route::get('/approve-action/form', [$ra, 'approvalForm'])->name('api.approve-action.form');
    Route::post('/approve-action/approve', [$ra, 'approve'])->name('api.approve-action.approve');
});

Route::get('/countries', [CountryController::class, 'index']);
Route::get('/countries/{country}', [CountryController::class, 'show']);

// --- Города (docs/city-resolution-api-spec.md) ------------------------------
// Публичные справочные маршруты: провайдер выбирается по стране на бэке.
Route::get('/cities/search', [CityController::class, 'search'])
    ->middleware('throttle:60,1')
    ->name('api.cities.search');

Route::get('/cities/{provider}/{cityId}', [CityController::class, 'show'])
    ->where('provider', '[a-z0-9_-]+')
    ->middleware('throttle:60,1')
    ->name('api.cities.show');

/*
|--------------------------------------------------------------------------
| Impersonation («Смотреть как пользователь»)
|--------------------------------------------------------------------------
|
| Сценарий (подробно — в App\Http\Controllers\Api\ImpersonationController):
|
|   1. Вкладка A (админ): POST /admin/impersonate/start {user_id}
|        → {token: <handoff>, accept_url}
|   2. Nuxt: window.open(accept_url, '_blank') — открывает вторую вкладку B
|        на /impersonate?token=<handoff>
|   3. Вкладка B: POST /admin/impersonate/accept {token: <handoff>}
|        → {token: <session>, user: target, read_only: true}
|      Nuxt кладёт <session> в sessionStorage вкладки B (НЕ в cookie!)
|   4. Все запросы вкладки B несут X-Impersonate-Token: <session>
|      middleware ImpersonateFromHeader подменяет пользователя на target.
|
| ВАЖНО: эти роуты идут БЕЗ middleware ImpersonateFromHeader — иначе
| accept/stop (POST из вкладки B) были бы перехвачены «фейковым write».
| Подмену пользователя middleware делает уже на остальных маршрутах.
|
*/
Route::middleware('auth:sanctum')->prefix('admin/impersonate')->group(function () {
    $impersonation = ImpersonationController::class;

    // Начать просмотр — вернёт одноразовый handoff + URL для новой вкладки.
    Route::post('/start', [$impersonation, 'start']);
    // Обмен handoff → session во вкладке B.
    Route::post('/accept', [$impersonation, 'accept']);
    // Статус текущей смотровой сессии (для плашки в UI).
    Route::get('/status', [$impersonation, 'status']);
    // Завершить просмотр (кнопка «Вернуться»).
    Route::post('/stop', [$impersonation, 'stop']);
});

// --- Расписания (контракт: docs/scheduler-api-spec.md) ---
// Домены обучения: CRUD/список/поиск групповых, чтение personal, правила.
Route::middleware('auth:sanctum')->prefix('learn-domains')->group(function () {
    $c = LearnDomainsController::class;

    Route::get('/', [$c, 'index'])->name('api.learn-domains.index');
    Route::post('/', [$c, 'store'])->name('api.learn-domains.store');
    Route::get('/my', [$c, 'my'])->name('api.learn-domains.my');
    Route::get('/personal', [$c, 'personal'])->name('api.learn-domains.personal');
    Route::get('/personal/{userId}', [$c, 'personalForUser'])
        ->whereNumber('userId')
        ->name('api.learn-domains.personal.user');
    Route::get('/teacher', [$c, 'teacher'])->name('api.learn-domains.teacher');
    Route::get('/{id}', [$c, 'show'])->whereNumber('id')->name('api.learn-domains.show');
    Route::match(['put', 'patch'], '/{id}', [$c, 'update'])
        ->whereNumber('id')
        ->name('api.learn-domains.update');
    Route::delete('/{id}', [$c, 'destroy'])->whereNumber('id')->name('api.learn-domains.destroy');
    Route::get('/{id}/rule', [$c, 'rule'])->whereNumber('id')->name('api.learn-domains.rule');
    Route::put('/{id}/rule', [$c, 'updateRule'])
        ->whereNumber('id')
        ->name('api.learn-domains.rule.update');

    // Ручные перестановки уроков в n-недельном штампе (cycleOverrides).
    $overrides = CycleOverridesController::class;
    Route::get('/{id}/cycle-overrides', [$overrides, 'index'])
        ->whereNumber('id')
        ->name('api.learn-domains.cycle-overrides.index');
    Route::match(['put', 'patch'], '/{id}/cycle-overrides', [$overrides, 'replace'])
        ->whereNumber('id')
        ->name('api.learn-domains.cycle-overrides.replace');
    Route::delete('/{id}/cycle-overrides', [$overrides, 'clear'])
        ->whereNumber('id')
        ->name('api.learn-domains.cycle-overrides.clear');
    Route::post('/{id}/cycle-overrides/move', [$overrides, 'move'])
        ->whereNumber('id')
        ->name('api.learn-domains.cycle-overrides.move');
    Route::post('/{id}/cycle-overrides/remove', [$overrides, 'remove'])
        ->whereNumber('id')
        ->name('api.learn-domains.cycle-overrides.remove');
    Route::post('/{id}/cycle-overrides/add', [$overrides, 'add'])
        ->whereNumber('id')
        ->name('api.learn-domains.cycle-overrides.add');
    Route::post('/{id}/cycle-overrides/swap', [$overrides, 'swap'])
        ->whereNumber('id')
        ->name('api.learn-domains.cycle-overrides.swap');
});

// Учебные планы, записи учеников, self-enrollment и прогресс плана.
Route::middleware('auth:sanctum')->prefix('plane-schedules')->group(function () {
    $c = PlaneSchedulesController::class;

    Route::get('/', [$c, 'index'])->name('api.plane-schedules.index');
    Route::post('/', [$c, 'store'])->name('api.plane-schedules.store');
    Route::post('/self-enroll', [$c, 'selfEnroll'])->name('api.plane-schedules.self-enroll');
    Route::get('/{id}', [$c, 'show'])->whereNumber('id')->name('api.plane-schedules.show');
    Route::delete('/{id}', [$c, 'destroy'])->whereNumber('id')->name('api.plane-schedules.destroy');
    Route::patch('/{id}/rules', [$c, 'changeRules'])
        ->whereNumber('id')
        ->name('api.plane-schedules.rules');
    Route::match(['put', 'patch'], '/{id}/start', [$c, 'shiftStart'])
        ->whereNumber('id')
        ->name('api.plane-schedules.start');
    Route::get('/{id}/students', [$c, 'students'])
        ->whereNumber('id')
        ->name('api.plane-schedules.students');
    Route::post('/{id}/students', [$c, 'enroll'])
        ->whereNumber('id')
        ->name('api.plane-schedules.enroll');
    Route::delete('/{id}/students/{userId}', [$c, 'removeStudent'])
        ->whereNumber('id')
        ->whereNumber('userId')
        ->name('api.plane-schedules.remove-student');
    Route::get('/{id}/students/{userId}/progress', [$c, 'progress'])
        ->whereNumber('id')
        ->whereNumber('userId')
        ->name('api.plane-schedules.progress');
    Route::post('/{id}/recalculate', [$c, 'recalculate'])
        ->whereNumber('id')
        ->name('api.plane-schedules.recalculate');
});

// Матрица расписания и предупреждения о пересечениях.
Route::middleware('auth:sanctum')->prefix('schedule')->group(function () {
    $c = ScheduleController::class;

    Route::get('/matrix', [$c, 'matrix'])->name('api.schedule.matrix');
    Route::get('/today', [$c, 'today'])->name('api.schedule.today');
    Route::get('/holiday-sets', [$c, 'holidaySets'])->name('api.schedule.holiday-sets');
    Route::get('/holidays', [$c, 'holidaySets'])->name('api.schedule.holidays');
    Route::get('/domain-templates', [$c, 'domainTemplates'])->name('api.schedule.domain-templates');
    Route::get('/domain-templates/{key}', [$c, 'domainTemplate'])
        ->where('key', '[a-z0-9_-]+')
        ->name('api.schedule.domain-template');
    Route::get('/conflicts', [$c, 'conflicts'])->name('api.schedule.conflicts');
    Route::post('/conflicts/analyze', [$c, 'analyzeConflicts'])
        ->name('api.schedule.conflicts.analyze');
    Route::get('/domains/{domainId}/conflicts', [$c, 'domainConflicts'])
        ->whereNumber('domainId')
        ->name('api.schedule.domain-conflicts');
    Route::get('/domains/{domainId}/planning-report', [$c, 'planningReport'])
        ->whereNumber('domainId')
        ->name('api.schedule.domain-planning-report');
    Route::post('/sandbox/preview', [$c, 'sandboxPreview'])
        ->name('api.schedule.sandbox.preview');
    Route::match(['get', 'post'], '/cycle-template', [$c, 'cycleTemplate'])
        ->name('api.schedule.cycle-template');
    Route::post('/explain-slot', [$c, 'explainSlot'])
        ->name('api.schedule.explain-slot');
});

// --- Курсы (контракт: docs/course-api-spec.md) ---
Route::middleware('auth:sanctum')->prefix('courses')->group(function () {
    $c = CoursesController::class;

    // Курс
    Route::get('/student-courses', [$c, 'student_courses']);
    Route::get('/', [$c, 'index']);
    Route::post('/', [$c, 'store']);
    Route::get('/{courseId}', [$c, 'show'])->whereNumber('courseId');
    Route::match(['put', 'patch'], '/{courseId}', [$c, 'update'])->whereNumber('courseId');
    Route::delete('/{courseId}', [$c, 'destroy'])->whereNumber('courseId');

});
Route::middleware('auth:sanctum')->prefix('notifications')->group(function () {
    $c = NotificationsController::class;
    Route::get('/', [$c, 'index']);
    Route::patch('/', [$c, 'setRead']);
    Route::patch('/read-all', [$c, 'markAllRead']);
    Route::delete('/', [$c, 'destroyAll']);
    Route::delete('/{notificationId}', [$c, 'destroy']);
});

// --- Браузерные push (WebPush / VAPID), контракт: docs/browser-push-spec.md ---
Route::get('/push/vapid-public-key', [PushSubscriptionsController::class, 'vapidPublicKey']);
Route::middleware('auth:sanctum')->prefix('push')->group(function () {
    $c = PushSubscriptionsController::class;
    Route::post('/subscriptions', [$c, 'store'])->middleware('throttle:30,1');
    Route::delete('/subscriptions', [$c, 'destroy']);
});
