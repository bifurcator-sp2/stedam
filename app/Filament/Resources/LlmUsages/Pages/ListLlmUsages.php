<?php

declare(strict_types=1);

namespace App\Filament\Resources\LlmUsages\Pages;

use App\Filament\Resources\LlmUsages\LlmUsageResource;
use App\Filament\Resources\LlmUsages\Widgets\LlmUsageByTaskWidget;
use App\Filament\Resources\LlmUsages\Widgets\UsdRubRateWidget;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Enums\Width;

class ListLlmUsages extends ListRecords
{
    protected static string $resource = LlmUsageResource::class;

    public function getMaxContentWidth(): Width|string|null
    {
        return Width::Full;
    }

    public function getSubheading(): ?string
    {
        return 'Реестр вызовов моделей: задачи, токены, длительность и стоимость в долларах и рублях.';
    }

    protected function getHeaderActions(): array
    {
        return [];
    }

    /**
     * @return array<class-string>
     */
    protected function getHeaderWidgets(): array
    {
        return [
            UsdRubRateWidget::class,
        ];
    }

    public function getHeaderWidgetsColumns(): int|array
    {
        return 1;
    }

    /**
     * @return array<class-string>
     */
    protected function getFooterWidgets(): array
    {
        return [
            LlmUsageByTaskWidget::class,
        ];
    }

    public function getFooterWidgetsColumns(): int|array
    {
        return 1;
    }
}
