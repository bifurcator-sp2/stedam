<?php

declare(strict_types=1);

use App\Models\Country;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Cache::flush();
    config([
        'geo.providers.geonames.username' => 'test-username',
        'geo.default_provider' => 'geonames',
    ]);
});

function cityApiCountry(string $iso2, ?string $provider = null): Country
{
    return Country::create([
        'iso2' => $iso2,
        'iso3' => null,
        'city_provider' => $provider,
        'is_active' => true,
    ]);
}

function cityApiFiasSearchFixture(): array
{
    return [
        'addresses' => [
            [
                'object_id' => 999,
                'object_level_id' => 6,
                'object_guid' => 'village-guid',
                'full_name' => 'Республика Татарстан (Татарстан), деревня Казань',
                'hierarchy' => [
                    [
                        'object_type' => 'region',
                        'name' => 'Татарстан',
                        'object_level_id' => 1,
                        'object_id' => 169363,
                        'object_guid' => 'region-guid',
                        'full_name' => 'Республика Татарстан (Татарстан)',
                    ],
                    [
                        'object_type' => 'address_object',
                        'name' => 'Казань',
                        'object_level_id' => 6,
                        'object_id' => 999,
                        'object_guid' => 'village-guid',
                        'full_name' => 'деревня Казань',
                    ],
                ],
            ],
            [
                'object_id' => 169398,
                'object_level_id' => 5,
                'object_guid' => '93b3df57-4c89-44df-ac42-96f05e9cd3b9',
                'full_name' => 'Республика Татарстан (Татарстан), город Казань',
                'hierarchy' => [
                    [
                        'object_type' => 'region',
                        'name' => 'Татарстан',
                        'object_level_id' => 1,
                        'object_id' => 169363,
                        'object_guid' => 'region-guid',
                        'full_name' => 'Республика Татарстан (Татарстан)',
                    ],
                    [
                        'object_type' => 'address_object',
                        'name' => 'Казань',
                        'object_level_id' => 5,
                        'object_id' => 169398,
                        'object_guid' => '93b3df57-4c89-44df-ac42-96f05e9cd3b9',
                        'full_name' => 'город Казань',
                    ],
                ],
            ],
        ],
    ];
}

function cityApiGeoNamesSearchFixture(): array
{
    return [
        'totalResultsCount' => 2,
        'geonames' => [
            [
                'geonameId' => 1526384,
                'name' => 'Алматы',
                'toponymName' => 'Almaty',
                'countryCode' => 'KZ',
                'adminName1' => 'Алматы',
                'lat' => '43.25667',
                'lng' => '76.92861',
                'fcl' => 'P',
                'fcode' => 'PPLA',
                'population' => 2000000,
            ],
            [
                'geonameId' => 1526395,
                'name' => 'Алмалык',
                'toponymName' => 'Almalyk',
                'countryCode' => 'UZ',
                'adminName1' => 'Ташкентская область',
                'lat' => '40.84472',
                'lng' => '69.59833',
                'fcl' => 'P',
                'fcode' => 'PPL',
                'population' => 120000,
            ],
        ],
    ];
}

it('ищет города РФ через ФИАС и отдаёт универсальную схему', function () {
    Http::fake([
        'https://fias.nalog.ru/Home/GetSpasSettings*' => Http::response(['Token' => 'test-token'], 200),
        'https://fias-public-service.nalog.ru/api/spas/v2.0/SearchAddressItems*' => Http::response(cityApiFiasSearchFixture(), 200),
    ]);

    cityApiCountry('RU', 'fias');

    $this->getJson('/api/cities/search?country=ru&q='.urlencode('Казань'))
        ->assertOk()
        ->assertJsonPath('meta.provider', 'fias')
        ->assertJsonPath('meta.country_code', 'RU')
        ->assertJsonPath('meta.count', 1)
        ->assertJsonPath('data.0.name', 'Казань')
        ->assertJsonPath('data.0.region', 'Республика Татарстан (Татарстан)')
        ->assertJsonPath('data.0.country_code', 'RU')
        ->assertJsonPath('data.0.source', 'fias')
        ->assertJsonPath('data.0.source_id', '93b3df57-4c89-44df-ac42-96f05e9cd3b9')
        ->assertJsonPath('data.0.source_id_type', 'object_guid')
        ->assertJsonPath('data.0.lat', null)
        ->assertJsonPath('data.0.lon', null)
        ->assertJsonPath('data.0.status', 'verified')
        ->assertJsonPath('data.0.raw', 'Казань');

    Http::assertSent(function ($request): bool {
        return str_contains($request->url(), 'SearchAddressItems')
            && $request->hasHeader('master-token', 'test-token')
            && ($request['search_string'] ?? null) === 'Казань'
            && (int) ($request['address_type'] ?? 0) === 1;
    });
});

