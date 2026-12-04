<?php

declare(strict_types=1);

namespace App\Domain\Shared\Exceptions;

use DomainException;

/**
 * Конфликт, при котором клиент должен уйти на другой маршрут.
 *
 * Универсальное доменное исключение: любой контекст может бросить его,
 * чтобы вернуть пустой 409 Conflict с заголовком `X-Redirect-To: <to>`.
 * Тело ответа пустое — редирект делает сам фронт (Nuxt-роутер),
 * читая заголовок. `to` — путь для клиентского роутера (например,
 * `/courses/42`), а не абсолютный URL бэкенда.
 *
 * HTTP-маппинг — bootstrap/app.php (render).
 */
final class RedirectConflict extends DomainException
{
    public function __construct(
        public readonly string $to,
        string $message = 'Redirect required',
    ) {
        if ($to === '') {
            throw new \InvalidArgumentException('Redirect target path must not be empty');
        }

        parent::__construct($message);
    }
}
