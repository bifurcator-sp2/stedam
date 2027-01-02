<?php

declare(strict_types=1);

namespace App\Filament\Resources\LlmUsages\Schemas;

use App\Application\Currency\Ports\UsdRubRateProviderInterface;
use App\Enums\LlmUsageStatus;
use App\Support\Formatting\Duration;
use App\Support\Formatting\Money;
use Filament\Infolists\Components\KeyValueEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

/**
 * Карточка вызова LLM для кнопки «Просмотр». Только чтение.
 */
final class LlmUsageInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Вызов')
                    ->schema([
                        TextEntry::make('id')->label('ID'),
                        TextEntry::make('started_at')->label('Начало')->dateTime('d.m.Y H:i:s'),
                        TextEntry::make('ended_at')->label('Окончание')->dateTime('d.m.Y H:i:s'),
                        TextEntry::make('task')
                            ->label('Задача')
                            ->formatStateUsing(fn (?string $state): string => self::taskLabel($state))
                            ->tooltip(fn (?string $state): ?string => $state)
                            ->columnSpan(2),
                        TextEntry::make('status')
                            ->label('Статус')
                            ->badge()
                            ->formatStateUsing(fn (LlmUsageStatus $state): string => $state->label())
                            ->color(fn (LlmUsageStatus $state): string => match ($state) {
                                LlmUsageStatus::Success => 'success',
                                LlmUsageStatus::Error => 'danger',
                                LlmUsageStatus::Timeout => 'warning',
                            }),
                        TextEntry::make('provider')->label('Провайдер'),
                        TextEntry::make('model')->label('Модель'),
                        TextEntry::make('object')->label('Объект')->placeholder('—'),
                        TextEntry::make('object_id')->label('ID объекта')->placeholder('—'),
                        TextEntry::make('spent_time_ms')
                            ->label('Длительность')
                            ->formatStateUsing(fn ($state): string => Duration::formatMs($state)),
                    ])
                    ->columns(3),

                Section::make('Токены')
                    ->schema([
                        TextEntry::make('prompt_tokens')->label('Вход')->numeric(),
                        TextEntry::make('completion_tokens')->label('Выход')->numeric(),
                        TextEntry::make('spent_tokens')->label('Всего')->numeric(),
                    ])
                    ->columns(3),

                Section::make('Стоимость')
                    ->schema([
                        TextEntry::make('cost_usd')
                            ->label('Итого, $ / ₽')
                            ->formatStateUsing(fn ($state): string => self::usdWithRub($state)),
                        TextEntry::make('input_cost_usd')
                            ->label('Вход, $ / ₽')
                            ->formatStateUsing(fn ($state): string => self::usdWithRub($state)),
                        TextEntry::make('output_cost_usd')
                            ->label('Выход, $ / ₽')
                            ->formatStateUsing(fn ($state): string => self::usdWithRub($state)),
                        TextEntry::make('input_price_usd_per_million')
                            ->label('Тариф входа за 1M, $ / ₽')
                            ->formatStateUsing(fn ($state): string => self::usdWithRub($state)),
                        TextEntry::make('output_price_usd_per_million')
                            ->label('Тариф выхода за 1M, $ / ₽')
                            ->formatStateUsing(fn ($state): string => self::usdWithRub($state)),
                    ])
                    ->columns(2),

                Section::make('Диагностика')
                    ->schema([
                        TextEntry::make('error')
                            ->label('Ошибка')
                            ->placeholder('—')
                            ->columnSpanFull(),
                        KeyValueEntry::make('meta')
                            ->label('meta')
                            ->placeholder('—')
                            ->columnSpanFull(),
                    ])
                    ->columns(1),
            ]);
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