it('повторяет поиск ФИАС при 5xx и возвращает результат', function () {
    Http::fake([
        'https://fias.nalog.ru/Home/GetSpasSettings*' => Http::response(['Token' => 'test-token'], 200),
        'https://fias-public-service.nalog.ru/api/spas/v2.0/SearchAddressItems*' => Http::sequence()
            ->pushStatus(500)
            ->push(cityApiFiasSearchFixture(), 200),
    ]);

    cityApiCountry('RU', 'fias');

    $this->getJson('/api/cities/search?country=RU&q='.urlencode('Казань'))
        ->assertOk()
        ->assertJsonPath('data.0.name', 'Казань');

    // Токен + первая попытка поиска (500) + повторная попытка поиска.
    Http::assertSentCount(3);
});

it('распознаёт федеральный город как город уровня региона', function () {
    Http::fake([
        'https://fias.nalog.ru/Home/GetSpasSettings*' => Http::response(['Token' => 'test-token'], 200),
        'https://fias-public-service.nalog.ru/api/spas/v2.0/SearchAddressItems*' => Http::response([
            'addresses' => [
                [
                    'object_id' => 111,
                    'object_level_id' => 1,
                    'object_guid' => 'moscow-guid',
                    'full_name' => 'город Москва',
                    'hierarchy' => [
                        [
                            'object_type' => 'region',
                            'name' => 'Москва',
                            'object_level_id' => 1,
                            'object_id' => 111,
                            'object_guid' => 'moscow-guid',
                            'full_name' => 'город Москва',
                        ],
                    ],
                ],
            ],
        ], 200),
    ]);

    cityApiCountry('RU', 'fias');

    $this->getJson('/api/cities/search?country=RU&q='.urlencode('Москва'))
        ->assertOk()
        ->assertJsonPath('data.0.name', 'Москва')
        ->assertJsonPath('data.0.region', null)
        ->assertJsonPath('data.0.source_id', 'moscow-guid');
});

it('кэширует поиск городов на стороне бэкенда', function () {
    Http::fake([
        'https://fias.nalog.ru/Home/GetSpasSettings*' => Http::response(['Token' => 'test-token'], 200),
        'https://fias-public-service.nalog.ru/api/spas/v2.0/SearchAddressItems*' => Http::response(cityApiFiasSearchFixture(), 200),
    ]);

    cityApiCountry('RU', 'fias');

    $this->getJson('/api/cities/search?country=RU&q=Казань')->assertOk();
    $this->getJson('/api/cities/search?country=RU&q=Казань')->assertOk();

    // Один запрос токена + один запрос поиска: второй поиск взят из кэша.
    Http::assertSentCount(2);
});

