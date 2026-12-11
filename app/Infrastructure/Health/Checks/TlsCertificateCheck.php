<?php

declare(strict_types=1);

namespace App\Infrastructure\Health\Checks;

use App\Domain\Health\HealthCheck;
use App\Domain\Health\HealthCheckResult;
use Throwable;

/**
 * Срок действия TLS-сертификата публичного URL.
 *
 * Для http:// (локальная разработка) проверка пропускается.
 */
final readonly class TlsCertificateCheck implements HealthCheck
{
    /**
     * @param  array<string, mixed>  $options
     */
    public function __construct(private array $options = []) {}

    public function run(): HealthCheckResult
    {
        $url = $this->options['url'] ?? config('app.url');

        if (! is_string($url) || $url === '') {
            return HealthCheckResult::ok('URL для TLS-проверки не задан (пропущено)');
        }

        $scheme = parse_url($url, PHP_URL_SCHEME);
        $host = parse_url($url, PHP_URL_HOST);

        if ($scheme !== 'https' || ! is_string($host) || $host === '') {
            return HealthCheckResult::ok('Не HTTPS — TLS-проверка пропущена', ['url' => $url]);
        }

        $warningDays = (int) ($this->options['warning_days'] ?? 14);
        $criticalDays = (int) ($this->options['critical_days'] ?? 3);
        $timeout = max(1, (int) ($this->options['timeout'] ?? 5));

        $context = stream_context_create([
            'ssl' => [
                'capture_peer_cert' => true,
                'verify_peer' => true,
                'verify_peer_name' => true,
                'peer_name' => $host,
            ],
        ]);

        $errno = 0;
        $errstr = '';

        try {
            $socket = @stream_socket_client(
                "ssl://{$host}:443",
                $errno,
                $errstr,
                $timeout,
                STREAM_CLIENT_CONNECT,
                $context,
            );
        } catch (Throwable $e) {
            return HealthCheckResult::critical("TLS {$host}: {$e->getMessage()}", ['host' => $host]);
        }

        if ($socket === false) {
            $message = "TLS {$host}: ".($errstr !== '' ? $errstr : 'не удалось подключиться');

            // Ошибка проверки сертификата — critical; сетевой таймаут/блокировка
            // (например, hairpin NAT из контейнера) — warning, чтобы не было
            // ложного critical.
            return str_contains(strtolower($errstr), 'certificate')
                ? HealthCheckResult::critical($message, ['host' => $host, 'errno' => $errno])
                : HealthCheckResult::warning($message, ['host' => $host, 'errno' => $errno]);
        }

        $params = stream_context_get_params($socket);
        fclose($socket);

        $certificate = $params['options']['ssl']['peer_certificate'] ?? null;

        if ($certificate === null) {
            return HealthCheckResult::warning("TLS {$host}: сертификат не получен", ['host' => $host]);
        }

        $parsed = openssl_x509_parse($certificate);
        $validTo = $parsed['validTo_time_t'] ?? null;

        if (! is_int($validTo)) {
            return HealthCheckResult::warning("TLS {$host}: не удалось разобрать срок действия", ['host' => $host]);
        }

        $daysLeft = (int) floor(($validTo - time()) / 86400);
        $context = [
            'host' => $host,
            'valid_to' => gmdate('c', $validTo),
            'days_left' => $daysLeft,
        ];

        if ($daysLeft <= $criticalDays) {
            return HealthCheckResult::critical("Сертификат {$host} истекает через {$daysLeft} дн.", $context);
        }

        if ($daysLeft <= $warningDays) {
            return HealthCheckResult::warning("Сертификат {$host} истекает через {$daysLeft} дн.", $context);
        }

        return HealthCheckResult::ok("Сертификат {$host}: {$daysLeft} дн.", $context);
    }
}
