<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Application\Course\DTOs\PublicCoursePlan;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Элемент каталога student-courses (экземпляр курса в расписании
 * публичного домена преподавателя).
 *
 * @property PublicCoursePlan $resource
 */
final class PublicCoursePlanResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $plan = $this->resource;

        return [
            'id' => $plan->planeScheduleId,
            'plane_schedule_id' => $plan->planeScheduleId,
            'course_id' => $plan->courseId,
            'title' => $plan->title,
            'description' => $plan->description,
            'platform' => $plan->platform,
            // У платформенного курса без плана даты начала нет.
            'date_from' => $plan->dateFrom?->format(DATE_ATOM),
            'teacher_id' => $plan->teacherId,
            'teacher' => $plan->teacherId === null ? null : [
                'id' => $plan->teacherId,
                'full_name' => $plan->teacherFullName,
                'city' => $plan->teacherCity,
            ],
            'lessons_count' => $plan->lessonsCount,
            'weight' => $plan->weight,
            'tax_id' => $plan->taxId,
            'breadcrumbs' => $plan->breadcrumbs,
            'is_enrolled' => $plan->isEnrolled,
            'was_enrolled' => $plan->wasEnrolled,
            'has_pending_request' => $plan->hasPendingRequest,
        ];
    }
}
