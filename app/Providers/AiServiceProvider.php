<?php

declare(strict_types=1);

namespace App\Providers;

use App\Application\AI\Ports\LlmUsageRepositoryInterface;
use App\Application\AI\Services\ModelTaskRunner;
use App\Infrastructure\AI\LlmManager;
use App\Infrastructure\AI\Persistence\EloquentLlmUsageRepository;
use Illuminate\Support\ServiceProvider;

/**
 * OpenAI-совместимые модели: выбор провайдера и реестр трат.
 */
final class AiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(LlmManager::class);
        $this->app->singleton(ModelTaskRunner::class);
        $this->app->bind(LlmUsageRepositoryInterface::class, EloquentLlmUsageRepository::class);
    }
}
