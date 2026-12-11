<?php

declare(strict_types=1);

namespace App\Infrastructure\Health\Checks;

use App\Domain\Health\HealthCheck;
use App\Domain\Health\HealthCheckResult;

/**
 * TCP-проверка SMTP: подключаемся, читаем 220-баннер, закрываемся.
 * Письма не отправляем и пароль не используем.
 */
final readonly class MailSmtpCheck implements HealthCheck
{
    /**
     * @param  array<string, mixed>  $options
     */
    public function __construct(private array $options = []) {}

    public function run(): HealthCheckResult
    {
        $mailer = (string) config('mail.default');
        $config = config("mail.mailers.{$mailer}");

        if (! is_array($config) || ($config['transport'] ?? null) !== 'smtp') {
            return HealthCheckResult::ok("Mailer «{$mailer}» не SMTP (проверка пропущена)", [
                'mailer' => $mailer,
            ]);
        }

        $host = (string) ($config['host'] ?? '');
        $port = (int) ($config['port'] ?? 25);
        $scheme = (string) ($config['scheme'] ?? '');
        $timeout = max(1, (int) ($this->options['timeout'] ?? 5));

        if ($host === '' || $port <= 0) {
            return HealthCheckResult::critical('SMTP host/port не настроены', [
                'mailer' => $mailer,
            ]);
        }

        $prefix = $scheme === 'smtps' || $port === 465 ? 'ssl://' : '';
        $errno = 0;
        $errstr = '';

        $socket = @stream_socket_client(
            $prefix.$host.':'.$port,
            $errno,
            $errstr,
            $timeout,
            STREAM_CLIENT_CONNECT,
        );

        if ($socket === false) {
            return HealthCheckResult::critical(
                "SMTP {$host}:{$port} недоступен: {$errstr} ({$errno})",
                ['mailer' => $mailer, 'host' => $host, 'port' => $port],
            );
        }

        stream_set_timeout($socket, $timeout);
        $banner = fgets($socket, 512);
        fclose($socket);

        if ($banner === false) {
            return HealthCheckResult::warning('SMTP подключился, но не прислал баннер', [
                'mailer' => $mailer,
                'host' => $host,
                'port' => $port,
            ]);
        }

        $banner = trim($banner);

        return str_starts_with($banner, '220')
            ? HealthCheckResult::ok("SMTP {$host}:{$port} — 220", ['mailer' => $mailer, 'banner' => $banner])
            : HealthCheckResult::warning("SMTP {$host}:{$port} — неожиданный баннер: {$banner}", [
                'mailer' => $mailer,
                'banner' => $banner,
            ]);
    }
}
