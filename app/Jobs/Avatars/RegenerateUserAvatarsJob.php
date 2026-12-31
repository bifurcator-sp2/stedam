<?php

declare(strict_types=1);

namespace App\Jobs\Avatars;

use App\Files\AvatarResolver;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Пересоздаёт аватары порции пользователей по текущим ролям/полу.
 * Используется админским POST /api/user/avatar/regenerate-all.
 */
final class RegenerateUserAvatarsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    /**
     * @param  list<int>  $userIds
     */
    public function __construct(public readonly array $userIds) {}

    public function handle(AvatarResolver $resolver): void
    {
        User::query()
            ->whereIn('id', $this->userIds)
            ->with(['userData', 'roles'])
            ->orderBy('id')
            ->get()
            ->each(function (User $user) use ($resolver): void {
                $resolver->regenerate($user, $user->userData?->gender);
            });
    }
}
