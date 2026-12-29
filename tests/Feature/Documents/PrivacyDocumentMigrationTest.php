<?php

declare(strict_types=1);

use App\Models\Document;
use App\Models\DocumentTranslation;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('creates the privacy document with ru and en translations', function () {
    $document = Document::with('translations')->where('slug', 'privacy')->first();

    expect($document)->not->toBeNull()
        ->and($document->parent_id)->toBe(-1)
        ->and($document->translations)->toHaveCount(2);

    app()->setLocale('ru');

    expect($document->title)->toBe('Политика конфиденциальности')
        ->and($document->description)->toContain('STEDAM')
        ->and($document->description)->toContain('cookie')
        ->and($document->htmltext)->toContain('находится в подготовке');

    app()->setLocale('en');

    expect($document->title)->toBe('Privacy Policy')
        ->and($document->description)->toContain('cookies')
        ->and($document->htmltext)->toContain('under preparation');
});

it('does not overwrite, duplicate or restore the privacy document on a repeated migration', function () {
    $document = Document::with('translations')->where('slug', 'privacy')->firstOrFail();

    $document->translations()->where('locale', 'ru')->update([
        'title' => 'Отредактировано вручную',
    ]);

    $migration = require database_path('migrations/2026_12_29_100200_create_privacy_document.php');

    $migration->up();

    expect(Document::withTrashed()->where('slug', 'privacy')->count())->toBe(1)
        ->and(DocumentTranslation::where('document_id', $document->id)->count())->toBe(2)
        ->and($document->translations()->where('locale', 'ru')->value('title'))
        ->toBe('Отредактировано вручную');

    $document->delete();

    $migration->up();

    expect(Document::withTrashed()->where('slug', 'privacy')->count())->toBe(1)
        ->and(Document::where('slug', 'privacy')->exists())->toBeFalse();
});
