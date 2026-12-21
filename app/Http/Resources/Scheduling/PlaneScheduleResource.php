<?php

declare(strict_types=1);

namespace App\Http\Resources\Scheduling;

use App\Domain\Scheduling\Entities\PlaneSchedule;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property PlaneSchedule $resource
 */
final class PlaneScheduleResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $plan = $this->resource;

        return [
            'id' => $plan->id()?->value,
            'user_id' => $plan->userId()->value,
            'teacher_id' => $plan->teacherId()?->value,
            'date_from' => $plan->dateFrom()->format(DATE_ATOM),
            'duration' => $plan->duration(),
            'date_to' => $plan->dateTo()->format(DATE_ATOM),
            'object' => $plan->object()->object,
            'object_id' => $plan->object()->objectId,
            'learn_domain_id' => $plan->learnDomainId()->value,
            'rules' => $plan->rules()->toArray(),
            'created_at' => $plan->createdAt()->format(DATE_ATOM),
            'updated_at' => $plan->updatedAt()->format(DATE_ATOM),
        ];
    }
}
