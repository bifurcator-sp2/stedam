<?php

declare(strict_types=1);

namespace Tests\Support\Fakes;

use App\Application\LearningDomains\Ports\UserProfilePortInterface;

/**
 * Настраиваемые профили пользователей для тестов Application-слоя.
 */
final class FakeUserProfilePort implements UserProfilePortInterface
{
    /**
     * @var array<int, array{full_name: ?string, city: ?string, country: ?string}>
     */
    public array $profiles = [];

    public function profiles(array $userIds): array
    {
        $result = [];

        foreach ($userIds as $userId) {
            if (isset($this->profiles[$userId])) {
                $result[$userId] = $this->profiles[$userId];
            }
        }

        return $result;
    }
}
