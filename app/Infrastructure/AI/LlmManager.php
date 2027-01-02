<?php

declare(strict_types=1);

namespace App\Infrastructure\AI;

use App\Application\AI\DTO\ResolvedLlmClient;
use App\Application\AI\Exceptions\LlmConfigurationException;
use App\Application\AI\Ports\ChatDriverInterface;
use Illuminate\Contracts\Container\Container;

/**
 * Выбирает провайдера и модель под задачу и собирает драйвер.
 *
 * Провайдеры и драйверы — данные config/ai.php. Новый OpenAI-совместимый
 * провайдер/модель добавляется конфигом; новый протокол — новым классом-
 * драйвером в config('ai.drivers').
 */
final class LlmManager
{
    /** @var array<string, ResolvedLlmClient> */
    private array $resolved = [];

    public function __construct(
        private readonly Container $container,
    ) {}

    /**
     * @param  string  $taskKey  ключ из config('ai.tasks'), например learn.pre_grade
     */
    public function forTask(string $taskKey): ResolvedLlmClient
    {
        // В config/ai.php ключи задач содержат точку как часть имени
        // ('learn.pre_grade', 'courses_import.estimate'). config() с точкой
        // ищет вложенные массивы, поэтому сначала читаем литеральный ключ,
        // а затем поддерживаем вложенную форму (её используют тесты и
        // config()->set('ai.tasks.learn.pre_grade', ...)).
        $tasks = config('ai.tasks');
        $literal = is_array($tasks) && is_array($tasks[$taskKey] ?? null) ? $tasks[$taskKey] : [];
        $nested = config("ai.tasks.{$taskKey}");
        $nested = is_array($nested) ? $nested : [];

        // Вложенная форма (config()->set('ai.tasks.learn.pre_grade', ...))
        // может дополнять литеральный ключ из файла. Непустые значения
        // вложенной формы приоритетнее.
        $taskConfig = $literal;

        foreach (['provider', 'model'] as $field) {
            if (isset($nested[$field]) && $nested[$field] !== '') {
                $taskConfig[$field] = $nested[$field];
            }
        }

        $provider = $taskConfig['provider'] ?? null;

        if (! is_string($provider) || $provider === '') {
            $provider = (string) config('ai.default');
        }

        $model = $taskConfig['model'] ?? null;

        return $this->forProvider(
            $provider,
            is_string($model) && $model !== '' ? $model : null,
        );
    }

    public function forProvider(string $provider, ?string $model = null): ResolvedLlmClient
    {
        if ($provider === '') {
            throw new LlmConfigurationException('AI provider is not configured.');
        }

        $providerConfig = config("ai.providers.{$provider}");

        if (! is_array($providerConfig)) {
            throw new LlmConfigurationException(
                "AI provider [{$provider}] is not configured."
            );
        }

        $model = $model ?: ($providerConfig['model'] ?? null);

        if (! is_string($model) || $model === '') {
            throw new LlmConfigurationException(
                "AI provider [{$provider}] model is not configured."
            );
        }

        $cacheKey = $provider."\0".$model;

        if (isset($this->resolved[$cacheKey])) {
            return $this->resolved[$cacheKey];
        }

        $driverKey = $providerConfig['driver'] ?? null;

        if (! is_string($driverKey) || $driverKey === '') {
            throw new LlmConfigurationException(
                "AI provider [{$provider}] driver is not configured."
            );
        }

        $driverClass = config("ai.drivers.{$driverKey}");

        if (! is_string($driverClass) || $driverClass === '' || ! class_exists($driverClass)) {
            throw new LlmConfigurationException(
                "AI driver [{$driverKey}] for provider [{$provider}] is not configured."
            );
        }

        $driverConfig = $providerConfig;
        $driverConfig['model'] = $model;

        $driver = $this->container->make($driverClass, [
            'provider' => $provider,
            'config' => $driverConfig,
        ]);

        if (! $driver instanceof ChatDriverInterface) {
            throw new LlmConfigurationException(
                "AI driver [{$driverKey}] must implement ".ChatDriverInterface::class.'.'
            );
        }

        return $this->resolved[$cacheKey] = new ResolvedLlmClient(
            provider: $provider,
            model: $model,
            driver: $driver,
        );
    }
}
