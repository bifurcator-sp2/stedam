<?php

declare(strict_types=1);

namespace App\Infrastructure\CourseImport\Documents;

use App\Application\CourseImport\DTO\CourseImportPreparedDocument;
use App\Application\CourseImport\DTO\CourseImportPreparedImage;
use App\Application\CourseImport\DTO\CourseImportPreparedPdfPart;
use App\Application\CourseImport\Services\PdfPartPlanner;
use App\Domain\CourseImport\Exceptions\CourseImportFailure;

/**
 * PDF → HTML для LLM + рендеры страниц (vision) + встроенные картинки.
 *
 * poppler-utils: pdfinfo (метаданные), pdftotext (текст), pdfimages
 * (встроенные изображения), pdftoppm (JPEG страниц). Формулы, которые
 * в PDF остаются картинками/вектором, модель читает со страницы.
 */
final class PdfDocumentParser
{
    public function __construct(
        private readonly DocumentCommandRunner $commands,
        private readonly PdfOutlineExtractor $outlineExtractor,
        private readonly PdfPartPlanner $partPlanner,
    ) {}

    public function parse(string $sourcePath, string $workDir): CourseImportPreparedDocument
    {
        $pdfinfo = $this->requireBinary('pdfinfo', 'Утилита pdfinfo (poppler-utils) не установлена.');
        $pdftotext = $this->requireBinary('pdftotext', 'Утилита pdftotext (poppler-utils) не установлена.');

        $info = $this->commands->run(
            [$pdfinfo, $sourcePath],
            'pdf_extraction_failed',
            'Не удалось прочитать PDF-файл.',
        );

        if (preg_match('/^Encrypted:\s+yes\s*$/mi', $info) === 1) {
            throw new CourseImportFailure(
                'document_encrypted',
                'PDF-файл защищён паролем. Загрузите файл без пароля.',
            );
        }

        if (preg_match('/^Pages:\s+(\d+)/mi', $info, $matches) !== 1) {
            throw new CourseImportFailure('invalid_pdf', 'Не удалось определить число страниц PDF.');
        }

        $pageCount = (int) $matches[1];
        $maxPages = (int) config('course_import.limits.max_pages', 1000);

        if ($pageCount < 1) {
            throw new CourseImportFailure('invalid_pdf', 'В PDF-файле нет страниц.');
        }

        if ($pageCount > $maxPages) {
            throw new CourseImportFailure(
                'too_many_pages',
                "В PDF больше {$maxPages} страниц. Разделите документ на части.",
            );
        }

        // Мелкие декоративные изображения отсеиваем по порогу; это не
        // должно мешать формулам (они распознаются со страницы).
        $assets = new DocumentAssetCollector(
            workDir: $workDir,
            minWidth: (int) config('course_import.images.min_width', 32),
            minHeight: (int) config('course_import.images.min_height', 32),
            maxImages: (int) config('course_import.limits.max_images', 300),
            maxImageBytes: (int) config('course_import.images.max_bytes', 10485760),
        );

        $maxPartPages = max(1, (int) config('course_import.pdf.parts.max_pages', 200));
        $pdfParts = $this->planParts($sourcePath, $pageCount, $maxPartPages, $assets);

        $rawText = $this->commands->run(
            [$pdftotext, '-layout', '-enc', 'UTF-8', $sourcePath, '-'],
            'pdf_extraction_failed',
            'Не удалось извлечь текст из PDF.',
        );

        $plainText = trim(preg_replace('/\s+/u', ' ', $rawText) ?? $rawText);
        $textCharacters = mb_strlen($plainText);
        $textCharactersPerPage = $textCharacters / max(1, $pageCount);
        $skipEmbeddedImages = (bool) config('course_import.pdf.scan.skip_embedded_images', true)
            && (bool) config('course_import.pdf.render_pages_to_llm', true)
            && $pageCount > $maxPartPages
            && $textCharactersPerPage < (float) config('course_import.pdf.scan.text_chars_per_page', 200);

        $pageTexts = explode("\f", $rawText);
        $pageTexts = array_pad($pageTexts, $pageCount, '');

        $pageHtml = [];

        for ($page = 1; $page <= $pageCount; $page++) {
            $text = $pageTexts[$page - 1] ?? '';
            $paragraphs = $this->paragraphs($text);
            $html = '';

            foreach ($paragraphs as $paragraph) {
                $html .= '<p>'.nl2br(
                    htmlspecialchars($paragraph, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8'),
                    false,
                ).'</p>';
            }

            $pageHtml[$page] = $html;
        }

        if ($skipEmbeddedImages) {
            $assets->warnings[] = 'PDF распознан как скан: встроенные изображения не извлекались; содержимое передаётся через рендеры страниц.';
            $extractedImages = [];
        } else {
            $pdfimages = $this->requireBinary('pdfimages', 'Утилита pdfimages (poppler-utils) не установлена.');
            $extractedImages = $this->extractImages($pdfimages, $sourcePath, $workDir, $assets);
        }

        foreach ($extractedImages as $extractedImage) {
            $page = $extractedImage->page ?? 1;

            if (! isset($pageHtml[$page])) {
                $pageHtml[$page] = '';
            }

            $pageHtml[$page] .= '<figure><img data-import-image="'.$extractedImage->id.'" alt=""></figure>';
        }

        $pages = [];

        if ((bool) config('course_import.pdf.render_pages_to_llm', true)) {
            $pdftoppm = $this->requireBinary('pdftoppm', 'Утилита pdftoppm (poppler-utils) не установлена.');
            $rendered = $this->renderPages($pdftoppm, $sourcePath, $workDir, $pageCount);

            foreach ($rendered as $page => $path) {
                $pages[] = $assets->addPageImage($page, $path);
            }
        }

        $html = '';

        foreach ($pageHtml as $page => $content) {
            $html .= '<div data-import-page="'.$page.'">'.$content.'</div>';
        }

        if (trim(strip_tags($html)) === '' && $assets->images() === [] && $pages === []) {
            throw new CourseImportFailure('empty_document', 'В PDF не найден текст и не удалось отрисовать страницы.');
        }

        if (trim(strip_tags($html)) === '') {
            $assets->warnings[] = 'Текст PDF не распознан: содержимое извлекается по изображениям страниц.';
        }

        return new CourseImportPreparedDocument(
            format: 'pdf',
            html: $html,
            images: $assets->images(),
            pages: $pages,
            pageCount: $pageCount,
            warnings: $assets->warnings,
            pdfParts: $pdfParts,
        );
    }

    /**
     * @return list<CourseImportPreparedPdfPart>
     */
    private function planParts(
        string $sourcePath,
        int $pageCount,
        int $maxPartPages,
        DocumentAssetCollector $assets,
    ): array {
        if ($pageCount <= $maxPartPages) {
            return $this->partPlanner->plan($pageCount, [], $maxPartPages);
        }

        $outline = [];
        $outlineFailed = false;

        try {
            $outline = $this->outlineExtractor->extract($sourcePath);
        } catch (CourseImportFailure) {
            $outlineFailed = true;
            $assets->warnings[] = 'Не удалось прочитать закладки PDF; части сформированы по страницам.';
        }

        if ($outline === [] && ! $outlineFailed) {
            $assets->warnings[] = 'Закладки PDF не найдены; части сформированы по страницам.';
        }

        return $this->partPlanner->plan($pageCount, $outline, $maxPartPages);
    }

    /**
     * @return list<CourseImportPreparedImage>
     */
    private function extractImages(
        string $pdfimages,
        string $sourcePath,
        string $workDir,
        DocumentAssetCollector $assets,
    ): array {
        $prefix = $workDir.'/images/pdf';

        try {
            $this->commands->run(
                [$pdfimages, '-png', '-p', $sourcePath, $prefix],
                'pdf_extraction_failed',
                'Не удалось извлечь изображения из PDF.',
            );
        } catch (CourseImportFailure) {
            // Текст и рендеры страниц важнее; без pdfimages документ ещё
            // можно обработать через vision.
            $assets->warnings[] = 'Не удалось извлечь встроенные изображения PDF.';

            return [];
        }

        $files = glob($prefix.'-*.png') ?: [];
        $result = [];

        usort($files, static function (string $left, string $right): int {
            if (preg_match('/-(\d+)-(\d+)\.png$/', $left, $leftMatch) === 1
                && preg_match('/-(\d+)-(\d+)\.png$/', $right, $rightMatch) === 1
            ) {
                return [(int) $leftMatch[1], (int) $leftMatch[2]] <=> [(int) $rightMatch[1], (int) $rightMatch[2]];
            }

            return strcmp($left, $right);
        });

        foreach ($files as $file) {
            if (preg_match('/-(\d+)-(\d+)\.png$/', $file, $matches) !== 1) {
                @unlink($file);

                continue;
            }

            $page = max(1, (int) $matches[1]);
            $image = $assets->addImageFromFile($file, $page);

            @unlink($file);

            if ($image !== null) {
                $result[] = $image;
            }
        }

        return $result;
    }

    /**
     * @return array<int, string> page → путь относительно work/
     */
    private function renderPages(string $pdftoppm, string $sourcePath, string $workDir, int $pageCount): array
    {
        $prefix = $workDir.'/pages/page';

        $this->commands->run(
            [
                $pdftoppm,
                '-jpeg',
                '-r',
                (string) (int) config('course_import.pdf.render_dpi', 110),
                '-jpegopt',
                'quality='.(int) config('course_import.pdf.jpeg_quality', 75),
                $sourcePath,
                $prefix,
            ],
            'pdf_render_failed',
            'Не удалось отрисовать страницы PDF для распознавания формул.',
        );

        $files = glob($prefix.'-*.jpg') ?: [];
        $pages = [];

        foreach ($files as $file) {
            if (preg_match('/page-(\d+)\.jpg$/', $file, $matches) !== 1) {
                continue;
            }

            $pages[(int) $matches[1]] = 'pages/'.basename($file);
        }

        ksort($pages);

        if (count($pages) === 0) {
            throw new CourseImportFailure('pdf_render_failed', 'Не удалось отрисовать страницы PDF.');
        }

        // Отрисованы не все страницы — это ошибка, иначе курс потеряет
        // часть материала без предупреждения.
        if (count($pages) < $pageCount || count($pages) === 0) {
            throw new CourseImportFailure('pdf_render_failed', 'Отрисованы не все страницы PDF.');
        }

        return $pages;
    }

    /**
     * @return list<string>
     */
    private function paragraphs(string $text): array
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = trim($text);

        if ($text === '') {
            return [];
        }

        $parts = preg_split('/\n\s*\n/u', $text) ?: [$text];
        $result = [];

        foreach ($parts as $part) {
            $part = trim($part);

            if ($part !== '') {
                $result[] = $part;
            }
        }

        return $result;
    }

    private function requireBinary(string $key, string $message): string
    {
        $binary = $this->commands->find((string) config('course_import.binaries.'.$key, $key));

        if ($binary === null) {
            throw new CourseImportFailure('tool_missing', $message);
        }

        return $binary;
    }
}
