<?php

declare(strict_types=1);

namespace App\Providers;

use App\Application\LearningDomains\Actions\EnsurePersonalDomainAction;
use App\Application\LearningDomains\Ports\DomainAccessPortInterface;
use App\Application\LearningDomains\Ports\LearnDomainRepositoryInterface;
use App\Application\LearningDomains\Ports\UserProfilePortInterface;
use App\Domain\LearningDomains\ValueObjects\UserId;
use App\Infrastructure\LearningDomains\Persistence\EloquentDomainAccessPort;
use App\Infrastructure\LearningDomains\Persistence\EloquentLearnDomainRepository;
use App\Infrastructure\LearningDomains\Persistence\EloquentUserProfilePort;
use App\Listeners\LearningDomains\EnsureTeacherGroupDomainOnRoleAssigned;
use App\Models\User;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Spatie\Permission\Events\RoleAttachedEvent;

/**
 * Биндинги и хуки контекста LearningDomains (docs/scheduler.md §2.3.1).
 */
final class LearningDomainsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(
            LearnDomainRepositoryInterface::class,
            EloquentLearnDomainRepository::class,
        );
        $this->app->bind(
            DomainAccessPortInterface::class,
            EloquentDomainAccessPort::class,
        );
        $this->app->bind(
            UserProfilePortInterface::class,
            EloquentUserProfilePort::class,
        );
    }

    public function boot(): void
    {
        // personal-домен создаётся всегда, в том числе для пользователей,
        // созданных не через форму регистрации (Filament, сидеры, тесты).
        User::created(function (User $user): void {
            $this->app->make(EnsurePersonalDomainAction::class)
                ->execute(new UserId((int) $user->getKey()));
        });

        // Назначение роли teacher: group.teacher-домен + правило.
        // Требует permission.events_enabled = true (config/permission.php).
        Event::listen(RoleAttachedEvent::class, EnsureTeacherGroupDomainOnRoleAssigned::class);
    }
}
