<?php

declare(strict_types=1);

use App\Models\Document;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function publicDocumentForApi(
    string $slug,
    int $parentId = -1,
    string $titleRu = 'Документ',
    string $titleEn = 'Document',
): Document {
    $document = Document::query()->create([
        'parent_id' => $parentId,
        'slug' => $slug,
    ]);

    $document->translations()->createMany([
        [
            'locale' => 'ru',
            'title' => $titleRu,
            'description' => 'Описание документа',
            'htmltext' => '<p>Текст документа</p>',
        ],
        [
            'locale' => 'en',
            'title' => $titleEn,
            'description' => 'Document description',
            'htmltext' => '<p>Document text</p>',
        ],
    ]);

    return $document->load('translations');
}

it('returns the privacy document publicly by root slug', function () {
    $response = $this->withHeaders(['Accept-Language' => 'ru'])
        ->getJson('/api/documents/privacy');

    $response->assertOk()
        ->assertJsonPath('slug', 'privacy')
        ->assertJsonPath('path', 'privacy')
        ->assertJsonPath('title', 'Политика конфиденциальности')
        ->assertJsonPath('parent_id', -1);

    expect($response->json('description'))->toContain('STEDAM')
        ->and($response->json('htmltext'))->toContain('находится в подготовке');
});

it('resolves a nested document by its full slug path', function () {
    $legal = publicDocumentForApi('legal', -1, 'Правовые документы', 'Legal documents');
    $child = publicDocumentForApi('cookies', $legal->id, 'Файлы cookie', 'Cookies');

    $this->withHeaders(['Accept-Language' => 'ru'])
        ->getJson('/api/documents/legal/cookies')
        ->assertOk()
        ->assertJsonPath('id', $child->id)
        ->assertJsonPath('slug', 'cookies')
        ->assertJsonPath('path', 'legal/cookies')
        ->assertJsonPath('title', 'Файлы cookie');

    $this->getJson('/api/documents/cookies')->assertNotFound();
    $this->getJson('/api/documents/other/cookies')->assertNotFound();
    $this->getJson('/api/documents/legal/cookies/extra')->assertNotFound();
});

it('uses the requested locale and falls back to the project fallback chain', function () {
    $this->withHeaders(['Accept-Language' => 'en'])
        ->getJson('/api/documents/privacy')
        ->assertOk()
        ->assertJsonPath('title', 'Privacy Policy');

    $this->getJson('/api/documents/privacy?locale=en')
        ->assertOk()
        ->assertJsonPath('title', 'Privacy Policy');
});

it('does not expose soft-deleted documents', function () {
    Document::query()->where('slug', 'privacy')->firstOrFail()->delete();

    $this->getJson('/api/documents/privacy')->assertNotFound();
});

it('returns JSON 404 for an empty or unknown path', function () {
    $this->getJson('/api/documents')
        ->assertNotFound()
        ->assertJsonPath('message', 'Document not found');

    $this->getJson('/api/documents/unknown')
        ->assertNotFound()
        ->assertJsonPath('message', 'Document not found');
});
