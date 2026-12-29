<?php

declare(strict_types=1);

namespace App\Http\Resources\Scheduling;

use App\Domain\LearningDomains\Entities\LearnDomain;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property LearnDomain $resource
 */
final class LearnDomainResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $domain = $this->resource;

        return [
            'id' => $domain->id()?->value,
            'user_id' => $domain->userId()->value,
            'type' => $domain->type()->value,
            'timezone' => $domain->timezone()->value,
            'scheduled_date' => $domain->scheduledDate()?->format(DATE_ATOM),
            'title' => $domain->title()->value,
            'description' => $domain->description(),
            'rules' => $domain->rules()->toArray(),
            'conflicts' => $domain->conflicts(),
            'created_at' => $domain->createdAt()->format(DATE_ATOM),
            'updated_at' => $domain->updatedAt()->format(DATE_ATOM),
        ];
    }
}
