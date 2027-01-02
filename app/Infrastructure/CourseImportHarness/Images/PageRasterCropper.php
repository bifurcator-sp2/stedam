<?php

declare(strict_types=1);

namespace App\Infrastructure\CourseImportHarness\Images;

/**
 * Вырезает прямоугольник из растровой страницы. Координаты bbox —
 * нормализованные 0..1000, [x0, y0, x1, y1]. Возвращает PNG-байты.
 */
final class PageRasterCropper
{
    /**
     * @param  array{0: float, 1: float, 2: float, 3: float}  $bbox
     * @return array{binary: string, width: int, height: int}|null
     */
    public function crop(string $binary, array $bbox): ?array
    {
        $source = @imagecreatefromstring($binary);

        if ($source === false) {
            return null;
        }

        $width = imagesx($source);
        $height = imagesy($source);
        $left = max(0, (int) floor($bbox[0] / 1000 * $width));
        $top = max(0, (int) floor($bbox[1] / 1000 * $height));
        $right = min($width, (int) ceil($bbox[2] / 1000 * $width));
        $bottom = min($height, (int) ceil($bbox[3] / 1000 * $height));
        $cropWidth = $right - $left;
        $cropHeight = $bottom - $top;

        if ($cropWidth < 1 || $cropHeight < 1) {
            return null;
        }

        $cropped = imagecrop($source, [
            'x' => $left,
            'y' => $top,
            'width' => $cropWidth,
            'height' => $cropHeight,
        ]);

        if ($cropped === false) {
            return null;
        }

        imagealphablending($cropped, false);
        imagesavealpha($cropped, true);
        ob_start();
        $ok = imagepng($cropped);
        $output = ob_get_clean();

        if (! $ok || ! is_string($output) || $output === '') {
            return null;
        }

        return [
            'binary' => $output,
            'width' => $cropWidth,
            'height' => $cropHeight,
        ];
    }

    /**
     * @return array{width: int, height: int}|null
     */
    public function dimensions(string $binary): ?array
    {
        $info = @getimagesizefromstring($binary);

        if (! is_array($info)) {
            return null;
        }

        return ['width' => (int) $info[0], 'height' => (int) $info[1]];
    }
}
