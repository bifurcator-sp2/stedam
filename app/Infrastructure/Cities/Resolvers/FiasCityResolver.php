<?php

declare(strict_types=1);

namespace App\Infrastructure\Cities\Resolvers;

use App\Application\Cities\DTOs\CityData;
use App\Application\Cities\Exceptions\CityProviderException;
use App\Application\Cities\Ports\CityResolverInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * ФИАС Public API (ФНС России). Поддерживает только Россию.
 *
 * Особенности ответа SearchAddressItems:
 *  - город — объект уровня 5 (object_level_id), а Москва, Санкт-Петербург,
 *    Севастополь и Байконур — объекты уровня региона (1) с full_name «город ...»;
 *  - координаты и timezone не отдаются;
 *  - идентификатор города для сохранения — object_guid.
 */
final class FiasCityResolver implements CityResolverInterface
{
    public const PROVIDER = 'fias';

    private const TOKEN_CACHE_KEY = 'geo:fias:token';

    private string $baseUrl;

    private string $tokenUrl;

    private string $tokenRequestUrl;

    private int $tokenCacheTtl;

    private int $timeout;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(array $config)
    {
        $this->baseUrl = rtrim((string) ($config['base_url'] ?? ''), '/');
        $this->tokenUrl = (string) ($config['token_url'] ?? '');
        $this->tokenRequestUrl = (string) ($config['token_request_url'] ?? 'https://fias.nalog.ru/');
        $this->tokenCacheTtl = max(1, (int) ($config['token_cache_ttl'] ?? 1800));
        $this->timeout = max(1, (int) ($config['timeout'] ?? 10));
    }

    public function provider(): string
    {
        return self::PROVIDER;
    }

    public function isConfigured(): bool
    {
        return $this->baseUrl !== '' && $this->tokenUrl !== '';
    }

    public function search(string $query, string $countryCode, int $limit = 10): array
    {
        $query = trim($query);

        if ($query === '' || strtoupper($countryCode) !== 'RU') {
            return [];
        }

        $params = [
            'search_string' => $query,
            'address_type' => 1,
        ];

        $json = $this->request('SearchAddressItems', $params);
        $addresses = $json['addresses'] ?? [];

        if (! is_array($addresses)) {
            return [];
        }

        $cities = [];
        $seen = [];

        foreach ($addresses as $address) {
            if (! is_array($address)) {
                continue;
            }

            $city = $this->mapAddress($address, $query);

            if ($city === null || $city->sourceId === null || isset($seen[$city->sourceId])) {
                continue;
            }

            $seen[$city->sourceId] = true;
            $cities[] = $city;

            if (count($cities) >= max(1, $limit)) {
                break;
            }
        }

        return $cities;
    }

    public function find(string $sourceId): ?CityData
    {
        $sourceId = trim($sourceId);

        if ($sourceId === '') {
            return null;
        }

        $params = [
            'object_guid' => $sourceId,
            'address_type' => 1,
        ];

        $json = $this->request('GetAddressItemByGuid', $params);
        $address = $json['addresses'][0] ?? null;

        return is_array($address) ? $this->mapAddress($address, null) : null;
    }

    /**
     * @param  array<string, mixed>  $address
     */
    private function mapAddress(array $address, ?string $query): ?CityData
    {
        if (! $this->isCityObject($address)) {
            return null;
        }

        $cityNode = null;
        $regionNode = null;

        foreach ((array) ($address['hierarchy'] ?? []) as $node) {
            if (! is_array($node)) {
                continue;
            }

            $nodeId = (string) ($node['object_id'] ?? '');
            if ($nodeId !== '' && $nodeId === (string) ($address['object_id'] ?? '')) {
                $cityNode = $node;
            }

            if ((int) ($node['object_level_id'] ?? 0) === 1) {
                $regionNode = $node;
            }
        }

        $name = $cityNode['name'] ?? null;

        if (! is_string($name) || $name === '') {
            return null;
        }

        $guid = $address['object_guid'] ?? null;

        if (! is_string($guid) || $guid === '') {
            return null;
        }

        $region = null;

        if (is_array($regionNode)) {
            $regionName = $regionNode['full_name'] ?? $regionNode['name'] ?? null;

            // Федеральный город сам является регионом — не дублируем его.
            if (is_string($regionName) && $regionName !== ''
                && (string) ($regionNode['object_id'] ?? '') !== (string) ($address['object_id'] ?? '')) {
                $region = $regionName;
            }
        }

        return new CityData(
            name: $name,
            region: $region,
            countryCode: 'RU',
            source: self::PROVIDER,
            sourceId: $guid,
            sourceIdType: 'object_guid',
            lat: null,
            lon: null,
            raw: $query,
            resolvedAt: now()->toISOString(),
        );
    }

