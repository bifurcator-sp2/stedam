<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserData extends Model
{
    protected $table = 'user_data';

    protected $fillable = [
        'user_id',
        'first_name',
        'last_name',
        'middle_name',
        'birth_year',
        'gender',
        'country_id',
        'city',
        'direction',
        'settings',
    ];

    protected $casts = [
        'birth_year' => 'integer',
        'direction' => 'string',
        'settings'   => 'array',
        'city'       => 'array',
    ];

    /**
     * Значения настроек профиля по умолчанию (user_data.settings).
     *
     * @var array<string, mixed>
     */
    public const DEFAULT_SETTINGS = [
        'use_global_search_on_desktops' => true,
    ];

    /**
     * settings — JSON-настройки профиля с добором значений по умолчанию.
     *
     * Колонка nullable, поэтому отсутствующий ключ трактуется как дефолт:
     * глобальный поиск на десктопе включён, пока пользователь явно не сохранил false.
     *
     * @return array<string, mixed>
     */
    public function getSettingsAttribute(mixed $value): array
    {
        $settings = is_string($value)
            ? json_decode($value, true)
            : $value;

        $settings = array_merge(
            self::DEFAULT_SETTINGS,
            is_array($settings) ? $settings : [],
        );

        // null/невалидные значения из старых записей трактуем как дефолт.
        $settings['use_global_search_on_desktops'] = filter_var(
            $settings['use_global_search_on_desktops'] ?? true,
            FILTER_VALIDATE_BOOLEAN,
            FILTER_NULL_ON_FAILURE,
        ) ?? self::DEFAULT_SETTINGS['use_global_search_on_desktops'];

        return $settings;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function country(): BelongsTo
    {
        return $this->belongsTo(Country::class);
    }

    /**
     * Название города для отображения (универсальная схема city.name).
     *
     * Строковый fallback оставлен для записей, сохранённых до перехода
     * на JSON-схему.
     */
    public function getCityNameAttribute(): ?string
    {
        $city = $this->city;

        if (is_string($city)) {
            return $city !== '' ? $city : null;
        }

        if (is_array($city) && isset($city['name']) && is_string($city['name']) && $city['name'] !== '') {
            return $city['name'];
        }

        return null;
    }

    /**
     * Полное ФИО.
     */
    public function getFullNameAttribute(): ?string
    {
        $parts = array_filter([
            $this->last_name,
            $this->first_name,
            $this->middle_name,
        ]);

        return $parts ? implode(' ', $parts) : null;
    }

    /**
     * Возраст по году рождения.
     */
    public function getAgeAttribute(): ?int
    {
        return $this->birth_year
            ? now()->year - $this->birth_year
            : null;
    }
}
