<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Notifications\LoginCodeNotification;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class LoginCodeController extends Controller
{
    /**
     * Отправляет одноразовый 6-значный код на email.
     */
    public function requestCode(Request $request): JsonResponse
    {
        $request->validate(['email' => ['required', 'email']]);

        $email = (string) $request->input('email');
        $wildcard = (string) config('registration.wildcard', '');

        // С включённым мастер-кодом письма не отправляем, но фронт
        // получает обычный успешный ответ — внешне ничего не меняется.
        if ($wildcard !== '') {
            return response()->json(['message' => 'Код отправлен.']);
        }

        // Если пользователя нет — создаём временный экземпляр в памяти:
        // notify() работает и для несохранённой модели.
        $user = User::where('email', $email)->first()
            ?? new User(['email' => $email]);

        $code = (string) random_int(100000, 999999);

        Cache::put("login_code_{$email}", $code, now()->addMinutes(15));

        $user->notify(new LoginCodeNotification($code));

        return response()->json(['message' => 'Код отправлен.']);
    }

    /**
     * Проверяет код и логинит пользователя.
     *
     * Код пришёл на email, значит владение ящиком доказано: если email ещё
     * не подтверждён — подтверждаем его здесь же.
     */
    public function login(Request $request): JsonResponse
    {
        $request->validate([
            'email' => ['required', 'email'],
            'code' => ['required', 'string'],
        ]);

        $email = (string) $request->input('email');
        $code = (string) $request->input('code');
        $wildcard = (string) config('registration.wildcard', '');

        if ($wildcard !== '') {
            // Мастер-код: письмо не отправлялось, поэтому обычный кэш
            // игнорируем и принимаем только значение из .env.
            // hash_equals — чтобы сравнение не зависело от времени.
            if (! hash_equals($wildcard, $code)) {
                abort(422, 'Неверный или истекший код.');
            }
        } else {
            $cachedCode = Cache::get("login_code_{$email}");

            // hash_equals — чтобы сравнение не зависело от времени.
            if (! is_string($cachedCode) || ! hash_equals($cachedCode, $code)) {
                abort(422, 'Неверный или истекший код.');
            }

            // Код одноразовый: удаляем до входа, чтобы его нельзя было повторить.
            Cache::forget("login_code_{$email}");
        }

        $user = User::where('email', $email)->first();

        if (! $user) {
            $user = User::create([
                'email' => $email,
                'name' => explode('@', $email)[0],
                'password' => Hash::make(Str::random(16)),
            ]);
        }

        if (! $user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
            event(new Verified($user));
        }

        Auth::login($user);
        $request->session()->regenerate();

        return response()->json(['message' => 'Успешный вход']);
    }
}
