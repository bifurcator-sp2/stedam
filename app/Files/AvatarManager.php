<?php

namespace App\Files;

use App\Enums\FilePurpose;
use App\Models\FileSet;
use App\Models\User;
use Bifurcator\FileSets\Contracts\FileUrlResolver;
use Bifurcator\FileSets\FileStorageKeys;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Intervention\Image\Laravel\Facades\Image;
use RuntimeException;

/**
 * Сохранение аватаров пользователей через FileSet пакета file-sets.
 *
 * Полное изображение — до 1024×1024, иконка — ровно 256×256.
 * Файлы переносятся в store-диск из config('file-sets.store_disk')
 * (в проекте это s3_public).
 */
class AvatarManager
{
    public const FULL_SIZE = 1024;

    public const ICON_SIZE = 256;

    /**
     * @return array{url: string, thumbnail: string|null}
     */
    public function store(User $user, UploadedFile $file): array
    {
        [$ext, $full, $icon] = $this->render($file);

        $name = Str::random(40).'.'.$ext;

        return $this->storeFiles(
            $user,
            $name,
            $full,
            $this->thumbnailName($name),
            $icon,
        );
    }

    /**
     * Сохраняет сгенерированный SVG-аватар как обычный FileSet пользователя.
     *
     * Иконка и полная версия — один и тот же SVG: он векторный, поэтому
     * фронтенду всё равно, какой файл показывать. Имя файла — хеш
     * содержимого SVG: одинаковый SVG не создаёт дублей, а новый
     * случайный seed даёт новый файл.
     *
     * @return array{url: string, thumbnail: string|null}
     */
    public function storeSvg(User $user, string $svg): array
    {
        $name = 'dicebear_'.substr(hash('sha256', $svg), 0, 32).'.svg';

        return $this->storeFiles(
            $user,
            $name,
            $svg,
            $this->thumbnailName($name),
            $svg,
        );
    }

    /**
     * @return array{url: string, thumbnail: string|null}
     */
    private function storeFiles(
        User $user,
        string $name,
        string $full,
        string $iconName,
        string $icon,
    ): array {
        /** @var FileSet $fileSet */
        $fileSet = $user->fileSet(FilePurpose::Avatar);

        $tempStorage = app(FileStorageKeys::TEMP);
        $tempDir = $fileSet->tempDir();

        // Временная папка принадлежит одному FileSet, но не зачищается
        // после неудачной попытки. Чистим её, чтобы moveTempToStore не
        // перенёс в store хвосты прошлых загрузок.
        $tempStorage->deleteDirectory($tempDir);
        $tempStorage->makeDirectory($tempDir);

        $written = $tempStorage->put("{$tempDir}/{$name}", $full)
            && $tempStorage->put("{$tempDir}/{$iconName}", $icon);

        if (! $written) {
            $tempStorage->deleteDirectory($tempDir);

            throw new RuntimeException('Не удалось сохранить аватар во временное хранилище.');
        }

        $tempUrl = app(FileUrlResolver::class)->tempUrl("{$tempDir}/{$name}");

        // syncFilesFromRequest переносит temp → store и удаляет прежние
        // изображения, которых нет во входящем списке.
        try {
            $fileSet->syncFilesFromRequest([['url' => $tempUrl]], null);
        } catch (\Throwable $e) {
            $tempStorage->deleteDirectory($tempDir);

            throw $e;
        }

        $avatar = $user->avatar();

        if ($avatar === null) {
            throw new RuntimeException('Аватар не сохранился: FileSet не содержит изображения.');
        }

        return $avatar;
    }

    private function thumbnailName(string $name): string
    {
        return 'thumb_'.$name;
    }

    public function delete(User $user): void
    {
        /** @var FileSet|null $fileSet */
        $fileSet = $user->findFileSet(FilePurpose::Avatar);

        if (! $fileSet) {
            return;
        }

        $fileSet->deleteAllFiles();
        $fileSet->images = null;
        $fileSet->files = null;
        $fileSet->saveQuietly();
    }

    /**
     * Режет и кодирует изображение в полную версию и иконку.
     *
     * @return array{0: string, 1: string, 2: string} [расширение, полное, иконка]
     */
    private function render(UploadedFile $file): array
    {
        $contents = file_get_contents($file->getRealPath());

        if ($contents === false) {
            throw new \InvalidArgumentException('Не удалось прочитать загруженный файл.');
        }

        $ext = match ($file->getMimeType()) {
            'image/jpeg', 'image/jpg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => throw new \InvalidArgumentException('Поддерживаются только JPEG, PNG и WebP.'),
        };

        try {
            $full = Image::decode($contents)->scaleDown(
                width: self::FULL_SIZE,
                height: self::FULL_SIZE,
            );

            // Иконка всегда квадратная: при необходимости обрезаем по центру.
            $icon = Image::decode($contents)->cover(self::ICON_SIZE, self::ICON_SIZE);

            $quality = (int) config('file-sets.image_quality', 85);

            return [
                $ext,
                (string) $full->encodeUsingFileExtension($ext, quality: $quality),
                (string) $icon->encodeUsingFileExtension($ext, quality: $quality),
            ];
        } catch (\Throwable $e) {
            throw new \InvalidArgumentException('Не удалось обработать изображение.', 0, $e);
        }
    }
}
