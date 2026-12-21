<?php

declare(strict_types=1);

namespace App\Listeners\LearningDomains;

use App\Application\LearningDomains\Actions\EnsurePersonalDomainAction;
use App\Application\LearningDomains\Actions\EnsureTeacherGroupDomainAction;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Models\User;
use Spatie\Permission\Events\RoleAttachedEvent;

/**
 * Реакция на назначение роли (docs/scheduler.md §2.3.1):
 *  - personal-домен есть у любого пользователя;
 *  - при роли teacher идемпотентно создаётся group.teacher-домен и правило.
 *
 * Idempotent: повторное назначение роли не создаёт дублей.
 */
final readonly class EnsureTeacherGroupDomainOnRoleAssigned
{
    public function __construct(
        private EnsurePersonalDomainAction $personalDomains,
        private EnsureTeacherGroupDomainAction $teacherDomains,
    ) {}

    public function handle(RoleAttachedEvent $event): void
    {
        if (!$event->model instanceof User) {
            return;
        }

        $userId = (int) $event->model->getKey();
        if ($userId <= 0) {
            return;
        }

        $this->personalDomains->execute(new UserId($userId));

        // Роль уже прикреплена до события; hasRole читает актуальные роли.
        if ($event->model->hasRole('teacher')) {
            $this->teacherDomains->execute(new UserId($userId));
        }
    }
}
