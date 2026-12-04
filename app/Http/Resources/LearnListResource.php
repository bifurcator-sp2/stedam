<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Domain\Learn\Entities\Learn as LearnEntity;
use App\Models\Learn;
use DateTimeInterface;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Элемент списка прохождений (лёгкая проекция, без questions/answers).
 *
 * Принимает либо Eloquent-модель (тогда дополнительно отдаёт владельца
 * `user` в формате `User::toAuthArray()`), либо доменную сущность Learn.
 *
 * @property Learn|LearnEntity $resource
 */
class LearnListResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $learn = $this->resource;

        if ($learn instanceof Learn) {
            // Оценка живёт в learn_grades: последняя строка → grade / pre_grade.
            $grade = $learn->latestGrade;

            // В списке владельцем должен быть показан fullName (user_data.full_name).
            $user = $learn->user
                ? array_replace($learn->user->toAuthArray(), ['name' => $learn->user->getFullName()])
                : null;

            return [
                'id'            => $learn->id,
                'user_id'       => $learn->user_id,
                'user'          => $user,
                'lesson_id'     => $learn->lesson_id,
                'lesson_title'  => $learn->lesson?->title,
                // Узел таксономии урока (lesson_taxonomy; не более одного на урок).
                'tax_id'        => $learn->lesson?->taxonomies->first()?->id,
                'status'        => $learn->status?->value,
                'status_date'   => $learn->status_date?->toISOString(),
                'schedule_date' => $learn->schedule_date?->toISOString(),
                'grade'         => $grade?->grade,
                'pre_grade'     => $grade?->pre_grade,
                // Детализация методики (как у /courses/pre-grade-estimate).
                'pre_grade_estimate' => $grade?->pre_grade_estimate,
                'graded_by'     => $learn->graded_by,
                'complete_date' => $learn->complete_date?->toISOString(),
                'archived_at'   => $learn->archived_at?->toISOString(),
                'created_at'    => $learn->created_at?->toISOString(),
                'updated_at'    => $learn->updated_at?->toISOString(),
            ];
        }

        return [
            'id'            => $learn->id()?->value,
            'user_id'       => $learn->userId()->value,
            'user'          => null,
            'lesson_id'     => $learn->lessonId()->value,
            // У доменной сущности нет title урока — отдаём null.
            'lesson_title'  => null,
            'status'        => $learn->status()->value,
            'status_date'   => $learn->statusDate()->format(DateTimeInterface::ATOM),
            'schedule_date' => $learn->scheduleDate()?->value->format(DateTimeInterface::ATOM),
            'score'         => $learn->grade()?->value,
            'graded_by'     => $learn->gradedBy()?->value,
            'complete_date' => $learn->completedAt()?->format(DateTimeInterface::ATOM),
            'archived_at'   => $learn->archivedAt()?->format(DateTimeInterface::ATOM),
            'created_at'    => $learn->createdAt()->format(DateTimeInterface::ATOM),
            // У доменной сущности нет updated_at; отдаём statusDate.
            'updated_at'    => $learn->statusDate()->format(DateTimeInterface::ATOM),
        ];
    }
}
