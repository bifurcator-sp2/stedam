<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\CourseImport\Actions\AnalyzeCourseImportAction;
use App\Application\CourseImport\Actions\ApproveCourseImportAction;
use App\Application\CourseImport\Actions\CancelCourseImportAction;
use App\Application\CourseImport\Actions\DeleteCourseImportAction;
use App\Application\CourseImport\Actions\UploadCourseImportAction;
use App\Application\CourseImport\Ports\CourseImportRepositoryInterface;
use App\Application\CourseImport\Ports\CourseImportStorageInterface;
use App\Domain\CourseImport\Entities\CourseImport;
use App\Domain\CourseImport\Enums\CourseImportStatus;
use App\Domain\CourseImport\Exceptions\CourseImportNotFound;
use App\Domain\CourseImport\ValueObjects\CourseImportError;
use App\Http\Resources\CourseImportResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * API импорта курсов (docs/courses-extarctor.md, раздел 2).
 *
 * Доступ — только пользователям с ролью из course_import.allowed_roles
 * (по умолчанию teacher/admin/methodologist); каждый видит только свои
 * импорты. Импорт живёт в приватном local-диске 7 дней.
 */
final readonly class CourseImportController
{
    public function __construct(
        private CourseImportRepositoryInterface $imports,
        private CourseImportStorageInterface $storage,
    ) {}

    /**
     * GET /api/course-imports?page=1&per_page=20
     */
    public function index(Request $request): JsonResponse
    {
        $userId = $this->authorize($request);

        $validated = $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $page = (int) ($validated['page'] ?? 1);
        $perPage = (int) ($validated['per_page'] ?? 20);

        $imports = $this->imports->listForUser($userId);
        usort($imports, static function (CourseImport $left, CourseImport $right): int {
            return [$right->createdAt->getTimestamp(), $right->id] <=> [$left->createdAt->getTimestamp(), $left->id];
        });

        $total = count($imports);
        $items = array_slice($imports, ($page - 1) * $perPage, $perPage);

        return response()->json([
            'data' => array_map(
                static fn (CourseImport $import): array => (new CourseImportResource($import))->resolve($request),
                $items,
            ),
            'meta' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'has_more_pages' => $page * $perPage < $total,
                'from' => $items === [] ? null : ($page - 1) * $perPage + 1,
                'to' => $items === [] ? null : ($page - 1) * $perPage + count($items),
                'total' => $total,
            ],
        ]);
    }

    /**
     * POST /api/course-imports (multipart: file)
     *
     * Основной сценарий фронта: загрузка файла и оценка в одном ответе.
     * 201 — файл оценён (data.status = estimate_ready, data.estimate заполнен).
     * При ошибке оценки возвращается 4xx/5xx с data (Import, status=failed),
     * message и code; импорт остаётся в списке до удаления/очистки.
     * Может занимать до нескольких минут; для больших файлов есть
     * POST /course-imports/async.
     */
    public function store(Request $request, AnalyzeCourseImportAction $action): JsonResponse
    {
        $userId = $this->authorize($request);
        $file = $this->validatedUpload($request);

        $import = $action->execute($userId, $file);
        $data = (new CourseImportResource($import))->resolve($request);

        if ($import->status() === CourseImportStatus::EstimateReady) {
            return response()->json(['data' => $data], 201);
        }

        $error = $import->error();

        return response()->json([
            'data' => $data,
            'message' => $error?->message ?? 'Не удалось получить оценку файла.',
            'code' => $error?->code ?? 'invalid_status',
        ], $this->failedEstimateStatus($error));
    }

    /**
     * POST /api/course-imports/async (multipart: file)
     *
     * Асинхронная загрузка: 202, оценка считается в queue-worker; статус
     * нужно опрашивать через GET /course-imports/{importId}. Нужна для
     * больших файлов и случаев, когда синхронный HTTP-запрос нежелателен.
     */
    public function storeAsync(Request $request, UploadCourseImportAction $action): JsonResponse
    {
        $userId = $this->authorize($request);
        $file = $this->validatedUpload($request);
        $import = $action->execute($userId, $file);

        return response()->json([
            'data' => (new CourseImportResource($import))->resolve($request),
        ], 202);
    }

    private function validatedUpload(Request $request): UploadedFile
    {
        $allowedExtensions = implode(',', (array) config('course_import.uploads.extensions', []));
        $maxKilobytes = (int) config('course_import.uploads.max_kilobytes', 51200);

        $request->validate([
            'file' => [
                'required',
                'file',
                'max:'.$maxKilobytes,
                'extensions:'.$allowedExtensions,
            ],
        ]);

        $file = $request->file('file');

        if (! $file instanceof UploadedFile) {
            throw ValidationException::withMessages([
                'file' => 'Файл не загружен.',
            ]);
        }

        return $file;
    }

    /**
     * HTTP-статус синхронной ошибки оценки. Сообщение и код приходят
     * из Import.error; body также содержит сам Import в data.
     */
    private function failedEstimateStatus(?CourseImportError $error): int
    {
        return match ($error?->code) {
            'tool_missing', 'llm_not_configured' => 503,
            'llm_timeout' => 504,
            'llm_request_failed', 'invalid_llm_response', 'llm_response_truncated' => 502,
            'import_expired' => 410,
            'internal_error', 'queue_dispatch_failed', 'file_read_failed' => 500,
            default => 422,
        };
    }

    /**
     * GET /api/course-imports/{importId}
     */
    public function show(Request $request, string $importId): JsonResponse
    {
        $userId = $this->authorize($request);
        $import = $this->find($userId, $importId);

        return response()->json([
            'data' => (new CourseImportResource($import))->resolve($request),
        ]);
    }

    /**
     * POST /api/course-imports/{importId}/approve
     */
    public function approve(
        Request $request,
        string $importId,
        ApproveCourseImportAction $action,
    ): JsonResponse {
        $userId = $this->authorize($request);
        $validated = $request->validate([
            'instructions' => [
                'nullable',
                'string',
                'max:'.(int) config('course_import.instructions.max_chars', 2000),
            ],
        ]);
        $import = $action->execute($userId, $importId, $validated['instructions'] ?? null);

        return response()->json([
            'data' => (new CourseImportResource($import))->resolve($request),
        ], 202);
    }

    /**
     * POST /api/course-imports/{importId}/cancel
     */
    public function cancel(
        Request $request,
        string $importId,
        CancelCourseImportAction $action,
    ): JsonResponse {
        $userId = $this->authorize($request);
        $import = $action->execute($userId, $importId);

        return response()->json([
            'data' => (new CourseImportResource($import))->resolve($request),
        ]);
    }

    /**
     * DELETE /api/course-imports/{importId}
     */
    public function destroy(
        Request $request,
        string $importId,
        DeleteCourseImportAction $action,
    ): JsonResponse {
        $userId = $this->authorize($request);
        $action->execute($userId, $importId);

        return response()->json(null, 204);
    }

    /**
     * GET /api/course-imports/{importId}/course — содержимое course.json
     * (массив уроков, урок — массив блоков).
     */
    public function course(Request $request, string $importId): SymfonyResponse
    {
        $userId = $this->authorize($request);
        $import = $this->find($userId, $importId);

        if ($import->status() !== CourseImportStatus::Ready) {
            return response()->json([
                'message' => 'Курс ещё не готов.',
                'code' => 'not_ready',
            ], 409);
        }

        $json = $this->storage->readFinalCourse($userId, $importId);

        if ($json === null) {
            return response()->json([
                'message' => 'Файл курса не найден.',
                'code' => 'course_missing',
            ], 404);
        }

        return response($json, 200, [
            'Content-Type' => 'application/json; charset=utf-8',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * GET /api/course-imports/{importId}/images/{file}
     */
    public function image(Request $request, string $importId, string $file): SymfonyResponse
    {
        $userId = $this->authorize($request);
        $import = $this->find($userId, $importId);

        if ($import->status() !== CourseImportStatus::Ready) {
            return response()->json([
                'message' => 'Курс ещё не готов.',
                'code' => 'not_ready',
            ], 409);
        }

        $contents = $this->storage->readFinalImage($userId, $importId, $file);

        if ($contents === null) {
            return response()->json([
                'message' => 'Изображение не найдено.',
                'code' => 'image_not_found',
            ], 404);
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($contents);

        if (! is_string($mime) || ! str_starts_with($mime, 'image/')) {
            return response()->json([
                'message' => 'Файл не является изображением.',
                'code' => 'image_not_found',
            ], 404);
        }

        $headers = [
            'Content-Type' => $mime,
            'Content-Length' => (string) strlen($contents),
            'Cache-Control' => 'private, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
        ];

        if (in_array($mime, ['image/svg+xml', 'image/svg'], true)) {
            $headers['Content-Security-Policy'] = "default-src 'none'; style-src 'unsafe-inline'";
        }

        return response($contents, 200, $headers);
    }

    /**
     * GET /api/course-imports/{importId}/archive — zip всего каталога импорта
     * после завершения обработки (исходник, manifest.json, course.json, images/).
     */
    public function archive(Request $request, string $importId): SymfonyResponse
    {
        $userId = $this->authorize($request);
        $import = $this->find($userId, $importId);

        if ($import->status() !== CourseImportStatus::Ready) {
            return response()->json([
                'message' => 'Курс ещё не готов.',
                'code' => 'not_ready',
            ], 409);
        }

        $archivePath = $this->storage->createArchive($userId, $importId);

        if ($archivePath === null) {
            return response()->json([
                'message' => 'Архив не найден.',
                'code' => 'archive_missing',
            ], 404);
        }

        return response()
            ->download($archivePath, "course-import-{$importId}.zip", [
                'Content-Type' => 'application/zip',
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ])
            ->deleteFileAfterSend(true);
    }

    /**
     * Проверка роли и возврат id владельца.
     */
    private function authorize(Request $request): int
    {
        $user = $request->user();

        $allowedRoles = array_values(array_filter(
            array_map('trim', explode(',', (string) config('course_import.allowed_roles', 'teacher,admin,methodologist'))),
        ));

        if ($allowedRoles !== [] && $user !== null && method_exists($user, 'hasAnyRole') && ! $user->hasAnyRole($allowedRoles)) {
            abort(403, 'Forbidden');
        }

        return (int) $user?->getAuthIdentifier();
    }

    private function find(int $userId, string $importId): CourseImport
    {
        $import = $this->imports->find($userId, $importId);

        if ($import === null) {
            throw new CourseImportNotFound('Course import not found.');
        }

        return $import;
    }
}
