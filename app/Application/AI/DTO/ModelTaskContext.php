<?php

declare(strict_types=1);

namespace App\Application\AI\DTO;

/**
 * Контекст задачи, которая обращается к модели. Попадает в реестр llm_usages.
 */
final readonly class ModelTaskContext
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public string $task,
        public string $provider,
        public string $model,
        public ?string $object = null,
        public ?string $objectId = null,
        public array $meta = [],
    ) {}
}
