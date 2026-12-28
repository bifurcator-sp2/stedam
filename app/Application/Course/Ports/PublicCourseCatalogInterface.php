<?php

declare(strict_types=1);

namespace App\Application\Course\Ports;

use App\Domain\Course\ValueObjects\TaxonomyId;
use App\Domain\Course\ValueObjects\UserId;
use Illuminate\Contracts\Pagination\Paginator;

/**
 * Пагинируемый каталог экземпляров опубликованных курсов, стоящих в
 * расписаниях публичных (group.teacher) доменов преподавателей.
 */
interface PublicCourseCatalogInterface
{
    /**
     * @return Paginator<int, \App\Application\Course\DTOs\PublicCoursePlan>
     */
    public function paginate(
        UserId $viewerId,
        ?TaxonomyId $taxId = null,
        ?string $search = null,
        int $page = 1,
        int $perPage = 20,
    ): Paginator;
}
