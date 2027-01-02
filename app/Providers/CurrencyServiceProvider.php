<?php

declare(strict_types=1);

namespace App\Providers;

use App\Application\Currency\Ports\UsdRubRateProviderInterface;
use App\Infrastructure\Currency\CbrUsdRubRateProvider;
use Illuminate\Support\ServiceProvider;

/**
 * Курсы валют для интерфейса.
 */
final class CurrencyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // scoped: один запрос к ЦБ и один расчёт на HTTP-запрос,
        // в том числе при работе под Octane.
        $this->app->scoped(UsdRubRateProviderInterface::class, CbrUsdRubRateProvider::class);
    }
}
