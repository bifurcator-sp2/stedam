<?php

declare(strict_types=1);

namespace App\Filament\Resources\LlmUsages\Widgets;

use App\Application\Currency\Ports\UsdRubRateProviderInterface;
use App\Support\Formatting\Money;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * Текущий курс USD/RUB, по которому в таблице считаются рубли.
 */
class UsdRubRateWidget extends StatsOverviewWidget
{
    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected function getStats(): array
    {
        $rate = app(UsdRubRateProviderInterface::class)->current();

        if ($rate === null) {
            return [
                Stat::make('Курс USD → RUB', '—')
                    ->description('ЦБ РФ недоступен, резервного курса нет: суммы показаны только в долларах')
                    ->color('danger'),
            ];
        }

        if ($rate->isFallback) {
            $description = 'Резервный курс из конфигурации (ЦБ РФ недоступен)';
        } elseif ($rate->officialDate !== null) {
            $description = 'ЦБ РФ · курс на '.$rate->officialDate;
        } else {
            $description = 'ЦБ РФ';
        }

        if ($rate->isStale) {
            $description .= ' · последний полученный';
        }

        return [
            Stat::make('Курс USD → RUB', '1 $ = '.Money::rub($rate->rate, 4))
                ->description($description)
                ->color($rate->isFallback || $rate->isStale ? 'warning' : 'gray'),
        ];
    }
}
