<?php

declare(strict_types=1);

namespace App\Application\AI\DTO;

/**
 * Собирает usage одного вызова задачи. Задача добавляет ответы модели,
 * а ModelTaskRunner берёт итог для записи в реестр.
 */
final class UsageCollector
{
    private int $promptTokens = 0;

    private int $completionTokens = 0;

    private int $totalTokens = 0;

    private ?string $model = null;

    private bool $attempted = false;

    /** Отметить, что запрос к модели реально был отправлен. */
    public function markAttempted(): void
    {
        $this->attempted = true;
    }

    public function attempted(): bool
    {
        return $this->attempted;
    }

    public function add(ChatResponse $response): void
    {
        $this->promptTokens += max(0, $response->promptTokens);
        $this->completionTokens += max(0, $response->completionTokens);
        $this->totalTokens += max(0, $response->totalTokens);
        $this->model = $response->model !== '' ? $response->model : $this->model;
    }

    public function promptTokens(): int
    {
        return $this->promptTokens;
    }

    public function completionTokens(): int
    {
        return $this->completionTokens;
    }

    public function totalTokens(): int
    {
        return $this->totalTokens;
    }

    /**
     * Модель, которую сообщил сам провайдер в ответе (может быть точнее
     * алиаса из конфига). Null, если ответа ещё не было.
     */
    public function model(): ?string
    {
        return $this->model;
    }
}
