<?php

declare(strict_types=1);

namespace App\Application\CourseImport\Actions;

use App\Application\CourseImport\DTO\CourseImportChunk;
use App\Application\CourseImport\DTO\CourseImportGenerationRequest;
use App\Application\CourseImport\DTO\CourseImportInstructionFilterRequest;
use App\Application\CourseImport\DTO\CourseImportLlmImage;
use App\Application\CourseImport\DTO\CourseImportPreparedDocument;
use App\Application\CourseImport\Ports\CourseImportDocumentPreparerInterface;
use App\Application\CourseImport\Ports\CourseImportInstructionFilterInterface;
use App\Application\CourseImport\Ports\CourseImportLlmClientInterface;
use App\Application\CourseImport\Ports\CourseImportRepositoryInterface;
use App\Application\CourseImport\Ports\CourseImportStorageInterface;
use App\Application\CourseImport\Services\CourseImportChunker;
use App\Application\CourseImport\Services\CourseImportChunkImagePlanner;
use App\Application\CourseImport\Services\CourseImportDraftNormalizer;
use App\Application\CourseImport\Services\CourseImportLimits;
use App\Application\CourseImport\Services\CourseImportVisualAssetImporter;
use App\Application\CourseImportHarness\DTO\HarnessPageRequest;
use App\Application\CourseImportHarness\Ports\CourseImportHarnessInterface;
use App\Application\Shared\Clock;
use App\Domain\CourseImport\Entities\CourseImport;
use App\Domain\CourseImport\Enums\CourseImportStage;
use App\Domain\CourseImport\Enums\CourseImportStatus;
use App\Domain\CourseImport\Exceptions\CourseImportCanceled;
use App\Domain\CourseImport\Exceptions\CourseImportExpired;
use App\Domain\CourseImport\Exceptions\CourseImportFailure;
use App\Domain\CourseImport\Exceptions\CourseImportNotFound;
use App\Domain\CourseImport\ValueObjects\CourseImportProgress;
use App\Domain\CourseImport\ValueObjects\CourseImportResult;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Генерация курса: подготовленный документ → LLM по чанкам → нормализация,
 * склейка продолжений, копирование используемых картинок и атомарная запись
 * course.json + images/. Итог: статус ready.
 */
