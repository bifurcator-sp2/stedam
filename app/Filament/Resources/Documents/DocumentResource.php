<?php

namespace App\Filament\Resources\Documents;

use App\Filament\Resources\Documents\Pages\DocumentTree;
use App\Filament\Resources\Documents\Schemas\DocumentForm;
use App\Models\Document;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

class DocumentResource extends Resource
{
    protected static ?string $model = Document::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static ?string $navigationLabel = 'Документы';

    protected static ?string $modelLabel = 'Документ';

    protected static ?string $pluralModelLabel = 'Документы';

    protected static ?string $recordTitleAttribute = 'title';

    public static function form(Schema $schema): Schema
    {
        return DocumentForm::configure($schema);
    }

    public static function getPages(): array
    {
        return [
            'index' => DocumentTree::route('/'),
        ];
    }
}
