<?php

declare(strict_types=1);

namespace App\Infrastructure\CourseImport\Documents;

use App\Application\CourseImport\DTO\CourseImportPreparedDocument;
use App\Application\CourseImport\DTO\CourseImportPreparedPage;
use App\Domain\CourseImport\Exceptions\CourseImportFailure;
use RuntimeException;

/**
 * Одна загруженная картинка — одна страница документа. Страница целиком
 * уходит vision-модели как рендер, но не становится доступной иллюстрацией:
 * иначе модель вставляет в блоки полный скан. Иллюстрации со страницы
 * выделяются отдельно (bbox) на этапе генерации и вырезаются в work/images.
 */
final class ImageDocumentParser
{
    /** @var array<string, string> */
    private const MIME_EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        'image/bmp' => 'bmp',
    ];

    public function parse(string $sourcePath, string $workDir): CourseImportPreparedDocument
    {
        $maxImageBytes = (int) config('course_import.images.max_bytes', 10485760);
        $size = @filesize($sourcePath);

        if (! is_int($size) || $size <= 0) {
            throw new CourseImportFailure('invalid_image', 'Не удалось прочитать изображение страницы.');
        }

        if ($size > $maxImageBytes) {
            throw new CourseImportFailure(
                'invalid_image',
                'Изображение страницы слишком большое: допустимо не более '
                .(int) round($maxImageBytes / 1048576).' МБ.',
            );
        }

        $info = @getimagesize($sourcePath);
        $mime = is_array($info) ? (string) ($info['mime'] ?? '') : '';
        $width = is_array($info) ? (int) $info[0] : 0;
        $height = is_array($info) ? (int) $info[1] : 0;
        $extension = self::MIME_EXTENSIONS[$mime] ?? null;

        if (
            $extension === null
            || $width < (int) config('course_import.images.min_width', 32)
            || $height < (int) config('course_import.images.min_height', 32)
        ) {
            throw new CourseImportFailure(
                'invalid_image',
                'Файл не является поддерживаемым изображением страницы (jpg, png, webp, gif, bmp).',
            );
        }

        $binary = @file_get_contents($sourcePath);

        if (! is_string($binary) || $binary === '') {
            throw new CourseImportFailure('invalid_image', 'Не удалось прочитать изображение страницы.');
        }

        $relativePath = 'pages/page-1.'.$extension;
        $absolute = $workDir.'/'.$relativePath;

        if (! is_dir(dirname($absolute)) && ! @mkdir(dirname($absolute), 0775, true) && ! is_dir(dirname($absolute))) {
            throw new RuntimeException('Cannot create course import pages directory.');
        }

        if (@file_put_contents($absolute, $binary) === false) {
            throw new RuntimeException('Cannot write page image.');
        }

        return new CourseImportPreparedDocument(
            format: 'image',
            html: '<div data-import-page="1"></div>',
            images: [],
            pages: [new CourseImportPreparedPage(1, $relativePath, $mime)],
            pageCount: 1,
        );
    }
}
