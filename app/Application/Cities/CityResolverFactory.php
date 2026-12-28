<?php

declare(strict_types=1);

namespace App\Application\Cities;

use App\Application\Cities\Exceptions\CityProviderNotConfiguredException;
use App\Application\Cities\Ports\CityResolverInterface;
use App\Models\Country;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Contracts\Container\Container;

/**
 * Фабрика резолверов городов: выбирает провайдера по стране.
 *
 * Контракт: docs/city-resolution-api-spec.md §4.
 */
final class CityResolverFactory
{
    public function __construct(private readonly Container $container) {}

    /**
     * @return list<string>
     */
    public function providers(): array
    {
        return array_keys((array) config('geo.providers', []));
    }

    public function hasProvider(string $provider): bool
    {
        return is_array(config('geo.providers.'.$provider));
    }

    /**
     * Ключ провайдера для страны. Пустое значение в countries.city_provider
     * означает провайдера по умолчанию.
     */
    public function providerFor(Country $country): string
    {
        $provider = (string) ($country->city_provider ?: config('geo.default_provider'));

        if ($provider === '') {
            throw new CityProviderNotConfiguredException(
                'default',
                'Не задан провайдер городов по умолчанию.',
            );
        }

        return $provider;
    }

    public function forCountry(Country $country): CityResolverInterface
    {
        return $this->make($this->providerFor($country));
    }

    public function make(string $provider): CityResolverInterface
    {
        $config = config('geo.providers.'.$provider);

        if (! is_array($config) || ! isset($config['class'])) {
            throw new CityProviderNotConfiguredException(
                $provider,
                "Провайдер городов «{$provider}» не зарегистрирован.",
            );
        }

        try {
            $resolver = $this->container->make($config['class'], ['config' => $config]);
        } catch (BindingResolutionException $e) {
            throw new CityProviderNotConfiguredException(
                $provider,
                "Не удалось создать провайдер городов «{$provider}».",
                $e,
            );
        }

        if (! $resolver instanceof CityResolverInterface) {
            throw new CityProviderNotConfiguredException(
                $provider,
                "Провайдер городов «{$provider}» не реализует CityResolverInterface.",
            );
        }

        if (! $resolver->isConfigured()) {
            throw new CityProviderNotConfiguredException(
                $provider,
                "Провайдер городов «{$provider}» не настроен.",
            );
        }

        return $resolver;
    }
}
