<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Domain\CourseImport\Entities\CourseImport;
use App\Domain\CourseImport\Enums\CourseImportStatus;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Представление импорта курса для Nuxt-фронта. Пути course_url /
 * images_base_url даны относительно baseURL API-клиента (без /api).
 *
 * @mixin CourseImport
 */
final class CourseImportResource extends JsonResource
{
    public function __construct(CourseImport $resource)
    {
        parent::__construct($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var CourseImport $import */
        $import = $this->resource;
        $ready = $import->status() === CourseImportStatus::Ready;

        return [
            'id' => $import->id,
            'status' => $import->status()->value,
            'original_name' => $import->originalName,
            'format' => $import->extension,
            'mime' => $import->mime,
            'instructions' => $import->instructions(),
            'effective_instructions' => $import->effectiveInstructions(),
            'size_bytes' => $import->sizeBytes,
            'created_at' => $import->createdAt->format(DATE_ATOM),
            'updated_at' => $import->updatedAt()->format(DATE_ATOM),
            'expires_at' => $import->expiresAt->format(DATE_ATOM),
            'expired' => $import->isExpired(),
            'estimate' => $import->estimate()?->toArray(),
            'progress' => $import->progress()?->toArray(),
            'error' => $import->error()?->toArray(),
            'result' => $import->result()?->toArray(),
            'course_url' => $ready ? "/course-imports/{$import->id}/course" : null,
            'images_base_url' => $ready ? "/course-imports/{$import->id}/images/" : null,
            'archive_url' => $ready ? "/course-imports/{$import->id}/archive" : null,
        ];
    }
}
