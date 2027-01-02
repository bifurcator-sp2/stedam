<?php

declare(strict_types=1);

namespace App\Infrastructure\CourseImport\Documents;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Загрузка внешних картинок из HTML с базовой защитой от SSRF:
 * только http(s), только публичные IP, без редиректов, с лимитом размера.
 */
final class RemoteImageFetcher
{
    public function fetch(string $url): ?string
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = (string) parse_url($url, PHP_URL_HOST);

        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            return null;
        }

        if ($this->isBlockedHostname($host)) {
            return null;
        }

        $addresses = $this->resolveAddresses($host);

        if ($addresses === []) {
            return null;
        }

        foreach ($addresses as $address) {
            if (! $this->isPublicAddress($address)) {
                return null;
            }
        }

        $maxBytes = (int) config('course_import.images.fetch.max_bytes', 5242880);

        try {
            $response = Http::withOptions([
                'allow_redirects' => false,
                'timeout' => (int) config('course_import.images.fetch.timeout_seconds', 10),
                'connect_timeout' => (int) config('course_import.images.fetch.connect_timeout_seconds', 5),
            ])
                ->withHeaders(['Accept' => 'image/*'])
                ->get($url);
        } catch (Throwable) {
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $body = $response->body();

        if ($body === '' || strlen($body) > $maxBytes) {
            return null;
        }

        return $body;
    }

    private function isBlockedHostname(string $host): bool
    {
        $host = strtolower(rtrim($host, '.'));

        return $host === 'localhost'
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.internal');
    }

    /**
     * @return list<string>
     */
    private function resolveAddresses(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }

        $addresses = [];

        $ipv4 = @gethostbynamel($host);

        if (is_array($ipv4)) {
            $addresses = array_merge($addresses, $ipv4);
        }

        $ipv6 = @dns_get_record($host, DNS_AAAA);

        if (is_array($ipv6)) {
            foreach ($ipv6 as $record) {
                if (is_array($record) && is_string($record['ipv6'] ?? null)) {
                    $addresses[] = $record['ipv6'];
                }
            }
        }

        return array_values(array_unique($addresses));
    }

    private function isPublicAddress(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        return filter_var(
            $address,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
        ) !== false;
    }
}
