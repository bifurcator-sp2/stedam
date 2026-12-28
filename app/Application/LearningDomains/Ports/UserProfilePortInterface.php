<?php

declare(strict_types=1);

namespace App\Application\LearningDomains\Ports;

/**
 * Краткие данные профиля пользователя для отображаемых названий доменов.
 */
interface UserProfilePortInterface
{
    /**
     * @param list<int> $userIds
     * @return array<int, array{full_name: ?string, city: ?string, country: ?string}>
     *         ключ — id пользователя; отсутствующие поля — null
     */
    public function profiles(array $userIds): array;
}
