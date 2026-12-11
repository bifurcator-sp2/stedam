<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * Генерация пары VAPID-ключей (P-256 / ES256) для WebPush.
 *
 *   php artisan webpush:vapid
 *
 * Печатает готовые строки для .env (+ APP_URL в `subject`). Ключи
 * долговременные: одна пара на всё приложение, менять только осознанно
 * (после смены все старые push-подписки станут невалидными и их надо
 * будет переоформить на клиентах).
 */
final class GenerateVapidKeysCommand extends Command
{
    protected $signature = 'webpush:vapid {--subject= : mailto: или https:// в поле sub (по умолчанию https APP_URL, иначе admin@stedam.ru)}';

    protected $description = 'Сгенерировать пару VAPID-ключей для браузерных push-уведомлений';

    public function handle(): int
    {
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);

        if ($key === false) {
            $this->error('Не удалось сгенерировать EC-ключ.');

            return self::FAILURE;
        }

        $details = openssl_pkey_get_details($key);

        // OpenSSL может отдать координаты/скаляр без ведущих нулей.
        // Для uncompressed point и SEC1 нужны ровно 32 байта на компонент.
        $pad32 = static fn (string $value): string => str_pad($value, 32, "\x00", STR_PAD_LEFT);

        $publicPoint = "\x04".$pad32($details['ec']['x']).$pad32($details['ec']['y']);
        $private = $pad32($details['ec']['d']);

        // sub обязан быть mailto: или https:-адресом. APP_URL вида
        // http://*.localhost для этого не годится (Apple APNs отвергает
        // localhost-домены), поэтому для не-HTTPS окружений берём реальный
        // домен проекта. На проде APP_URL — https, он и используется.
        $appUrl = (string) config('app.url', '');
        $defaultSubject = str_starts_with($appUrl, 'https://')
            ? $appUrl
            : 'mailto:admin@stedam.ru';

        $subject = (string) ($this->option('subject') ?: $defaultSubject);

        $this->line('PUSH_VAPID_PUBLIC_KEY='.self::b64url($publicPoint));
        $this->line('PUSH_VAPID_PRIVATE_KEY='.self::b64url($private));
        $this->line('PUSH_VAPID_SUBJECT='.$subject);
        $this->newLine();
        $this->comment('Скопируйте строки в .env и выполните: php artisan config:clear');

        return self::SUCCESS;
    }

    private static function b64url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