it('ищет города стран СНГ через GeoNames', function () {
    Http::fake([
        'https://secure.geonames.org/searchJSON*' => Http::response(cityApiGeoNamesSearchFixture(), 200),
    ]);

    cityApiCountry('KZ', 'geonames');

    $this->getJson('/api/cities/search?country=KZ&q='.urlencode('Алматы'))
        ->assertOk()
        ->assertJsonPath('meta.provider', 'geonames')
        ->assertJsonPath('meta.country_code', 'KZ')
        ->assertJsonPath('meta.count', 2)
        ->assertJsonPath('data.0.name', 'Алматы')
        ->assertJsonPath('data.0.region', 'Алматы')
        ->assertJsonPath('data.0.country_code', 'KZ')
        ->assertJsonPath('data.0.source', 'geonames')
        ->assertJsonPath('data.0.source_id', '1526384')
        ->assertJsonPath('data.0.source_id_type', 'geoname_id')
        ->assertJsonPath('data.0.lat', 43.25667)
        ->assertJsonPath('data.0.lon', 76.92861)
        ->assertJsonPath('data.0.status', 'verified');

    Http::assertSent(function ($request): bool {
        return str_contains($request->url(), 'searchJSON')
            && ($request['country'] ?? null) === 'KZ'
            && ($request['featureClass'] ?? null) === 'P'
            && ($request['username'] ?? null) === 'test-username';
    });
});

it('использует провайдера по умолчанию, если у страны не указан city_provider', function () {
    Http::fake([
        'https://secure.geonames.org/searchJSON*' => Http::response(cityApiGeoNamesSearchFixture(), 200),
    ]);

    cityApiCountry('MD', null);

    $this->getJson('/api/cities/search?country=MD&q='.urlencode('Кишинёв'))
        ->assertOk()
        ->assertJsonPath('meta.provider', 'geonames');
});

it('отдаёт город по идентификатору провайдера', function () {
    Http::fake([
        'https://secure.geonames.org/getJSON*' => Http::response([
            'geonameId' => 1526384,
            'name' => 'Алматы',
            'toponymName' => 'Almaty',
            'countryCode' => 'KZ',
            'adminName1' => 'Алматы',
            'lat' => '43.25667',
            'lng' => '76.92861',
            'fcl' => 'P',
            'fcode' => 'PPLA',
        ], 200),
    ]);

    $this->getJson('/api/cities/geonames/1526384')
        ->assertOk()
        ->assertJsonPath('data.name', 'Алматы')
        ->assertJsonPath('data.source', 'geonames')
        ->assertJsonPath('data.source_id', '1526384')
        ->assertJsonPath('data.raw', null);
});

it('находит город ФИАС по object_guid', function () {
    Http::fake([
        'https://fias.nalog.ru/Home/GetSpasSettings*' => Http::response(['Token' => 'test-token'], 200),
        'https://fias-public-service.nalog.ru/api/spas/v2.0/GetAddressItemByGuid*' => Http::response([
            'addresses' => [cityApiFiasSearchFixture()['addresses'][1]],
        ], 200),
    ]);

    $this->getJson('/api/cities/fias/93b3df57-4c89-44df-ac42-96f05e9cd3b9')
        ->assertOk()
        ->assertJsonPath('data.name', 'Казань')
        ->assertJsonPath('data.source', 'fias')
        ->assertJsonPath('data.source_id', '93b3df57-4c89-44df-ac42-96f05e9cd3b9');
});

it('возвращает 422 на слишком короткий запрос и 404 на неизвестную страну', function () {
    $this->getJson('/api/cities/search?country=RU&q=К')
        ->assertUnprocessable();

    $this->getJson('/api/cities/search?country=ZZ&q=Москва')
        ->assertNotFound()
        ->assertJsonPath('code', 'country_not_found');
});

it('возвращает 503, если провайдер страны не настроен', function () {
    config(['geo.providers.geonames.username' => null]);

    cityApiCountry('KZ', 'geonames');

    $this->getJson('/api/cities/search?country=KZ&q=Алматы')
        ->assertStatus(503)
        ->assertJsonPath('code', 'city_provider_not_configured')
        ->assertJsonPath('provider', 'geonames');
});

it('возвращает 404 для неизвестного провайдера в маршруте города', function () {
    $this->getJson('/api/cities/unknown/123')
        ->assertNotFound()
        ->assertJsonPath('code', 'city_provider_not_found');
});
