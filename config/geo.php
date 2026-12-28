<?php

declare(strict_types=1);

use App\Infrastructure\Cities\Resolvers\FiasCityResolver;
use App\Infrastructure\Cities\Resolvers\GeoNamesCityResolver;

return [
    /*
    |--------------------------------------------------------------------------
    | География: провайдеры городов
    |--------------------------------------------------------------------------
    |
    | Контракт: docs/city-resolution-api-spec.md.
    |
    | Для страны провайдер берётся из countries.city_provider. Если поле
    | пустое — используется провайдер по умолчанию.
    |
    */

    'default_provider' => env('CITY_DEFAULT_PROVIDER', 'geonames'),

    'search' => [
        'min_length' => (int) env('CITY_SEARCH_MIN_LENGTH', 2),
        'max_length' => (int) env('CITY_SEARCH_MAX_LENGTH', 100),
        'default_limit' => (int) env('CITY_SEARCH_DEFAULT_LIMIT', 10),
        'max_limit' => (int) env('CITY_SEARCH_MAX_LIMIT', 20),
        'cache_ttl' => (int) env('CITY_SEARCH_CACHE_TTL', 900),
    ],

    'providers' => [
        /*
         * ФИАС Public API (ФНС России). Только РФ.
         * Токен выдаётся публично, авторизация — заголовок master-token.
         */
        'fias' => [
            'label' => 'ФИАС (ФНС России)',
            'class' => FiasCityResolver::class,
            'base_url' => env('FIAS_BASE_URL', 'https://fias-public-service.nalog.ru/api/spas/v2.0'),
            'token_url' => env('FIAS_TOKEN_URL', 'https://fias.nalog.ru/Home/GetSpasSettings'),
            'token_request_url' => env('FIAS_TOKEN_REQUEST_URL', 'https://fias.nalog.ru/'),
            'token_cache_ttl' => (int) env('FIAS_TOKEN_CACHE_TTL', 1800),
            'timeout' => (int) env('FIAS_TIMEOUT', 10),
        ],

        /*
         * GeoNames. Бесплатный аккаунт: https://www.geonames.org/login
         * Лимит — 30 000 кредитов в сутки и 2 000 в час на username.
         */
        'geonames' => [
            'label' => 'GeoNames',
            'class' => GeoNamesCityResolver::class,
            'base_url' => env('GEONAMES_BASE_URL', 'https://secure.geonames.org'),
            'username' => env('GEONAMES_USERNAME'),
            'timeout' => (int) env('GEONAMES_TIMEOUT', 10),
        ],
    ],
];
