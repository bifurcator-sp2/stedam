<?php

declare(strict_types=1);

namespace Tests\Support\Fakes;

use App\Application\Scheduling\Ports\UserDirectoryPortInterface;

final class FakeUserDirectory implements UserDirectoryPortInterface
{
    /** @var array<int, string> */
    public array $names = [];

    public function token(int $userId): ?array
    {
        return [
            'id' => $userId,
            'name' => $this->names[$userId] ?? "Пользователь #{$userId}",
        ];
    }
}