final readonly class ProcessCourseImportAction
{
    private const MAX_SPLIT_DEPTH = 4;

    public function __construct(
        private CourseImportRepositoryInterface $imports,
        private CourseImportStorageInterface $storage,
        private CourseImportDocumentPreparerInterface $preparer,
        private CourseImportChunker $chunker,
        private CourseImportLimits $limits,
        private CourseImportChunkImagePlanner $imagePlanner,
        private CourseImportLlmClientInterface $llm,
        private CourseImportDraftNormalizer $normalizer,
        private CourseImportInstructionFilterInterface $instructionFilter,
        private CourseImportHarnessInterface $visualHarness,
        private CourseImportVisualAssetImporter $visualAssets,
        private Clock $clock,
    ) {}

    public function execute(int $userId, string $importId): void
    {
        $import = $this->imports->find($userId, $importId);

        if ($import === null) {
            throw new CourseImportNotFound('Course import not found.');
        }

        if ($import->status() !== CourseImportStatus::Processing) {
            return;
        }

        if ($import->isExpired($this->clock->now())) {
            throw new CourseImportExpired('Import has expired.');
        }

        $this->setProgress($userId, $importId, new CourseImportProgress(CourseImportStage::Preparing));

        $workDir = $this->storage->workDirectory($userId, $importId);
        $document = $this->preparer->load($workDir);

        if ($document === null) {
            // Оценка должна была оставить prepared.json, но если папку work
            // почистили — извлекаем документ заново.
            $this->storage->resetWork($userId, $importId);
            $document = $this->preparer->prepare(
                $this->storage->sourcePath($userId, $importId, $import->sourceFilename),
                $import->extension,
                $workDir,
            );
            $this->preparer->save($workDir, $document);
        }

        $warnings = [];
        $comments = [];

        $this->ensureProcessing($userId, $importId);
        $effectiveInstructions = $this->resolveEffectiveInstructions($import, $warnings);
        $this->persistEffectiveInstructions($userId, $importId, $effectiveInstructions);

        if ($document->format === 'image') {
            $document = $this->withoutPageScanImage($document);
            $this->ensureProcessing($userId, $importId);
            $preparedVisuals = $this->preparePageVisuals(
                $userId,
                $importId,
                $import,
                $document,
                $effectiveInstructions,
            );
            $document = $preparedVisuals['document'];
            $warnings = array_merge($warnings, $preparedVisuals['warnings']);
        }

        $this->ensureProcessing($userId, $importId);

        $chunks = $this->chunker->chunk($document);
        $this->limits->assertCanProcess($document, $chunks);
        $totalChunks = count($chunks);

        $this->setProgress(
            $userId,
            $importId,
            new CourseImportProgress(CourseImportStage::Generating, 0, $totalChunks),
        );

        $lessons = [];
        $previousTitle = null;
        $previousTail = '';

        foreach ($chunks as $chunk) {
            $this->generateChunk(
                userId: $userId,
                importId: $importId,
                import: $import,
                document: $document,
                totalChunks: $totalChunks,
                chunk: $chunk,
                depth: 0,
                lessons: $lessons,
                warnings: $warnings,
                comments: $comments,
                instructions: $effectiveInstructions,
                previousTitle: $previousTitle,
                previousTail: $previousTail,
            );

            $this->setProgress(
                $userId,
                $importId,
                new CourseImportProgress(CourseImportStage::Generating, $chunk->index, $totalChunks),
            );
        }

        $this->ensureProcessing($userId, $importId);
        $this->setProgress($userId, $importId, new CourseImportProgress(CourseImportStage::Finalizing));
        $comments = $this->normalizeComments($comments);

        $built = $this->normalizer->buildCourse(
            $lessons,
            $document,
            array_values(array_unique($warnings)),
        );

        $this->storage->ensureImagesDirectory($userId, $importId);

        foreach ($built['images'] as $image) {
            $this->storage->storeFinalImage(
                $userId,
                $importId,
                $image['work_path'],
                $image['filename'],
            );
        }

        $this->storage->writeFinalCourse($userId, $importId, $built['course']);

        $blockCount = 0;

        foreach ($built['meta'] as $meta) {
            $blockCount += $meta->blockCount;
        }

        $result = new CourseImportResult(
            lessonCount: count($built['meta']),
            blockCount: $blockCount,
            imageCount: count($built['images']),
            lessons: $built['meta'],
            warnings: $built['warnings'],
            comments: $comments,
        );

        $now = $this->clock->now();

        $this->imports->update(
            $userId,
            $importId,
            function (CourseImport $current) use ($result, $now, $totalChunks): CourseImport {
                if ($current->status() !== CourseImportStatus::Processing) {
                    throw new CourseImportCanceled('Course import is no longer processing.');
                }

                $current->markReady($result, $now);
                $current->mergeDiagnostics([
                    'generated_at' => $now->format(DATE_ATOM),
                    'chunk_count' => $totalChunks,
                ], $now);

                return $current;
            },
        );

        $this->storage->deleteWork($userId, $importId);
    }

    /**
     * Генерирует один чанк. При llm_response_truncated (ответ не поместился в
     * лимит модели) делит чанк на части и просит модель ещё раз — каждая
     * часть уже меньше. Рекурсия ограничена MAX_SPLIT_DEPTH.
     *
     * @param  list<array<string, mixed>>  $lessons
     * @param  list<string>  $warnings
     * @param  list<string>  $comments
     */
    private function generateChunk(
        int $userId,
        string $importId,
        CourseImport $import,
        CourseImportPreparedDocument $document,
        int $totalChunks,
        CourseImportChunk $chunk,
        int $depth,
        array &$lessons,
        array &$warnings,
        array &$comments,
        ?string $instructions,
        ?string &$previousTitle,
        string &$previousTail,
    ): void {
        $this->ensureProcessing($userId, $importId);

        $plan = $this->imagePlanner->plan($document, $chunk);
        $visionImages = $this->visionImages($userId, $importId, $document, $plan, $warnings);
        $availableImageIds = $document->format === 'image'
            ? array_map(static fn ($image): string => $image->id, $document->images)
            : $chunk->imageIds;
        $availableImages = $this->availableImages($document, $availableImageIds);

        try {
            $raw = $this->llm->generate(new CourseImportGenerationRequest(
                importId: $importId,
                userId: $userId,
                originalName: $import->originalName,
                format: $import->extension,
                chunkIndex: $chunk->index,
                chunkCount: $totalChunks,
                chunkHtml: $chunk->html,
                availableImages: $availableImages,
                visionImages: $visionImages,
                previousLessonTitle: $previousTitle,
                previousTail: $previousTail,
                instructions: $instructions,
            ));
        } catch (CourseImportFailure $e) {
            if ($e->errorCode !== 'llm_response_truncated' || $depth >= self::MAX_SPLIT_DEPTH) {
                throw $e;
            }

            $parts = $this->chunker->split($chunk);

            if ($parts === []) {
                throw $e;
            }

            foreach ($parts as $part) {
                $this->generateChunk(
                    userId: $userId,
                    importId: $importId,
                    import: $import,
                    document: $document,
                    totalChunks: $totalChunks,
                    chunk: $part,
                    depth: $depth + 1,
                    lessons: $lessons,
                    warnings: $warnings,
                    comments: $comments,
                    instructions: $instructions,
                    previousTitle: $previousTitle,
                    previousTail: $previousTail,
                );
            }

            return;
        }

        $comments = array_merge($comments, $this->extractComments($raw));

        $knownImageIds = $document->format === 'image'
            ? array_values(array_unique(array_merge(
                $chunk->imageIds,
                array_map(static fn ($image): string => $image->id, $document->images),
            )))
            : $chunk->imageIds;

        $normalized = $this->normalizer->normalizeChunk($raw, $knownImageIds);
        $lessons = $this->normalizer->merge($lessons, $normalized['lessons']);
        $warnings = array_merge($warnings, $normalized['warnings']);

        $plain = $this->plainText($chunk->html);
        $previousTail = mb_substr($plain, max(0, mb_strlen($plain) - 800));
        $previousTitle = $this->lastLessonTitle($lessons) ?? $previousTitle;
    }

    /**
     * @return array{document: CourseImportPreparedDocument, warnings: list<string>}
     */
    private function preparePageVisuals(
        int $userId,
        string $importId,
        CourseImport $import,
        CourseImportPreparedDocument $document,
        ?string $instructions,
    ): array {
        $page = $document->pageImage(1);

        if ($page === null) {
            return [
                'document' => $document,
                'warnings' => ['Страница для визуального анализа не найдена.'],
            ];
        }

        $binary = $this->storage->readWorkFile($userId, $importId, $page->path);

        if ($binary === null) {
            return [
                'document' => $document,
                'warnings' => ['Не удалось прочитать изображение страницы для анализа иллюстраций.'],
            ];
        }

        $result = $this->visualHarness->analyze(new HarnessPageRequest(
            importId: $importId,
            userId: $userId,
            originalName: $import->originalName,
            page: 1,
            imageBinary: $binary,
            mime: $page->mime,
            instructions: $instructions,
        ));

        $imported = $this->visualAssets->import($userId, $importId, $document, $result);

        return [
            'document' => $imported['document'],
            'warnings' => array_merge($result->warnings, $imported['warnings']),
        ];
    }

    /**
     * Полный скан-страница не должен быть доступен как иллюстрация. Старые
     * prepared.json могли содержать его в images — убираем такие картинки и
     * оставляем только маркеры страниц; иллюстрации готовит course_import_harness.
     */
    private function withoutPageScanImage(CourseImportPreparedDocument $document): CourseImportPreparedDocument
    {
        $pagePaths = array_map(static fn ($page): string => $page->path, $document->pages);
        $images = array_values(array_filter(
            $document->images,
            static fn ($image): bool => ! in_array($image->path, $pagePaths, true),
        ));
        $html = '';

        foreach ($document->pages as $page) {
            $html .= '<div data-import-page="'.$page->page.'"></div>';
        }

        if ($images === $document->images && $html === $document->html) {
            return $document;
        }

        return new CourseImportPreparedDocument(
            format: $document->format,
            html: $html,
            images: $images,
            pages: $document->pages,
            pageCount: $document->pageCount,
            warnings: $document->warnings,
        );
    }

    /**
     * @param  array{embeddedImageIds: list<string>, pageNumbers: list<int>}  $plan
     * @param  list<string>  $warnings
     * @return list<CourseImportLlmImage>
     */
    private function visionImages(
        int $userId,
        string $importId,
        CourseImportPreparedDocument $document,
        array $plan,
        array &$warnings,
    ): array {
        $images = [];
        $maxBytes = (int) config('course_import.images.llm_max_bytes', 5242880);

        foreach ($plan['embeddedImageIds'] as $imageId) {
            $image = $document->image($imageId);

            if ($image === null) {
                continue;
            }

            $binary = $this->storage->readWorkFile($userId, $importId, $image->path);

            if ($binary === null) {
                $warnings[] = 'Не удалось прочитать изображение из временной папки.';

                continue;
            }

            if (strlen($binary) > $maxBytes) {
                continue;
            }

            $images[] = new CourseImportLlmImage(
                key: $image->id,
                label: 'Изображение '.$image->id,
                mime: $image->mime,
                base64: base64_encode($binary),
            );
        }

        foreach ($plan['pageNumbers'] as $pageNumber) {
            $page = $document->pageImage($pageNumber);

            if ($page === null) {
                continue;
            }

            $binary = $this->storage->readWorkFile($userId, $importId, $page->path);

            if ($binary === null) {
                $warnings[] = 'Не удалось прочитать страницу PDF для распознавания.';

                continue;
            }

            $images[] = new CourseImportLlmImage(
                key: 'page_'.$pageNumber,
                label: 'Страница '.$pageNumber,
                mime: $page->mime,
                base64: base64_encode($binary),
            );
        }

        return $images;
    }

    /**
     * @param  list<string>  $imageIds
     * @return list<array{id: string, page: int|null, mime: string, description: string|null, legend: string|null, role: string|null}>
     */
    private function availableImages(CourseImportPreparedDocument $document, array $imageIds): array
    {
        $available = [];

        foreach ($imageIds as $imageId) {
            $image = $document->image($imageId);

            if ($image !== null) {
                $available[] = [
                    'id' => $image->id,
                    'page' => $image->page,
                    'mime' => $image->mime,
                    'description' => $image->description,
                    'legend' => $image->legend,
                    'role' => $image->role,
                ];
            }
        }

        return $available;
    }

    /**
     * @param  list<string>  $warnings
     */
    private function resolveEffectiveInstructions(CourseImport $import, array &$warnings): ?string
    {
        $instructions = $import->instructions();

        if ($instructions === null || trim($instructions) === '') {
            return null;
        }

        $estimatedChunks = max(0, (int) ($import->estimate()?->source->chunks ?? 0));

        if (! $this->shouldFilterInstructions($instructions, $estimatedChunks)) {
            return $instructions;
        }

        try {
            return $this->instructionFilter->filter(new CourseImportInstructionFilterRequest(
                importId: $import->id,
                userId: $import->userId,
                originalName: $import->originalName,
                instructions: $instructions,
            ));
        } catch (Throwable $e) {
            Log::warning('Course import instruction filter failed', [
                'import_id' => $import->id,
                'error' => $e->getMessage(),
            ]);

            $warnings[] = 'Не удалось отфильтровать дополнительные указания; используется исходный текст.';

            return $instructions;
        }
    }

    private function shouldFilterInstructions(string $instructions, int $estimatedChunks): bool
    {
        if (! (bool) config('course_import.instructions.filter.enabled', true)) {
            return false;
        }

        $minChars = max(1, (int) config('course_import.instructions.filter.min_chars', 400));
        $minChunks = max(1, (int) config('course_import.instructions.filter.min_chunks', 5));

        return mb_strlen($instructions) >= $minChars || $estimatedChunks >= $minChunks;
    }

    private function persistEffectiveInstructions(int $userId, string $importId, ?string $effective): void
    {
        $this->imports->update(
            $userId,
            $importId,
            function (CourseImport $current) use ($effective): CourseImport {
                if ($current->status() !== CourseImportStatus::Processing) {
                    throw new CourseImportCanceled('Course import is no longer processing.');
                }

                $current->setEffectiveInstructions($effective, $this->clock->now());

                return $current;
            },
        );
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return list<string>
     */
    private function extractComments(array $raw): array
    {
        $rawComments = $raw['comments'] ?? [];

        if (is_string($rawComments)) {
            $rawComments = [$rawComments];
        }

        if (! is_array($rawComments)) {
            return [];
        }

        $comments = [];

        foreach ($rawComments as $comment) {
            if (! is_string($comment)) {
                continue;
            }

            $cleaned = $this->cleanComment($comment);

            if ($cleaned !== '') {
                $comments[] = $cleaned;
            }
        }

        return $comments;
    }

    /**
     * @param  list<string>  $comments
     * @return list<string>
     */
    private function normalizeComments(array $comments): array
    {
        $unique = [];

        foreach ($comments as $comment) {
            $cleaned = $this->cleanComment($comment);

            if ($cleaned !== '' && ! in_array($cleaned, $unique, true)) {
                $unique[] = $cleaned;
            }
        }

        return array_slice($unique, 0, 100);
    }

    private function cleanComment(string $comment): string
    {
        $comment = html_entity_decode(strip_tags($comment), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $comment = preg_replace('/\s+/u', ' ', $comment) ?? $comment;

        return mb_substr(trim($comment), 0, 600);
    }

    /**
     * @param  list<array<string, mixed>>  $lessons
     */
    private function lastLessonTitle(array $lessons): ?string
    {
        for ($index = count($lessons) - 1; $index >= 0; $index--) {
            $title = $lessons[$index]['title'] ?? null;

            if (is_string($title) && $title !== '') {
                return $title;
            }
        }

        return null;
    }

    private function plainText(string $html): string
    {
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }

    private function ensureProcessing(int $userId, string $importId): void
    {
        $current = $this->imports->find($userId, $importId);

        if ($current === null) {
            throw new CourseImportNotFound('Course import not found.');
        }

        if ($current->status() !== CourseImportStatus::Processing) {
            throw new CourseImportCanceled('Course import is no longer processing.');
        }

        if ($current->isExpired($this->clock->now())) {
            throw new CourseImportExpired('Import has expired.');
        }
    }

    private function setProgress(int $userId, string $importId, CourseImportProgress $progress): void
    {
        $this->imports->update(
            $userId,
            $importId,
            function (CourseImport $current) use ($progress): CourseImport {
                if ($current->status() !== CourseImportStatus::Processing) {
                    throw new CourseImportCanceled('Course import is no longer processing.');
                }

                $current->setProgress($progress, $this->clock->now());

                return $current;
            },
        );
    }
}
