<?php

declare(strict_types=1);

namespace App\Http\Resources\Scheduling;

use App\Domain\Scheduling\Entities\PlaneScheduleUser;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property PlaneScheduleUser $resource
 */
final class PlaneScheduleUserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $enrollment = $this->resource;

        return [
            'id' => $enrollment->id()?->value,
            'plane_schedule_id' => $enrollment->planeScheduleId()->value,
            'user_id' => $enrollment->userId()->value,
            'scheduler_id' => $enrollment->schedulerId()->value,
            'completion' => $enrollment->completion(),
            'grade' => $enrollment->grade(),
            'created_at' => $enrollment->createdAt()->format(DATE_ATOM),
            'updated_at' => $enrollment->updatedAt()->format(DATE_ATOM),
            'deleted_at' => $enrollment->deletedAt()?->format(DATE_ATOM),
        ];
    }
}
