<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Document;
use Illuminate\Http\JsonResponse;

/**
 * Публичная выдача HTML-документов по пути из slug-ов.
 *
 * Документ ищется последовательно от корня: каждый следующий slug должен
 * быть дочерним по отношению к предыдущему. Это не даёт открыть дочерний
 * документ по неполному или чужому пути.
 */
class DocumentController extends Controller
{
    /**
     * GET /api/documents/{path?}
     *
     * Примеры:
     *   /api/documents/privacy
     *   /api/documents/legal/privacy
     *
     * Локаль определяет middleware SetLocale: Accept-Language или ?locale=.
     */
    public function show(?string $path = null): JsonResponse
    {
        $segments = array_values(array_filter(
            explode('/', trim((string) $path, '/')),
            static fn (string $segment): bool => $segment !== '',
        ));

        if ($segments === []) {
            return $this->notFound();
        }

        $parentId = -1;
        $document = null;

        foreach ($segments as $slug) {
            $document = Document::query()
                ->where('parent_id', $parentId)
                ->where('slug', $slug)
                ->first();

            if ($document === null) {
                return $this->notFound();
            }

            $parentId = $document->getKey();
        }

        $document->load('translations');

        return response()->json([
            'id' => $document->getKey(),
            'parent_id' => $document->parent_id,
            'slug' => $document->slug,
            'path' => implode('/', $segments),
            'title' => $document->title,
            'description' => $document->description,
            'htmltext' => $document->htmltext,
        ]);
    }

    private function notFound(): JsonResponse
    {
        return response()->json([
            'message' => 'Document not found',
        ], 404);
    }
}
