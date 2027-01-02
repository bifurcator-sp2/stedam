<?php

declare(strict_types=1);

namespace App\Infrastructure\CourseImport\Documents;

use App\Application\CourseImport\DTO\CourseImportPreparedImage;
use App\Application\CourseImport\DTO\CourseImportPreparedPage;
use App\Domain\CourseImport\Exceptions\CourseImportFailure;
use RuntimeException;

/**
 * Копит картинки и страницы документа в work/ и выдаёт им стабильные ID.
 * Один экземпляр на документ, поэтому ID уникальны в его пределах.
 */
final class DocumentAssetCollector
{
    /** @var list<CourseImportPreparedImage> */
    private array $images = [];

    /** @var list<CourseImportPreparedPage> */
    private array $pages = [];

    private int $nextImageNumber = 1;

    /** @var list<string> */
    public array $warnings = [];

    public function __construct(
        private readonly string $workDir,
        private readonly int $minWidth,
        private readonly int $minHeight,
        private readonly int $maxImages,
        private readonly int $maxImageBytes,
    ) {
        @mkdir($this->workDir.'/images', 0775, true);
        @mkdir($this->workDir.'/pages', 0775, true);
    }

    /**
     * Регистрирует картинку из бинарных данных. Возвращает null, если это
     * не поддерживаемое изображение или оно слишком маленькое.
     */
    public function addImageFromString(string $binary, ?int $page = null, ?string $hintName = null): ?CourseImportPreparedImage
    {
        if ($binary === '' || strlen($binary) > $this->maxImageBytes) {
            return null;
        }

        $size = @getimagesizefromstring($binary);

        if (! is_array($size)) {
            return null;
        }

        [$width, $height] = [(int) $size[0], (int) $size[1]];
        $mime = (string) ($size['mime'] ?? '');

        if ($width < $this->minWidth || $height < $this->minHeight) {
            return null;
        }

        $extension = $this->extensionForMime($mime);

        if ($extension === null) {
            return null;
        }

        if (count($this->images) >= $this->maxImages) {
            throw new CourseImportFailure(
                'too_many_images',
                'В документе слишком много изображений. Загрузите файл меньшего объёма.',
            );
        }

        $id = sprintf('img_%04d', $this->nextImageNumber++);
        $basename = $id.'.'.$extension;
        $relativePath = 'images/'.$basename;
        $absolute = $this->workDir.'/'.$relativePath;

        if (@file_put_contents($absolute, $binary) === false) {
            throw new RuntimeException("Cannot write extracted image: {$basename}.");
        }

        $image = new CourseImportPreparedImage(
            id: $id,
            path: $relativePath,
            mime: $mime,
            page: $page,
            width: $width,
            height: $height,
            bytes: strlen($binary),
        );

        $this->images[] = $image;

        return $image;
    }

    public function addImageFromFile(string $path, ?int $page = null): ?CourseImportPreparedImage
    {
        if (! is_file($path) || ! is_readable($path)) {
            return null;
        }

        $binary = @file_get_contents($path);

        return is_string($binary) ? $this->addImageFromString($binary, $page) : null;
    }

    public function addPageImage(int $page, string $workRelativePath): CourseImportPreparedPage
    {
        $pageImage = new CourseImportPreparedPage(
            page: $page,
            path: $workRelativePath,
            mime: 'image/jpeg',
        );

        $this->pages[] = $pageImage;

        return $pageImage;
    }

    /**
     * @return list<CourseImportPreparedImage>
     */
    public function images(): array
    {
        return $this->images;
    }

    /**
     * @return list<CourseImportPreparedPage>
     */
    public function pages(): array
    {
        return $this->pages;
    }

    private function extensionForMime(string $mime): ?string
    {
        return match ($mime) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
            'image/bmp' => 'bmp',
            default => null,
        };
    }
}
