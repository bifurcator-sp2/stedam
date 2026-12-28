<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\Cities\CityResolverFactory;
use App\Application\Cities\DTOs\CityData;
use App\Application\Cities\Exceptions\CityProviderException;
use App\Application\Cities\Exceptions\CityProviderNotConfiguredException;
use App\Application\Cities\Ports\CityResolverInterface;
use App\Http\Controllers\Controller;
use App\Models\Country;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Универсальный API городов (docs/city-resolution-api-spec.md §5).
 *
 * Фронт не знает, какой провайдер используется для страны: контроллер
 * выбирает его через Country.city_provider и CityResolverFactory.
 */
final class CityController extends Controller
{
    public function __construct(private readonly CityResolverFactory $factory) {}

    /**
     * GET /api/cities/search?country=RU&q=Казань&limit=10
     */
    public function search(Request $request): JsonResponse
    {
        $minLength = max(1, (int) config('geo.search.min_length', 2));
        $maxLength = max($minLength, (int) config('geo.search.max_length', 100));
        $maxLimit = max(1, (int) config('geo.search.max_limit', 20));

        $request->merge([
            'country' => Str::upper(trim((string) $request->input('country'))),
            'q' => trim((string) $request->input('q')),
        ]);

        $validated = $request->validate([
            'country' => ['required', 'string', 'size:2', 'alpha'],
            'q' => ['required', 'string', "min:{$minLength}", "max:{$maxLength}"],
            'limit' => ['nullable', 'integer', 'min:1', "max:{$maxLimit}"],
        ]);

        $country = Country::query()
            ->where('iso2', $validated['country'])
            ->where('is_active', true)
            ->first();

        if (! $country) {
            return response()->json([
                'message' => 'Страна не найдена или отключена.',
                'code' => 'country_not_found',
            ], 404);
        }

        $limit = (int) ($validated['limit'] ?? min(
            max(1, (int) config('geo.search.default_limit', 10)),
            $maxLimit,
        ));

        try {
            $resolver = $this->factory->forCountry($country);
            $cities = $this->searchWithCache($resolver, $country, $validated['q'], $limit);
        } catch (CityProviderNotConfiguredException $e) {
            report($e);

            return $this->providerError($e, true);
        } catch (CityProviderException $e) {
            report($e);

            return $this->providerError($e, false);
        }

        return response()->json([
            'data' => $cities,
            'meta' => [
                'country_code' => $country->iso2,
                'provider' => $resolver->provider(),
                'query' => $validated['q'],
                'limit' => $limit,
                'count' => count($cities),
            ],
        ]);
    }

    /**
     * GET /api/cities/{provider}/{cityId}
     *
     * Нужен, чтобы обновить отображаемое название по сохранённым
     * city.source + city.source_id либо показать город по ссылке.
     */
    public function show(string $provider, string $cityId): JsonResponse
    {
        if (! $this->factory->hasProvider($provider)) {
            return response()->json([
                'message' => 'Провайдер городов не найден.',
                'code' => 'city_provider_not_found',
            ], 404);
        }

        try {
            $resolver = $this->factory->make($provider);
            $city = $resolver->find($cityId);
        } catch (CityProviderNotConfiguredException $e) {
            report($e);

            return $this->providerError($e, true);
        } catch (CityProviderException $e) {
            report($e);

            return $this->providerError($e, false);
        }

        if (! $city) {
            return response()->json([
                'message' => 'Город не найден.',
                'code' => 'city_not_found',
            ], 404);
        }

        return response()->json(['data' => $city->toArray()]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function searchWithCache(
        CityResolverInterface $resolver,
        Country $country,
        string $query,
        int $limit,
    ): array {
        $ttl = (int) config('geo.search.cache_ttl', 900);

        $fetch = fn (): array => array_map(
            static fn (CityData $city): array => $city->toArray(),
            $resolver->search($query, $country->iso2, $limit),
        );

        if ($ttl <= 0) {
            return $fetch();
        }

        $key = 'geo:cities:search:'.sha1(implode('|', [
            $resolver->provider(),
            $country->iso2,
            app()->getLocale(),
            Str::lower($query),
            $limit,
        ]));

        /** @var list<array<string, mixed>> $cities */
        $cities = Cache::remember($key, now()->addSeconds($ttl), $fetch);

        return $cities;
    }

    private function providerError(CityProviderException $e, bool $notConfigured): JsonResponse
    {
        return response()->json([
            'message' => $notConfigured
                ? 'Провайдер городов для этой страны не настроен.'
                : 'Не удалось получить данные о городах. Попробуйте позже.',
            'code' => $notConfigured ? 'city_provider_not_configured' : 'city_provider_error',
            'provider' => $e->provider,
        ], $notConfigured ? 503 : 502);
    }
}
