<?php

namespace App\Files;

use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Возвращает аватар пользователя; если его ещё нет — генерирует
 * дефолтный DiceBear-аватар и сохраняет его как обычный FileSet.
 */
class AvatarResolver
{
    public function __construct(
        private readonly DiceBearAvatarGenerator $generator,
        private readonly AvatarManager $manager,
    ) {}

    public static function lockKey(User $user): string
    {
        return "user-avatar-default:{$user->id}";
    }

    /**
     * @return array{url: string, thumbnail: string|null}|null
     */
    public function resolve(User $user, ?string $gender = null): ?array
    {
        if ($avatar = $user->avatar()) {
            return $avatar;
        }

        $lock = Cache::lock(self::lockKey($user), 10);

        try {
            return $lock->block(5, function () use ($user, $gender): ?array {
                // Пока ждали блокировку, аватар могли успеть создать.
                if ($avatar = $user->avatar()) {
                    return $avatar;
                }

                return $this->generateAndStore($user, $gender);
            });
        } catch (LockTimeoutException) {
            return $user->avatar();
        }
    }

    /**
     * Принудительно пересоздаёт аватар по текущим ролям и полу, даже если
     * у пользователя уже есть загруженный или сгенерированный аватар.
     *
     * @return array{url: string, thumbnail: string|null}|null
     */
    public function regenerate(User $user, ?string $gender = null): ?array
    {
        $lock = Cache::lock(self::lockKey($user), 10);

        try {
            return $lock->block(5, fn (): ?array => $this->generateAndStore($user, $gender));
        } catch (LockTimeoutException) {
            return null;
        }
    }

    /**
     * @return array{url: string, thumbnail: string|null}|null
     */
    private function generateAndStore(User $user, ?string $gender): ?array
    {
        try {
            $svg = $this->generator->generate($user, $gender);

            return $this->manager->storeSvg($user, $svg);
        } catch (Throwable $e) {
            Log::warning('[AvatarResolver] Не удалось сгенерировать дефолтный аватар', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }
}
