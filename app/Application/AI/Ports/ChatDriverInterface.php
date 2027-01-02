<?php

declare(strict_types=1);

namespace App\Application\AI\Ports;

use App\Application\AI\DTO\ChatRequest;
use App\Application\AI\DTO\ChatResponse;

/**
 * Транспортный драйвер чат-модели. Отвечает только за протокол:
 * запрос, авторизация, форматирование изображения, извлечение usage.
 * Промпты и разбор предметного ответа живут в задачах.
 */
interface ChatDriverInterface
{
    public function chat(ChatRequest $request): ChatResponse;
}
