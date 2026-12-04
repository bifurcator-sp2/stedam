<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Domain\Course\Entities\CourseAssignment;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Назначение курса ученику (§1.3 course-api-spec).
 *
 * Каждый элемент несёт:
 *  - `label` — плейсхолдер `$user` для шаблона на фронте (подставляется из
 *    расшифровки `user`);
 *  - `user`  — расшифровку ученика (`id`, `name`, `email`), чтобы фронт не
 *    догружал его отдельным запросом.
 *
 * Ученик передаётся в конструктор явно: контроллер грузит их батчем
 * (один запрос по всем student_id), поэтому N+1 не возникает.
 *
 * @mixin CourseAssignment
 */
final class CourseAssignmentResource extends JsonResource
{
    public function __construct(
        CourseAssignment $assignment,
        private readonly ?User $user = null,
    ) {
        parent::__construct($assignment);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var CourseAssignment $assignment */
        $assignment = $this->resource;

        $studentId = $assignment->studentId()->value;
        $fullName = $this->user?->getFullName();

        return [
            'id' => $assignment->id()?->value,
            'course_id' => $assignment->courseId()->value,
            'student_id' => $studentId,
            'label' => '$user',
            'user' => [
                'id' => $studentId,
                'name' => $fullName,
                'email' => $this->user?->email,
            ],
            'assigned_by' => $assignment->assignedBy()->value,
            'completion' => $assignment->completion()->value,
            'grade' => $assignment->grade()->value,
            'created_at' => $assignment->createdAt()->format(DATE_ATOM),
        ];
    }
}
