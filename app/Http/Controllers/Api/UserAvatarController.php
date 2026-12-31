<?php

namespace App\Http\Controllers\Api;

use App\Files\AvatarManager;
use App\Files\AvatarResolver;
use App\Http\Controllers\Controller;
use App\Jobs\Avatars\RegenerateUserAvatarsJob;
use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class UserAvatarController extends Controller
{
    public function __construct(
        private readonly AvatarManager $avatars,
        private readonly AvatarResolver $resolver,
    ) {}

    /**
     * POST /api/user/avatar
     *
     * Свой аватар — без user_id. Администратор может передать user_id,
     * чтобы загрузить аватар конкретному пользователю.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'avatar' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
            'user_id' => ['nullable', 'integer', Rule::exists('users', 'id')],
        ]);

        $target = $this->resolveTarget($request, $validated['user_id'] ?? null);

        try {
            $avatar = Cache::lock(AvatarResolver::lockKey($target), 10)->block(
                5,
                fn () => $this->avatars->store($target, $request->file('avatar')),
            );
        } catch (LockTimeoutException) {
            return response()->json([
                'message' => 'Аватар сейчас изменяется другим запросом. Попробуйте позже.',
            ], 409);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages([
                'avatar' => $e->getMessage(),
            ]);
        }

        return response()->json([
            'user_id' => $target->id,
            'avatar' => $avatar,
        ]);
    }

    /**
     * DELETE /api/user/avatar
     *
     * Свой аватар — без user_id. Администратор может передать user_id.
     */
    public function destroy(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => ['nullable', 'integer', Rule::exists('users', 'id')],
        ]);

        $target = $this->resolveTarget($request, $validated['user_id'] ?? null);

        try {
            Cache::lock(AvatarResolver::lockKey($target), 10)->block(
                5,
                fn () => $this->avatars->delete($target),
            );
        } catch (LockTimeoutException) {
            return response()->json([
                'message' => 'Аватар сейчас изменяется другим запросом. Попробуйте позже.',
            ], 409);
        }

        return response()->json([
            'user_id' => $target->id,
            'avatar' => null,
        ]);
    }

    /**
     * POST /api/user/avatar/regenerate
     *
     * Принудительно пересоздаёт аватар по текущим ролям/полу. Свой — без
     * user_id, чужой — только администратору.
     */
    public function regenerate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => ['nullable', 'integer', Rule::exists('users', 'id')],
        ]);

        $target = $this->resolveTarget($request, $validated['user_id'] ?? null);
        $avatar = $this->resolver->regenerate($target, $target->userData?->gender);

        if ($avatar === null) {
            return response()->json([
                'message' => 'Не удалось пересоздать аватар.',
            ], 500);
        }

        return response()->json([
            'user_id' => $target->id,
            'avatar' => $avatar,
        ]);
    }

    /**
     * POST /api/user/avatar/regenerate-all
     *
     * Ставит в очередь пересоздание аватаров всех пользователей.
     * Только администратор.
     */
    public function regenerateAll(Request $request): JsonResponse
    {
        if (! $request->user()->hasRole('admin')) {
            abort(403, 'Forbidden');
        }

        $queued = 0;

        User::query()
            ->select('id')
            ->chunkById(50, function ($users) use (&$queued): void {
                RegenerateUserAvatarsJob::dispatch($users->pluck('id')->all());
                $queued += $users->count();
            });

        return response()->json([
            'queued' => true,
            'users' => $queued,
        ], 202);
    }

    /**
     * Аватар можно менять только себе; чужой — только администратору.
     */
    private function resolveTarget(Request $request, mixed $userId): User
    {
        $actor = $request->user();

        if ($userId === null || (int) $userId === $actor->id) {
            return $actor;
        }

        if (! $actor->hasRole('admin')) {
            abort(403, 'Forbidden');
        }

        return User::findOrFail((int) $userId);
    }
}
