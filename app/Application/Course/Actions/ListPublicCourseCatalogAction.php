<?php

declare(strict_types=1);

namespace App\Application\Course\Actions;

use App\Application\Course\DTOs\PublicCoursePlan;
use App\Application\Course\Ports\PublicCourseCatalogInterface;
use App\Domain\Course\ValueObjects\TaxonomyId;
use App\Domain\Course\ValueObjects\UserId;
use Illuminate\Contracts\Pagination\Paginator;

/**
 * Листинг student-courses: опубликованные курсы в действующих планах
 * публичных доменов преподавателей и опубликованные платформенные курсы без
 * действующего публичного плана. Признаки записи вычисляются для текущего
 * пользователя-смотрящего.
 */
final readonly class ListPublicCourseCatalogAction
{
    public function __construct(
        private PublicCourseCatalogInterface $catalog,
    ) {}

    /**
     * @return Paginator<int, PublicCoursePlan>
     */
    public function execute(
        UserId $viewerId,
        ?TaxonomyId $taxId = null,
        ?string $search = null,
        int $page = 1,
        int $perPage = 20,
    ): Paginator {
        return $this->catalog->paginate(
            viewerId: $viewerId,
            taxId: $taxId,
            search: $search,
            page: max(1, $page),
            perPage: max(1, min($perPage, 100)),
        );
    }
}
