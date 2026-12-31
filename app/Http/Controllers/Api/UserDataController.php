<?php

namespace App\Http\Controllers\Api;

use App\Application\Cities\DTOs\CityData;
use App\Files\AvatarResolver;
use App\Http\Controllers\Controller;
use App\Models\UserData;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class UserDataController extends Controller
{
    public function __construct(
        private readonly AvatarResolver $avatars,
    ) {}

    /**
     * GET /api/user-data
     * Просмотр профиля. Доступ: владелец или admin.
     */
    public function show(Request $request): JsonResponse
    {
        $userData = $this->resolveUserData($request);
        $this->authorizeView($request, $userData);

        return response()->json($this->transform($userData));
    }

    /**
     * POST /api/user-data
     * Создание своего профиля. Доступ: только владелец.
     */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->userData) {
            return response()->json([
                'message' => 'Профиль уже существует. Используйте PUT/PATCH для обновления.',
            ], 409);
        }

        $data = $this->validateData($request);
        $userData = $user->userData()->create($data);
        $userData->load('country.translations');

        return response()->json($this->transform($userData), 201);
    }

    /**
     * PUT /api/user-data
     * Обновление. Доступ: владелец или admin.
     * Если профиля нет — создаём (для владельца).
     */
    public function update(Request $request): JsonResponse
    {
        $user = $request->user();
        $userData = $user->userData;

        if (! $userData) {
            $data = $this->validateData($request);
            $userData = $user->userData()->create($data);
            $userData->load('country.translations');

            return response()->json($this->transform($userData), 201);
        }

        $this->authorizeView($request, $userData);

        $data = $this->validateData($request);
        $userData->update($data);
        $userData->load('country.translations');

        return response()->json($this->transform($userData->fresh()));
    }

    /**
     * DELETE /api/user-data
     * Удаление. Доступ: владелец или admin.
     */
    public function destroy(Request $request): JsonResponse
    {
        $userData = $this->resolveUserData($request);
        $this->authorizeView($request, $userData);

        $userData->delete();

        return response()->json(null, 204);
    }

    /**
     * Профиль текущего пользователя.
     * Если профиля нет — создает пустой.
     */
    private function resolveUserData(Request $request): UserData
    {
        $user = $request->user();

        $userData = $user->userData()
            ->with(['country.translations'])
            ->first();

        if (! $userData) {
            // Создаем пустой профиль, если его еще нет
            $userData = $user->userData()->create([]);
            // Связь country.translations здесь не нужна, так как страна null,
            // но для единообразия объекта можно оставить.
            $userData->load('country.translations');
        }

        return $userData;
    }

    /**
     * Владелец или admin.
     */
    private function authorizeView(Request $request, UserData $userData): void
    {
        $user = $request->user();

        $allowed = $user->id === $userData->user_id
            || $user->hasRole('admin');

        if (! $allowed) {
            abort(403, 'Forbidden');
        }
    }

    /**
     * Валидация строго под структуру таблицы user_data.
     */
    private function validateData(Request $request): array
    {
        $allowedSources = array_values(array_unique(array_merge(
            array_keys((array) config('geo.providers', [])),
            ['user'],
        )));

        $validator = Validator::make($request->all(), [
            // string('first_name')->nullable()
            'first_name' => ['nullable', 'string', 'max:255'],

            // string('last_name')->nullable()
            'last_name' => ['nullable', 'string', 'max:255'],

            // string('middle_name')->nullable()
            'middle_name' => ['nullable', 'string', 'max:255'],

            // unsignedSmallInteger('birth_year')->nullable()
            // unsignedSmallInteger max = 65535, но по логике ограничим разумным диапазоном
            'birth_year' => ['nullable', 'integer', 'min:1900', 'max:' . date('Y')],

            // enum('gender', ['male', 'female'])->nullable()
            'gender' => ['nullable', Rule::in(['male', 'female'])],

            // foreignId('country_id')->nullable()->constrained('countries')
            'country_id' => [
                'nullable',
                'integer',
                Rule::exists('countries', 'id')->whereNull('deleted_at'),
            ],
            // Единая JSON-схема города (docs/city-resolution-api-spec.md §2.2).
            'city' => ['nullable', 'array'],
            'city.name' => ['required_with:city', 'string', 'max:255'],
            'city.region' => ['nullable', 'string', 'max:255'],
            'city.country_code' => ['nullable', 'string', 'size:2', 'alpha'],
            'city.source' => ['required_with:city', 'string', Rule::in($allowedSources)],
            'city.source_id' => ['nullable', 'string', 'max:255'],
            'city.source_id_type' => ['nullable', 'string', 'max:50'],
            'city.lat' => ['nullable', 'numeric', 'between:-90,90'],
            'city.lon' => ['nullable', 'numeric', 'between:-180,180'],
            'city.status' => ['nullable', Rule::in([
                CityData::STATUS_VERIFIED,
                CityData::STATUS_UNVERIFIED,
                CityData::STATUS_MANUAL,
            ])],
            'city.raw' => ['nullable', 'string', 'max:255'],
            'city.resolved_at' => ['nullable', 'date'],

            'direction' => ['nullable', Rule::in(['ltr', 'rtl'])],
            // ==========================================
            // Валидация настроек (JSON)
            // ==========================================
            // Сам объект настроек (необязательный)
            'settings' => ['nullable', 'array'],

            // Глобальный поиск на десктопе. Отсутствие ключа = true
            // (дефолт добирает UserData::getSettingsAttribute()).
            'settings.use_global_search_on_desktops' => ['nullable', 'boolean'],

            // Группа настроек рукописного ввода
            'settings.ink' => ['nullable', 'array'],

            // Конкретные параметры рукописного ввода.
            // Диапазоны совпадают с Whiteboard.vue (PEN_LIMITS из pen.js):
            // толщина пера — дробная (R = penSize / 2), 0.2..20 px.
            'settings.ink.penSize' => ['nullable', 'numeric', 'min:0.2', 'max:20'],
            'settings.ink.eraserSize' => ['nullable', 'integer', 'min:1', 'max:200'],
            'settings.ink.bg' => ['nullable', 'string', Rule::in(['none', 'lined', 'grid', 'dots'])],
            'settings.ink.bgOpacity' => ['nullable', 'numeric', 'min:0', 'max:1'],
            'settings.ink.bgScale' => ['nullable', 'numeric', 'min:0.1', 'max:5'],
            'settings.ink.bgColor' => ['nullable', 'string', 'regex:/^#([a-fA-F0-9]{6}|[a-fA-F0-9]{3})$/i'],

            // Поведение пера (давление / сглаживание / стабилизатор)
            // boolean принимает true/false/1/0 — JSON от Whiteboard шлёт настоящие bool
            'settings.ink.pressureEnabled' => ['nullable', 'boolean'],
            // @deprecated Легаси-кривая давления: её ещё могут прислать старые
            // профили, новая модель — pscale (миграцию делает фронт).
            'settings.ink.minPressureWidth' => ['nullable', 'numeric', 'min:0.1', 'max:1'],
            'settings.ink.maxPressureWidth' => ['nullable', 'numeric', 'min:1', 'max:3'],
            'settings.ink.smoothingEnabled' => ['nullable', 'boolean'],
            // сглаживание 0..100 (эталон pen.js: smoothing); numeric — допускаем дробные
            'settings.ink.smoothing' => ['nullable', 'numeric', 'min:0', 'max:100'],
            // эталонная прибавка радиуса при полном давлении, px (pen.js: pscale)
            'settings.ink.pscale' => ['nullable', 'numeric', 'min:0', 'max:3'],
            // только перо: ладонь и мышь не пишут (settings.js: penOnly)
            'settings.ink.penOnly' => ['nullable', 'boolean'],
            // стабилизатор: целое 0..100 (слайдер шагает по 5); легаси-имя сглаживания
            'settings.ink.stabilizer' => ['nullable', 'integer', 'min:0', 'max:100'],
            // вытянутость пятна: расстояние между фокусами 2c, px (0 — круг; ≤ 2R и ≤ 3)
            'settings.ink.focal' => ['nullable', 'numeric', 'min:0', 'max:3'],
            // угол наклона эллипса пятна, градусы
            'settings.ink.penAngle' => ['nullable', 'numeric', 'min:0', 'max:180'],
            // жёсткость краёв пятна, % (100 — чёткий край, меньше — мягкое гало)
            'settings.ink.hardness' => ['nullable', 'numeric', 'min:0', 'max:100'],
            // учитывать наклон пера (tiltX/tiltY): раскрывает пятно и доворачивает угол
            'settings.ink.tiltEnabled' => ['nullable', 'boolean'],
        ]);

        $validator->after(function ($validator) use ($request): void {
            $city = $request->input('city');

            if (! is_array($city)) {
                return;
            }

            $source = $city['source'] ?? null;

            // Для ручного города (user) идентификатор провайдера не нужен.
            if ($source === 'user' || $source === null) {
                return;
            }

            if (blank($city['country_code'] ?? null)) {
                $validator->errors()->add('city.country_code', 'Для города из провайдера нужен код страны.');
            }

            if (blank($city['source_id'] ?? null)) {
                $validator->errors()->add('city.source_id', 'Для города из провайдера нужен source_id.');
            }

            if (blank($city['source_id_type'] ?? null)) {
                $validator->errors()->add('city.source_id_type', 'Для города из провайдера нужен source_id_type.');
            }
        });

        $data = $validator->validate();

        if (isset($data['city']) && is_array($data['city'])) {
            $city = $data['city'];

            if (($city['source'] ?? null) === 'user') {
                // Ручной ввод не привязан к внешнему идентификатору.
                $city['source_id'] = null;
                $city['source_id_type'] = 'manual';
                $city['status'] = $city['status'] ?? CityData::STATUS_UNVERIFIED;
            } else {
                $city['status'] = $city['status'] ?? CityData::STATUS_VERIFIED;
                $city['resolved_at'] = $city['resolved_at'] ?? now()->toISOString();
            }

            if (isset($city['country_code']) && is_string($city['country_code'])) {
                $city['country_code'] = strtoupper($city['country_code']);
            }

            $data['city'] = $city;
        }

        return $data;
    }

    /**
     * Формат ответа строго под поля таблицы.
     */
    private function transform(UserData $userData): array
    {
        return [
            'id' => $userData->id,
            'user_id' => $userData->user_id,
            'first_name' => $userData->first_name,
            'last_name' => $userData->last_name,
            'middle_name' => $userData->middle_name,
            'full_name' => $userData->full_name,
            'birth_year' => $userData->birth_year,
            'age' => $userData->age,
            'gender' => $userData->gender,
            'country_id' => $userData->country_id,
            'city' => $userData->city,
            'direction' => $userData->direction,
            'settings' => $userData->settings,
            'avatar' => $userData->user
                ? $this->avatars->resolve($userData->user, $userData->gender)
                : null,
            'country' => $userData->country ? [
                'id' => $userData->country->id,
                'iso2' => $userData->country->iso2,
                'iso3' => $userData->country->iso3,
                'name' => $userData->country->name,
            ] : null,
            'created_at' => $userData->created_at?->toISOString(),
            'updated_at' => $userData->updated_at?->toISOString(),
        ];
    }
}
