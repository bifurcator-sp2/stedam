<?php

declare(strict_types=1);

namespace App\Infrastructure\Cities\Resolvers;

use App\Application\Cities\DTOs\CityData;
use App\Application\Cities\Exceptions\CityProviderException;
use App\Application\Cities\Exceptions\CityProviderNotConfiguredException;
use App\Application\Cities\Ports\CityResolverInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

/**
 * GeoNames: глобальный поиск населённых пунктов.
 *
 * Бесплатный username: https://www.geonames.org/login
 * Лимит: 30 000 кредитов в сутки и 2 000 в час на username.
 * Используем featureClass=P (населённые пункты) и сортируем по населению.
 */
final class GeoNamesCityResolver implements CityResolverInterface
{
    public const PROVIDER = 'geonames';

    private string $baseUrl;

    private ?string $username;

    private int $timeout;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(array $config)
    {
        $this->baseUrl = rtrim((string) ($config['base_url'] ?? 'https://secure.geonames.org'), '/');
        $username = $config['username'] ?? null;
        $this->username = is_string($username) && trim($username) !== '' ? trim($username) : null;
        $this->timeout = max(1, (int) ($config['timeout'] ?? 10));
    }

    public function provider(): string
    {
        return self::PROVIDER;
    }

    public function isConfigured(): bool
    {
        return $this->username !== null;
    }

    public function search(string $query, string $countryCode, int $limit = 10): array
    {
        $query = trim($query);

        if ($query === '') {
            return [];
        }

        $this->ensureConfigured();

        $json = $this->get('searchJSON', [
            'q' => $query,
            'country' => strtoupper($countryCode),
            'featureClass' => 'P',
            'maxRows' => max(1, $limit),
            'orderby' => 'population',
            'lang' => $this->language(),
            'username' => $this->username,
        ]);

        $rows = $json['geonames'] ?? [];

        if (! is_array($rows)) {
            return [];
        }

        $cities = [];
        $seen = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $geonameId = $row['geonameId'] ?? null;

            if ($geonameId === null || isset($seen[(string) $geonameId])) {
                continue;
            }

            $city = $this->mapRow($row, $query);

            if ($city === null) {
                continue;
            }

            $seen[(string) $geonameId] = true;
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

        $this->ensureConfigured();

        $json = $this->get('getJSON', [
            'geonameId' => $sourceId,
            'lang' => $this->language(),
            'username' => $this->username,
        ]);

        if (isset($json['fcl']) && $json['fcl'] !== 'P') {
            return null;
        }

        return $this->mapRow($json, null);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function mapRow(array $row, ?string $query): ?CityData
    {
        $name = $row['name'] ?? $row['toponymName'] ?? null;
        $geonameId = $row['geonameId'] ?? null;
        $countryCode = $row['countryCode'] ?? null;

        if (! is_string($name) || $name === ''
            || $geonameId === null
            || ! is_string($countryCode) || $countryCode === '') {
            return null;
        }

        return new CityData(
            name: $name,
            region: isset($row['adminName1']) && is_string($row['adminName1']) && $row['adminName1'] !== ''
                ? $row['adminName1']
                : null,
            countryCode: strtoupper($countryCode),
            source: self::PROVIDER,
            sourceId: (string) $geonameId,
            sourceIdType: 'geoname_id',
            lat: isset($row['lat']) && is_numeric($row['lat']) ? (float) $row['lat'] : null,
            lon: isset($row['lng']) && is_numeric($row['lng']) ? (float) $row['lng'] : null,
            raw: $query,
            resolvedAt: now()->toISOString(),
        );
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function get(string $endpoint, array $query): array
    {
        try {
            $response = Http::acceptJson()
                ->retry(2, 300, when: static fn (\Throwable $e): bool => $e instanceof ConnectionException
                    || ($e instanceof RequestException && $e->response->status() >= 500), throw: false)
                ->timeout($this->timeout)
                ->get($this->baseUrl.'/'.$endpoint, $query);
        } catch (ConnectionException $e) {
            throw new CityProviderException(
                self::PROVIDER,
                'Не удалось подключиться к GeoNames.',
                $e,
            );
        }

        if (! $response->successful()) {
            throw new CityProviderException(
                self::PROVIDER,
                'GeoNames вернул HTTP '.$response->status().'.',
            );
        }

        $json = $response->json();

        if (! is_array($json)) {
            throw new CityProviderException(
                self::PROVIDER,
                'GeoNames вернул некорректный ответ.',
            );
        }

        if (isset($json['status'])) {
            $message = is_array($json['status'])
                ? (string) ($json['status']['message'] ?? 'неизвестная ошибка')
                : 'неизвестная ошибка';

            throw new CityProviderException(
                self::PROVIDER,
                'GeoNames: '.$message,
            );
        }

        return $json;
    }

    private function ensureConfigured(): void
    {
        if ($this->username === null) {
            throw new CityProviderNotConfiguredException(
                self::PROVIDER,
                'Не задан username GeoNames (GEONAMES_USERNAME).',
            );
        }
    }

    private function language(): string
    {
        $locale = substr((string) app()->getLocale(), 0, 2);

        return in_array($locale, ['ru', 'en'], true) ? $locale : 'en';
    }
}
