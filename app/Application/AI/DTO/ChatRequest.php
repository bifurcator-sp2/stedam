<?php

declare(strict_types=1);

namespace App\Application\AI\DTO;

/**
 * Провайдер-независимый запрос к чат-модели.
 *
 * messages — в формате OpenAI Chat Completions (role/content), включая
 * image_url с data-URI. Конкретный драйвер сам решает, как упаковать это
 * в свой протокол.
 */
final readonly class ChatRequest
{
    /**
     * @param  array<int, array<string, mixed>>  $messages
     */
    public function __construct(
        public array $messages,
        public float $temperature = 0.0,
        public ?int $maxTokens = null,
        public bool $json = true,
    ) {}
}
