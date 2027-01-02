<?php

declare(strict_types=1);

namespace App\Application\AI\DTO;

use App\Application\AI\Ports\ChatDriverInterface;

/**
 * Результат выбора провайдера и модели для задачи.
 */
final readonly class ResolvedLlmClient
{
    public function __construct(
        public string $provider,
        public string $model,
        public ChatDriverInterface $driver,
    ) {}
}
