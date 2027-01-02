<?php

declare(strict_types=1);

namespace App\Infrastructure\CourseImportHarness;

use App\Application\CourseImportHarness\DTO\HarnessAsset;
use App\Application\CourseImportHarness\DTO\HarnessPageRequest;
use App\Application\CourseImportHarness\DTO\HarnessPageResult;
use App\Application\CourseImportHarness\Ports\CourseImportHarnessInterface;
use App\Application\CourseImportHarness\Ports\PageVisualAnalyzerInterface;
use App\Infrastructure\CourseImportHarness\Images\PageRasterCropper;
use App\Infrastructure\CourseImportHarness\Images\SvgSanitizer;

/**
 * Реализация course_import_harness: вызывает vision-анализ страницы,
 * проверяет решения и сама готовит байты ассетов.
 *
 * - raster: вырезает bbox из страницы в PNG;
 * - svg: санитизирует SVG; при ошибке/низкой уверенности откатывается на
 *   растровый кроп по тому же bbox;
 * - title page: возвращает страницу целиком как ассет role=title_page;
 * - таблицы и текст в ассеты не попадают.
 */
final readonly class PageVisualHarness implements CourseImportHarnessInterface
{
    /** @var array<string, string> */
    private const MIME_EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        'image/bmp' => 'bmp',
    ];

    public function __construct(
        private PageVisualAnalyzerInterface $analyzer,
        private PageRasterCropper $cropper,
        private SvgSanitizer $svgSanitizer,
    ) {}

    public function analyze(HarnessPageRequest $request): HarnessPageResult
    {
        $raw = $this->analyzer->analyze($request);
        $isTitlePage = ($raw['is_title_page'] ?? false) === true;

        if ($isTitlePage) {
            return $this->titlePageResult($request);
        }

        $assets = [];
        $warnings = [];
        $rawAssets = $raw['assets'] ?? null;
        $maxAssets = max(1, (int) config('course_import.llm.harness.max_assets_per_page', 12));
        $minSvgConfidence = (float) config('course_import.llm.harness.min_svg_confidence', 0.65);
        $maxSvgBytes = (int) config('course_import.llm.harness.max_svg_bytes', 200000);

        if (! is_array($rawAssets)) {
            return new HarnessPageResult(false, [], ['Модель не вернула список иллюстраций.']);
        }

        if (count($rawAssets) > $maxAssets) {
            $warnings[] = 'Лишние иллюстрации сверх лимита на страницу пропущены.';
            $rawAssets = array_slice($rawAssets, 0, $maxAssets);
        }

        foreach ($rawAssets as $rawAsset) {
            if (! is_array($rawAsset)) {
                continue;
            }

            $kind = $rawAsset['kind'] ?? null;

            if (! in_array($kind, ['raster', 'svg'], true)) {
                continue;
            }

            $bbox = $this->bbox($rawAsset['bbox'] ?? null);

            if ($bbox === null) {
                $warnings[] = 'Иллюстрация с некорректными координатами пропущена.';

                continue;
            }

            $legendBbox = $this->bbox($rawAsset['legend_bbox'] ?? null);

            if ($legendBbox !== null) {
                $bbox = $this->trimLegend($bbox, $legendBbox);
            }

            if ($this->isFullPage($bbox)) {
                $warnings[] = 'Полный скан страницы не использован как иллюстрация.';

                continue;
            }

            $description = is_string($rawAsset['description'] ?? null) ? trim($rawAsset['description']) : '';
            $legend = is_string($rawAsset['legend'] ?? null) && trim($rawAsset['legend']) !== ''
                ? trim($rawAsset['legend'])
                : null;
            $confidence = is_numeric($rawAsset['confidence'] ?? null)
                ? (float) $rawAsset['confidence']
                : 0.0;

            if ($kind === 'svg') {
                $svg = $rawAsset['svg'] ?? null;
                $svgAsset = null;

                if (
                    is_string($svg)
                    && $svg !== ''
                    && $confidence >= $minSvgConfidence
                ) {
                    $sanitized = $this->svgSanitizer->sanitize($svg, $maxSvgBytes);

                    if ($sanitized !== null) {
                        $svgAsset = new HarnessAsset(
                            kind: 'svg',
                            binary: $sanitized,
                            mime: 'image/svg+xml',
                            extension: 'svg',
                            page: $request->page,
                            width: null,
                            height: null,
                            description: $description,
                            legend: $legend,
                            role: 'illustration',
                            confidence: $confidence,
                        );
                    }
                }

                if ($svgAsset !== null) {
                    $assets[] = $svgAsset;

                    continue;
                }

                if ($confidence < $minSvgConfidence) {
                    $warnings[] = 'SVG с низкой уверенностью заменён растровым кропом.';
                } else {
                    $warnings[] = 'SVG не прошёл проверку и заменён растровым кропом.';
                }
            }

            $rasterAsset = $this->rasterAsset(
                $request,
                $bbox,
                $description,
                $legend,
                $confidence,
            );

            if ($rasterAsset === null) {
                $warnings[] = 'Не удалось вырезать иллюстрацию из страницы.';

                continue;
            }

            $assets[] = $rasterAsset;
        }

        return new HarnessPageResult(false, $assets, $warnings);
    }

    private function titlePageResult(HarnessPageRequest $request): HarnessPageResult
    {
        $mime = $request->mime;
        $extension = self::MIME_EXTENSIONS[$mime] ?? null;
        $dimensions = $this->cropper->dimensions($request->imageBinary);

        if ($extension === null || $dimensions === null) {
            return new HarnessPageResult(true, [], ['Не удалось подготовить изображение титульного листа.']);
        }

        return new HarnessPageResult(true, [
            new HarnessAsset(
                kind: 'raster',
                binary: $request->imageBinary,
                mime: $mime,
                extension: $extension,
                page: $request->page,
                width: $dimensions['width'],
                height: $dimensions['height'],
                description: 'Титульная страница',
                legend: null,
                role: 'title_page',
                confidence: 1.0,
            ),
        ]);
    }

    /**
     * @param  array{0: float, 1: float, 2: float, 3: float}  $bbox
     */
    private function rasterAsset(
        HarnessPageRequest $request,
        array $bbox,
        string $description,
        ?string $legend,
        float $confidence,
    ): ?HarnessAsset {
        $crop = $this->cropper->crop($request->imageBinary, $bbox);

        if ($crop === null) {
            return null;
        }

        $maxBytes = (int) config('course_import.llm.harness.max_raster_bytes', 10485760);

        if (strlen($crop['binary']) > $maxBytes) {
            return null;
        }

        return new HarnessAsset(
            kind: 'raster',
            binary: $crop['binary'],
            mime: 'image/png',
            extension: 'png',
            page: $request->page,
            width: $crop['width'],
            height: $crop['height'],
            description: $description,
            legend: $legend,
            role: 'illustration',
            confidence: $confidence,
        );
    }

    /**
     * Если модель вернула пересекающийся legend_bbox, обрезаем иллюстрацию
     * по стороне, с которой начинается легенда.
     *
     * @param  array{0: float, 1: float, 2: float, 3: float}  $bbox
     * @param  array{0: float, 1: float, 2: float, 3: float}  $legend
     * @return array{0: float, 1: float, 2: float, 3: float}
     */
    private function trimLegend(array $bbox, array $legend): array
    {
        $overlap = $legend[2] > $bbox[0]
            && $legend[0] < $bbox[2]
            && $legend[3] > $bbox[1]
            && $legend[1] < $bbox[3];

        if (! $overlap) {
            return $bbox;
        }

        $original = $bbox;
        $legendCenterY = ($legend[1] + $legend[3]) / 2;
        $bboxCenterY = ($bbox[1] + $bbox[3]) / 2;

        if ($legendCenterY > $bboxCenterY && $legend[1] > $bbox[1]) {
            $bbox[3] = min($bbox[3], $legend[1]);
        } elseif ($legendCenterY < $bboxCenterY && $legend[3] < $bbox[3]) {
            $bbox[1] = max($bbox[1], $legend[3]);
        } elseif (($legend[0] + $legend[2]) / 2 > ($bbox[0] + $bbox[2]) / 2) {
            $bbox[2] = min($bbox[2], $legend[0]);
        } else {
            $bbox[0] = max($bbox[0], $legend[2]);
        }

        if ($bbox[2] <= $bbox[0] || $bbox[3] <= $bbox[1]) {
            return $original;
        }

        return $bbox;
    }

    /**
     * @return array{0: float, 1: float, 2: float, 3: float}|null
     */
    private function bbox(mixed $raw): ?array
    {
        if (! is_array($raw) || count($raw) !== 4) {
            return null;
        }

        $values = array_values($raw);

        foreach ($values as $value) {
            if (! is_numeric($value)) {
                return null;
            }
        }

        [$x0, $y0, $x1, $y1] = array_map(static fn (mixed $value): float => (float) $value, $values);

        if ($x0 < 0 || $y0 < 0 || $x1 > 1000 || $y1 > 1000 || $x1 <= $x0 || $y1 <= $y0) {
            return null;
        }

        return [$x0, $y0, $x1, $y1];
    }

    /**
     * @param  array{0: float, 1: float, 2: float, 3: float}  $bbox
     */
    private function isFullPage(array $bbox): bool
    {
        return ($bbox[2] - $bbox[0]) >= 900 && ($bbox[3] - $bbox[1]) >= 900;
    }
}
