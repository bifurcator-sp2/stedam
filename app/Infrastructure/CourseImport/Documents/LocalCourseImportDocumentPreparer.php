<?php

declare(strict_types=1);

namespace App\Infrastructure\CourseImport\Documents;

use App\Application\CourseImport\DTO\CourseImportPreparedDocument;
use App\Application\CourseImport\Ports\CourseImportDocumentPreparerInterface;
use App\Domain\CourseImport\Exceptions\CourseImportFailure;
use RuntimeException;
use Throwable;

/**
 * Выбор парсера по расширению и сохранение/чтение work/prepared.json.
 * prepared.json хранит HTML и метаданные картинок; сами файлы лежат рядом
 * в work/images и work/pages.
 */
final class LocalCourseImportDocumentPreparer implements CourseImportDocumentPreparerInterface
{
    public function __construct(
        private readonly DocxDocumentParser $docx,
        private readonly DocDocumentParser $doc,
        private readonly HtmlDocumentParser $html,
        private readonly PdfDocumentParser $pdf,
        private readonly ImageDocumentParser $image,
    ) {}

    public function prepare(string $sourcePath, string $extension, string $workDir): CourseImportPreparedDocument
    {
        if (! is_file($sourcePath) || ! is_readable($sourcePath)) {
            throw new CourseImportFailure('source_missing', 'Исходный файл не найден.');
        }

        if (! is_dir($workDir) && ! @mkdir($workDir, 0775, true) && ! is_dir($workDir)) {
            throw new RuntimeException('Cannot create course import work directory.');
        }

        $extension = strtolower($extension);

        $isImage = in_array(
            $extension,
            (array) config('course_import.uploads.image_extensions', []),
            true,
        );

        $document = match (true) {
            $isImage => $this->image->parse($sourcePath, $workDir),
            $extension === 'docx' => $this->docx->parse($sourcePath, $workDir),
            $extension === 'doc' => $this->doc->parse($sourcePath, $workDir),
            $extension === 'pdf' => $this->pdf->parse($sourcePath, $workDir),
            $extension === 'html', $extension === 'htm' => $this->html->parse($sourcePath, $workDir),
            default => throw new CourseImportFailure(
                'unsupported_format',
                'Поддерживаются doc, docx, pdf, html и изображения страниц (jpg, jpeg, png, webp, gif, bmp).',
            ),
        };

        return $document;
    }

    public function save(string $workDir, CourseImportPreparedDocument $document): void
    {
        $json = json_encode(
            $document->toArray(),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );

        $path = $workDir.'/prepared.json';
        $temporary = $path.'.tmp.'.bin2hex(random_bytes(4));

        if (@file_put_contents($temporary, $json, LOCK_EX) === false) {
            throw new RuntimeException('Cannot write prepared document.');
        }

        if (! @rename($temporary, $path)) {
            @unlink($temporary);
            throw new RuntimeException('Cannot replace prepared document.');
        }
    }

    public function load(string $workDir): ?CourseImportPreparedDocument
    {
        $path = $workDir.'/prepared.json';

        if (! is_file($path)) {
            return null;
        }

        $json = @file_get_contents($path);

        if (! is_string($json) || $json === '') {
            return null;
        }

        try {
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

            if (! is_array($data)) {
                return null;
            }

            return CourseImportPreparedDocument::fromArray($data);
        } catch (Throwable) {
            return null;
        }
    }
}
