<?php

declare(strict_types=1);

namespace App\Application\Community\Actions;

use App\Application\Community\DTOs\RelationTypeSummary;
use App\Application\Community\Ports\RelationsQueryInterface;
use App\Domain\Community\ValueObjects\RelationView;
use App\Domain\Community\ValueObjects\UserId;

/**
 * Связи текущего пользователя по функциональным взглядам.
 *
 * GET my-relations → [ RelationTypeSummary, ... ]
 *
 * Одна строка на каждый RelationView: relation — значение для
 * GET /users?relation=..., label — заголовок раздела, count — сколько
 * человек в этом разделе (0, если у пользователя нет роли участия).
 *
 * Возвращаются ВСЕ взгляды в фиксированном порядке (RelationView::ordered()),
 * отсутствующие связи — count = 0, available = false: UI рисует полный
 * профиль, а не только заполненные разделы.
 */
final readonly class GetRelationsTypesAction
{
    public function __construct(
        private RelationsQueryInterface $relations,
    ) {}

    /**
     * @param list<string> $viewerRoles роли текущего пользователя (Spatie)
     * @return list<RelationTypeSummary>
     */
    public function execute(UserId $userId, array $viewerRoles): array
    {
        $counts = $this->relations->countsByView($userId->value, $viewerRoles);

        $result = [];

        foreach (RelationView::ordered() as $view) {
            $count = $counts[$view->value] ?? 0;

            $result[] = new RelationTypeSummary(
                relation: $view->value,
                label: $view->label(),
                description: $view->description($count),
                count: $count,
                available: $count > 0,
                counterpartRole: $view->counterpartRole(),
            );
        }

        return $result;
    }
}
