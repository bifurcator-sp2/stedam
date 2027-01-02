<?php

declare(strict_types=1);

namespace App\Filament\Resources\LlmUsages\Widgets;

use App\Application\Currency\Ports\UsdRubRateProviderInterface;
use App\Models\LlmUsage;
use App\Support\Formatting\Money;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/**
 * Сводка трат по задачам за всё время: сразу видно, какая задача
 * сколько вызвала и сколько потратила.
 */
class LlmUsageByTaskWidget extends TableWidget
{
    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        return $table
            ->heading('Расходы по задачам')
            ->description('Суммарно за всё время. Стоимость — в долларах и рублях по текущему курсу.')
            ->query(
                LlmUsage::query()
                    ->selectRaw(
                        'min(id) as id, task, count(*) as calls, sum(spent_tokens) as spent_tokens, '
                        .'sum(cost_usd) as cost_usd, max(started_at) as last_started_at'
                    )
                    ->groupBy('task')
            )
            ->columns([
                TextColumn::make('task')
                    ->label('Задача')
                    ->formatStateUsing(fn (?string $state): string => self::taskLabel($state))
                    ->tooltip(fn (?string $state): ?string => $state)
                    ->searchable()
                    ->sortable(),

                TextColumn::make('calls')
                    ->label('Вызовов')
                    ->numeric()
                    ->sortable(),

                TextColumn::make('spent_tokens')
                    ->label('Токены')
                    ->numeric()
                    ->sortable(),

                TextColumn::make('cost_usd')
                    ->label('Стоимость, $ / ₽')
                    ->formatStateUsing(fn ($state): string => self::usdWithRub($state))
                    ->sortable(),

                TextColumn::make('last_started_at')
                    ->label('Последний вызов')
                    ->dateTime('d.m.Y H:i:s')
                    ->sortable(),
            ])
            ->defaultSort('cost_usd', 'desc')
            ->defaultKeySort(false)
            ->paginated(false)
            ->searchPlaceholder('Поиск по задаче…')
            ->emptyStateHeading('Вызовов LLM ещё нет');
    }

    private static function taskLabel(?string $task): string
    {
        if (blank($task)) {
            return '—';
        }

        return class_basename($task);
    }

    private static function usdWithRub(int|float|string|null $state): string
    {
        return Money::formatUsdWithRub(
            $state,
            app(UsdRubRateProviderInterface::class)->current()?->rate,
        );
    }
}
