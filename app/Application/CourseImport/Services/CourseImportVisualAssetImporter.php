<?php

declare(strict_types=1);

namespace App\Application\CourseImport\Services;

use App\Application\CourseImport\DTO\CourseImportPreparedDocument;
use App\Application\CourseImport\DTO\CourseImportPreparedImage;
use App\Application\CourseImport\Ports\CourseImportStorageInterface;
use App\Application\CourseImportHarness\DTO\HarnessPageResult;

/**
 * Сохраняет ассеты, подготовленные course_import_harness, в work/images
 * импорта и добавляет их в подготовленный документ.
 */
final readonly class CourseImportVisualAssetImporter
{
    public function __construct(private CourseImportStorageInterface $storage) {}

    /**
     * @return array{document: CourseImportPreparedDocument, imageIds: list<string>, warnings: list<string>}
     */
    public function import(
        int $userId,
        string $importId,
        CourseImportPreparedDocument $document,
        HarnessPageResult $result,
    ): array {
        $images = $document->images;
        $nextId = $this->nextImageNumber($images);
        $added = [];

        foreach ($result->assets as $asset) {
            $assetId = sprintf('img_%04d', $nextId++);
            $relativePath = 'images/'.$assetId.'.'.$asset->extension;

            $this->storage->writeWorkFile($userId, $importId, $relativePath, $asset->binary);

            $images[] = new CourseImportPreparedImage(
                id: $assetId,
                path: $relativePath,
                mime: $asset->mime,
                page: $asset->page,
                width: $asset->width,
                height: $asset->height,
                bytes: strlen($asset->binary),
                description: $asset->description !== '' ? $asset->description : null,
                legend: $asset->legend,
                role: $asset->role,
            );

            $added[] = $assetId;
        }

        if ($added === []) {
            return [
                'document' => $document,
                'imageIds' => [],
                'warnings' => [],
            ];
        }

        return [
            'document' => new CourseImportPreparedDocument(
                format: $document->format,
                html: $document->html,
                images: $images,
                pages: $document->pages,
                pageCount: $document->pageCount,
                warnings: $document->warnings,
            ),
            'imageIds' => $added,
            'warnings' => [],
        ];
    }

    /**
     * @param  list<CourseImportPreparedImage>  $images
     */
    private function nextImageNumber(array $images): int
    {
        $next = 1;

        foreach ($images as $image) {
            if (preg_match('/^img_(\d+)$/', $image->id, $matches) === 1) {
                $next = max($next, (int) $matches[1] + 1);
            }
        }

        return $next;
    }
}