    /**
     * @param  array<string, mixed>  $address
     */
    private function isCityObject(array $address): bool
    {
        $level = (int) ($address['object_level_id'] ?? 0);

        if ($level === 5) {
            return true;
        }

        // Москва, Санкт-Петербург, Севастополь, Байконур — города уровня региона.
        return $level === 1
            && Str::startsWith(Str::lower((string) ($address['full_name'] ?? '')), 'город ');
    }

    /**
     * Запрос с токеном и одним повтором при его истечении (401/403).
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function request(string $endpoint, array $params): array
    {
        $response = $this->send($endpoint, $params, $this->token());

        if (in_array($response->status(), [401, 403], true)) {
            Cache::forget(self::TOKEN_CACHE_KEY);
            $response = $this->send($endpoint, $params, $this->token());
        }

        return $this->decode($response);
    }

    /**
     * Повторяем только сетевые ошибки и 5xx: ФИАС периодически отвечает 500
     * на первый запрос (см. также README неофициального клиента ФИАС).
     *
     * @return callable(\Throwable, mixed, mixed): bool
     */
    private static function shouldRetry(): callable
    {
        return static fn (\Throwable $e): bool => $e instanceof ConnectionException
            || ($e instanceof RequestException && $e->response->status() >= 500);
    }

    private function token(): string
    {
        return Cache::remember(
            self::TOKEN_CACHE_KEY,
            now()->addSeconds($this->tokenCacheTtl),
            function (): string {
                try {
                    $response = Http::acceptJson()
                        ->retry(2, 300, when: self::shouldRetry(), throw: false)
                        ->timeout($this->timeout)
                        ->get($this->tokenUrl, ['url' => $this->tokenRequestUrl]);
                } catch (ConnectionException $e) {
                    throw new CityProviderException(
                        self::PROVIDER,
                        'Не удалось подключиться к сервису ФИАС для получения токена.',
                        $e,
                    );
                }

                if (! $response->successful()) {
                    throw new CityProviderException(
                        self::PROVIDER,
                        'ФИАС вернул HTTP '.$response->status().' при получении токена.',
                    );
                }

                $token = $response->json('Token');

                if (! is_string($token) || $token === '') {
                    throw new CityProviderException(
                        self::PROVIDER,
                        'ФИАС не вернул токен.',
                    );
                }

                return $token;
            },
        );
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function send(string $endpoint, array $params, string $token): Response
    {
        try {
            return Http::acceptJson()
                ->retry(2, 300, when: self::shouldRetry(), throw: false)
                ->withHeaders(['master-token' => $token])
                ->timeout($this->timeout)
                ->get(rtrim($this->baseUrl, '/').'/'.$endpoint, $params);
        } catch (ConnectionException $e) {
            throw new CityProviderException(
                self::PROVIDER,
                'Не удалось подключиться к сервису ФИАС.',
                $e,
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(Response $response): array
    {
        if (! $response->successful()) {
            throw new CityProviderException(
                self::PROVIDER,
                'ФИАС вернул HTTP '.$response->status().'.',
            );
        }

        $json = $response->json();

        if (! is_array($json)) {
            throw new CityProviderException(
                self::PROVIDER,
                'ФИАС вернул некорректный ответ.',
            );
        }

        return $json;
    }
}
