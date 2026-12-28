<?php

declare(strict_types=1);

namespace App\Infrastructure\LearningDomains\Persistence;

use App\Application\LearningDomains\Ports\UserProfilePortInterface;
use App\Models\User;

/**
 * Профили пользователей из user_data + countries (название по локали).
 */
final readonly class EloquentUserProfilePort implements UserProfilePortInterface
{
    public function profiles(array $userIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $userIds)));

        if ($ids === []) {
            return [];
        }

        $users = User::query()
            ->whereIn('id', $ids)
            ->with(['userData.country.translations'])
            ->get();

        $result = [];

        foreach ($users as $user) {
            $userData = $user->userData;

            $result[(int) $user->id] = [
                'full_name' => $this->clean($user->getFullName()),
                'city' => $this->clean($userData?->city_name),
                'country' => $this->clean($userData?->country?->name),
            ];
        }

        return $result;
    }

    private function clean(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
