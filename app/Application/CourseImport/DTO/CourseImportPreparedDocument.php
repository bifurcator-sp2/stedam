<?php

declare(strict_types=1);

namespace App\Application\CourseImport\DTO;

use InvalidArgumentException;

/**
 * Нормализованный документ после извлечения. HTML предназначен только для
 * LLM: в нём есть <img data-import-image="img_..."> и ссылки на картинки
 * work/images. Итоговый course.json собирается отдельно и проходит санитайзер.
 */
final readonly class CourseImportPreparedDocument
{
    /**
     * @param  list<CourseImportPreparedImage>  $images
     * @param  list<CourseImportPreparedPage>  $pages
     * @param  list<string>  $warnings
     * @param  list<CourseImportPreparedPdfPart>  $pdfParts
     */
    public function __construct(
        public string $format,
        public string $html,
        public array $images,
        public array $pages,
        public int $pageCount,
        public array $warnings = [],
        public array $pdfParts = [],
    ) {
        if ($format === '' || $pageCount < 0) {
            throw new InvalidArgumentException('Invalid prepared document.');
        }
    }

    public function image(string $id): ?CourseImportPreparedImage
    {
        foreach ($this->images as $image) {
            if ($image->id === $id) {
                return $image;
            }
        }

        return null;
    }

    public function pageImage(int $page): ?CourseImportPreparedPage
    {
        foreach ($this->pages as $pageImage) {
            if ($pageImage->page === $page) {
                return $pageImage;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'format' => $this->format,
            'html' => $this->html,
            'images' => array_map(
                static fn (CourseImportPreparedImage $image): array => $image->toArray(),
                $this->images,
            ),
            'pages' => array_map(
                static fn (CourseImportPreparedPage $page): array => $page->toArray(),
                $this->pages,
            ),
            'page_count' => $this->pageCount,
            'warnings' => $this->warnings,
            'pdf_parts' => array_map(
                static fn (CourseImportPreparedPdfPart $part): array => $part->toArray(),
                $this->pdfParts,
            ),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $images = $data['images'] ?? [];
        $pages = $data['pages'] ?? [];
        $warnings = $data['warnings'] ?? [];
        $pdfParts = $data['pdf_parts'] ?? [];

        if (! is_array($images) || ! is_array($pages) || ! is_array($warnings) || ! is_array($pdfParts)) {
            throw new InvalidArgumentException('Prepared document collections must be arrays.');
        }

        return new self(
            format: (string) ($data['format'] ?? ''),
            html: (string) ($data['html'] ?? ''),
            images: array_map(
                static function (mixed $image): CourseImportPreparedImage {
                    if (! is_array($image)) {
                        throw new InvalidArgumentException('Prepared image must be an object.');
                    }

                    return CourseImportPreparedImage::fromArray($image);
                },
                array_values($images),
            ),
            pages: array_map(
                static function (mixed $page): CourseImportPreparedPage {
                    if (! is_array($page)) {
                        throw new InvalidArgumentException('Prepared page must be an object.');
                    }

                    return CourseImportPreparedPage::fromArray($page);
                },
                array_values($pages),
            ),
            pageCount: (int) ($data['page_count'] ?? 0),
            warnings: array_values(array_filter(
                $warnings,
                static fn (mixed $warning): bool => is_string($warning) && $warning !== '',
            )),
            pdfParts: array_map(
                static function (mixed $part): CourseImportPreparedPdfPart {
                    if (! is_array($part)) {
                        throw new InvalidArgumentException('Prepared PDF part must be an object.');
                    }

                    return CourseImportPreparedPdfPart::fromArray($part);
                },
                array_values($pdfParts),
            ),
        );
    }
}
