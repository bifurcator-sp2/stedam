<?php

declare(strict_types=1);

namespace App\Infrastructure\Scheduling\Adapters;

use App\Application\Scheduling\Ports\UserDirectoryPortInterface;
use App\Models\User;

final readonly class EloquentUserDirectoryAdapter implements UserDirectoryPortInterface
{
    public function token(int $userId): ?array
    {
        $user = User::query()->with('userData')->find($userId);

        if ($user === null) {
            return null;
        }

        return [
            'id' => (int) $user->id,
            'name' => $user->getFullName(),
        ];
    }
}
