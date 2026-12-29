<?php

namespace App\Filament\Resources\Documents\Schemas;

use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;

/**
 * Форма документа: slug и переводы (title / description / htmltext).
 *
 * parent_id в форме не показываем: структура меняется в дереве
 * (drag-and-drop и действие «Добавить дочерний»).
 */
class DocumentForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('slug')
                    ->label('Slug')
                    ->required()
                    ->maxLength(255)
                    ->alphaDash()
                    ->unique(ignoreRecord: true)
                    ->helperText('Один сегмент пути: буквы, цифры, дефис или подчёркивание, без «/». Например privacy.'),

                Repeater::make('translations')
                    ->label('Локализации')
                    ->relationship('translations')
                    ->schema([
                        Select::make('locale')
                            ->label('Язык')
                            ->options([
                                'ru' => 'Русский',
                                'en' => 'English',
                            ])
                            ->required(),

                        TextInput::make('title')
                            ->label('Заголовок')
                            ->required()
                            ->maxLength(255),

                        Textarea::make('description')
                            ->label('Описание')
                            ->rows(2)
                            ->columnSpanFull(),

                        RichEditor::make('htmltext')
                            ->label('HTML-содержимое')
                            ->toolbarButtons([
                                ['bold', 'italic', 'underline', 'strike', 'link'],
                                ['h2', 'h3'],
                                ['bulletList', 'orderedList', 'blockquote'],
                                ['undo', 'redo'],
                            ])
                            ->minHeight('300px')
                            ->maxHeight('500px')
                            ->columnSpanFull(),
                    ])
                    ->columns(2)
                    ->defaultItems(1)
                    ->addActionLabel('Добавить перевод')
                    ->itemLabel(fn (array $state): ?string => $state['locale'] ?? null),
            ]);
    }
}
