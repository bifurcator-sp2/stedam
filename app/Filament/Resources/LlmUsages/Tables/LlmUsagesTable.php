<?php

declare(strict_types=1);

namespace App\Filament\Resources\LlmUsages\Tables;

use App\Application\Currency\Ports\UsdRubRateProviderInterface;
use App\Enums\LlmUsageStatus;
use App\Models\LlmUsage;
use App\Support\Formatting\Duration;
use App\Support\Formatting\Money;
use Carbon\CarbonImmutable;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Tables\Columns\Summarizers\Count;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\Indicator;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Реестр вызовов LLM: только чтение, поиск, фильтры и итоги.
 *
 * Суммы в долларах показываются вместе с рублёвым эквивалентом через «/».
 */
final class LlmUsagesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('id')
                    ->label('ID')
                    ->sortable()
                    ->summarize(Count::make('count')->label('Вызовов')),

                TextColumn::make('started_at')
                    ->label('Начало')
                    ->dateTime('d.m.Y H:i:s')
                    ->sortable(),

                TextColumn::make('task')
                    ->label('Задача')
                    ->formatStateUsing(fn (?string $state): string => self::taskLabel($state))
                    ->tooltip(fn (?string $state): ?string => $state)
                    ->searchable()
                    ->sortable(),

                TextColumn::make('provider')
                    ->label('Провайдер')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('model')
                    ->label('Модель')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('object')
                    ->label('Объект')
                    ->formatStateUsing(fn (?string $state, LlmUsage $record): string => self::objectLabel($record))
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        $needle = '%'.addcslashes($search, '\\%_').'%';

                        return $query->where(function (Builder $query) use ($needle): void {
                            $query->where('object', 'ilike', $needle)
                                ->orWhere('object_id', 'ilike', $needle);
                        });
                    })
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query
                        ->orderBy('object', $direction)
                        ->orderBy('object_id', $direction))
                    ->placeholder('—'),

                TextColumn::make('spent_tokens')
                    ->label('Токены')
                    ->numeric()
                    ->sortable()
                    ->summarize(Sum::make('sum')->label('Σ')),

                TextColumn::make('prompt_tokens')
                    ->label('Токены (вход)')
                    ->numeric()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->summarize(Sum::make('sum')->label('Σ')),

                TextColumn::make('completion_tokens')
                    ->label('Токены (выход)')
                    ->numeric()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->summarize(Sum::make('sum')->label('Σ')),

                TextColumn::make('spent_time_ms')
                    ->label('Длительность')
                    ->formatStateUsing(fn ($state): string => Duration::formatMs($state))
                    ->sortable()
                    ->summarize(
                        Sum::make('sum')
                            ->label('Σ')
                            ->formatStateUsing(fn ($state): string => Duration::formatMs($state))
                    ),

                TextColumn::make('status')
                    ->label('Статус')
                    ->badge()
                    ->formatStateUsing(fn (LlmUsageStatus $state): string => $state->label())
                    ->color(fn (LlmUsageStatus $state): string => match ($state) {
                        LlmUsageStatus::Success => 'success',
                        LlmUsageStatus::Error => 'danger',
                        LlmUsageStatus::Timeout => 'warning',
                    })
                    ->sortable(),

                TextColumn::make('cost_usd')
                    ->label('Стоимость, $ / ₽')
                    ->formatStateUsing(fn ($state): string => self::usdWithRub($state))
                    ->sortable()
                    ->summarize(
                        Sum::make('sum')
                            ->label('Σ')
                            ->formatStateUsing(fn ($state): string => self::usdWithRub($state))
                    ),

                TextColumn::make('input_cost_usd')
                    ->label('Вход, $ / ₽')
                    ->formatStateUsing(fn ($state): string => self::usdWithRub($state))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->summarize(
                        Sum::make('sum')
                            ->label('Σ')
                            ->formatStateUsing(fn ($state): string => self::usdWithRub($state))
                    ),

                TextColumn::make('output_cost_usd')
                    ->label('Выход, $ / ₽')
                    ->formatStateUsing(fn ($state): string => self::usdWithRub($state))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->summarize(
                        Sum::make('sum')
                            ->label('Σ')
                            ->formatStateUsing(fn ($state): string => self::usdWithRub($state))
                    ),

                TextColumn::make('input_price_usd_per_million')
                    ->label('Тариф входа за 1M, $ / ₽')
                    ->formatStateUsing(fn ($state): string => self::usdWithRub($state))
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('output_price_usd_per_million')
                    ->label('Тариф выхода за 1M, $ / ₽')
                    ->formatStateUsing(fn ($state): string => self::usdWithRub($state))
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('error')
                    ->label('Ошибка')
                    ->limit(80)
                    ->tooltip(fn (?string $state): ?string => $state)
                    ->searchable()
                    ->toggleable(),

                TextColumn::make('ended_at')
                    ->label('Окончание')
                    ->dateTime('d.m.Y H:i:s')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('task')
                    ->label('Задача')
                    ->options(fn (): array => self::distinctOptions('task', self::taskLabel(...)))
                    ->searchable(),

                SelectFilter::make('provider')
                    ->label('Провайдер')
                    ->options(fn (): array => self::distinctOptions('provider'))
                    ->searchable(),

                SelectFilter::make('model')
                    ->label('Модель')
                    ->options(fn (): array => self::distinctOptions('model'))
                    ->searchable(),

                SelectFilter::make('object')
                    ->label('Объект')
                    ->options(fn (): array => self::distinctOptions('object'))
                    ->searchable(),

                SelectFilter::make('status')
                    ->label('Статус')
                    ->options(LlmUsageStatus::labels()),

                TernaryFilter::make('cost_usd')
                    ->label('Стоимость')
                    ->placeholder('Все')
                    ->trueLabel('Есть стоимость')
                    ->falseLabel('Без стоимости'),

                Filter::make('started_at')
                    ->label('Начало')
                    ->schema([
                        DatePicker::make('from')->label('С'),
                        DatePicker::make('until')->label('По'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        $from = $data['from'] ?? null;
                        $until = $data['until'] ?? null;

                        return $query
                            ->when(
                                filled($from),
                                fn (Builder $query): Builder => $query->where(
                                    'started_at',
                                    '>=',
                                    CarbonImmutable::parse((string) $from)->startOfDay(),
                                ),
                            )
                            ->when(
                                filled($until),
                                fn (Builder $query): Builder => $query->where(
                                    'started_at',
                                    '<',
                                    CarbonImmutable::parse((string) $until)->addDay()->startOfDay(),
                                ),
                            );
                    })
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];

                        if (filled($data['from'] ?? null)) {
                            $indicators[] = Indicator::make(
                                'С '.CarbonImmutable::parse((string) $data['from'])->format('d.m.Y')
                            )->removeField('from');
                        }

                        if (filled($data['until'] ?? null)) {
                            $indicators[] = Indicator::make(
                                'По '.CarbonImmutable::parse((string) $data['until'])->format('d.m.Y')
                            )->removeField('until');
                        }

                        return $indicators;
                    }),
            ])
            ->groups([
                Group::make('task')
                    ->label('Задача')
                    ->getTitleFromRecordUsing(fn (LlmUsage $record): string => self::taskLabel($record->task))
                    ->getDescriptionFromRecordUsing(fn (LlmUsage $record): string => $record->task)
                    ->titlePrefixedWithLabel(false)
                    ->collapsible(),

                Group::make('provider')
                    ->label('Провайдер')
                    ->titlePrefixedWithLabel(false)
                    ->collapsible(),

                Group::make('model')
                    ->label('Модель')
                    ->titlePrefixedWithLabel(false)
                    ->collapsible(),

                Group::make('object')
                    ->label('Объект')
                    ->getTitleFromRecordUsing(fn (LlmUsage $record): string => self::objectLabel($record))
                    ->titlePrefixedWithLabel(false)
                    ->collapsible(),

                Group::make('status')
                    ->label('Статус')
                    ->getTitleFromRecordUsing(fn (LlmUsage $record): string => $record->status->label())
                    ->titlePrefixedWithLabel(false)
                    ->collapsible(),
            ])
            ->recordActions([
                ViewAction::make()
                    ->label('Просмотр')
                    ->modalHeading(fn (LlmUsage $record): string => 'Вызов LLM #'.$record->id),
            ])
            ->defaultSort('started_at', 'desc')
            ->paginated([10, 25, 50, 100])
            ->defaultPaginationPageOption(25)
            ->searchPlaceholder('Задача, провайдер, модель, объект, ошибка…')
            ->emptyStateHeading('Вызовов LLM ещё нет')
            ->emptyStateDescription('Записи появятся после обращения задач к моделям.');
    }

    /**
     * @param  (callable(string): string)|null  $labelUsing
     * @return array<string, string>
     */
    private static function distinctOptions(string $column, ?callable $labelUsing = null): array
    {
        return LlmUsage::query()
            ->select($column)
            ->whereNotNull($column)
            ->distinct()
            ->orderBy($column)
            ->pluck($column)
            ->mapWithKeys(static function (string $value) use ($labelUsing): array {
                return [$value => $labelUsing ? $labelUsing($value) : $value];
            })
            ->all();
    }

    private static function taskLabel(?string $task): string
    {
        if (blank($task)) {
            return '—';
        }

        return class_basename($task);
    }

    private static function objectLabel(LlmUsage $record): string
    {
        if (blank($record->object) && blank($record->object_id)) {
            return '—';
        }

        return trim(($record->object ?? '—').' #'.($record->object_id ?? '—'));
    }

    private static function usdWithRub(int|float|string|null $state): string
    {
        return Money::formatUsdWithRub(
            $state,
            app(UsdRubRateProviderInterface::class)->current()?->rate,
        );
    }
}
