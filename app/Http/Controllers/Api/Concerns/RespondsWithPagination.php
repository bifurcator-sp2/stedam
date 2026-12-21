<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Concerns;

use App\Application\Shared\Pagination\PaginatedResult;

trait RespondsWithPagination
{
    /**
     * Единый формат списка проекта: data + meta без total/last_page
     * (docs/course-api-spec.md §0.2, docs/scheduler-api-spec.md).
     *
     * @param list<mixed> $items
     * @return array{data: list<mixed>, meta: array<string, mixed>}
     */
    protected function paginatedResponse(PaginatedResult $result, array $items): array
    {
        return [
            'data' => array_values($items),
            'meta' => [
                'current_page' => $result->page,
                'per_page' => $result->perPage,
                'has_more_pages' => $result->hasMorePages(),
                'from' => $items === [] ? null : ($result->page - 1) * $result->perPage + 1,
                'to' => $items === [] ? null : ($result->page - 1) * $result->perPage + count($items),
            ],
        ];
    }
}
