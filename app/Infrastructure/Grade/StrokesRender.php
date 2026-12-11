<?php

namespace App\Infrastructure\Grade;

use App\Models\Learn;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;

/**
 * Рендер рукописных штрихов whiteboard в PNG.
 *
 * Пайплайн: strokes -> SVG (с обрезкой по чернилам и масштабом во viewBox)
 * -> PNG (rsvg-convert). Боевой метод — stream(): PNG отдаётся потоком и не
 * копируется в память PHP. render() — отладочный: сохраняет PNG в локальный
 * temp/stroke_render, чтобы периодически глазами проверять корректность рендера.
 *
 * Обрезка и увеличение выполняются ДО растеризации: в SVG выставляется
 * viewBox по границам чернил, а рендер идёт в увеличенный холст. Векторный
 * масштаб даёт чёткие линии без bicubic-артефактов повторной растеризации.
 */
class StrokesRender
{
    private const DISK          = 'local';
    private const DIRECTORY     = 'temp/stroke_render';
    private const BACKGROUND    = '#ffffff';
    private const DEFAULT_COLOR = '#000000';
    private const DEFAULT_SIZE  = 2.0;

    /**
     * Штрихи whiteboard живут внутри холста 854x130 и рисуются тонко
     * (толщина — size CSS-px, у нового пера ещё и переменная по давлению),
     * то есть занимают около 1/400 кадра. При рендере 1:1 нейросеть теряет
     * детали (числитель/знаменатель дроби сливаются), поэтому PNG обрезается
     * по чернилам, масштабируется и кладётся на белый холст с полями.
     *
     * TARGET_WIDTH — желаемая ширина области чернил для распознавания,
     * MAX_SCALE оберегает от раздувания крошечных чернил, MAX_OUTPUT размеры
     * итогового PNG, чтобы не упереться в лимиты модели и в память rsvg.
     */
    private const CROP_PADDING      = 6;
    private const MIN_SCALE         = 2.0;
    private const MAX_SCALE         = 8.0;
    private const TARGET_WIDTH      = 1600;
    private const OUTPUT_MARGIN     = 24;
    private const MAX_OUTPUT        = 2400;
    private const MIN_STROKE_SIZE   = 0.5;

    /**
     * Кривая давления нового пера (Whiteboard.vue / UserDataForm.vue):
     * R = Rbase + pressure·pscale, то есть толщина зависит от нажатия.
     * В JSON штриха сохраняются только size и pressure точек, поэтому при
     * отсутствии явных параметров берём дефолты формы профиля:
     * minPressureWidth = 0.5, maxPressureWidth = 2 (Rbase = R·lo,
     * pscale = R·(hi − lo)). Явные поля штриха (radiusBase/pscale/
     * minPressureWidth/maxPressureWidth) поддерживаются на будущее.
     */
    private const DEFAULT_PRESSURE       = 0.5;
    private const MIN_PRESSURE_WIDTH     = 0.5;
    private const MAX_PRESSURE_WIDTH     = 2.0;
    private const MAX_PSCALE             = 3.0;
    private const MIN_RADIUS             = 0.25;
    private const MIN_SAMPLE_STEP        = 0.5;
    private const MAX_SAMPLE_STEP        = 1.5;
    private const MAX_SAMPLES_PER_STROKE = 1200;

    /**
     * ОТЛАДОЧНЫЙ метод: рендерит PNG и сохраняет в локальный temp, чтобы
     * периодически глазами контролировать корректность рендера.
     * В боевом пайплайне не используется — там stream().
     *
     * Поток из stream() сразу пишется на диск через writeStream,
     * без промежуточной строки со всем PNG.
     *
     * @param array<int, array<string, mixed>> $strokes массив штрихов (формат JSON whiteboard)
     * @param int                              $whiteboardWidth  ширина холста в CSS-пикселях
     * @param int                              $whiteboardHeight высота холста в CSS-пикселях
     *
     * @return string путь PNG относительно корня диска local
     */
    public function render(array $strokes, int $whiteboardWidth, int $whiteboardHeight): string
    {
        $stream = $this->stream($strokes, $whiteboardWidth, $whiteboardHeight);

        try {
            $path = self::DIRECTORY . '/' . bin2hex(random_bytes(16)) . '.png';

            if (!Storage::disk(self::DISK)->writeStream($path, $stream)) {
                throw new RuntimeException("Не удалось сохранить PNG в $path");
            }

            return $path;
        } finally {
            fclose($stream);
        }
    }

    /**
     * Рендерит штрихи в PNG и отдаёт поток изображения, не копируя PNG в строку.
     *
     * Основной боевой путь. Обрезка по чернилам и увеличение выполняются в SVG
     * (viewBox), а не по пикселям: изображение растеризуется сразу в конечный
     * размер, поэтому нет ни двойной растеризации, ни bicubic-артефактов.
     * rsvg-convert пишет в файл в /dev/shm (-o), мы открываем его и сразу
     * удаляем — данные читаются из дескриптора и освобождаются при fclose.
     *
     * @param array<int, array<string, mixed>> $strokes массив штрихов (формат JSON whiteboard)
     * @param int                              $whiteboardWidth  ширина холста в CSS-пикселях
     * @param int                              $whiteboardHeight высота холста в CSS-пикселях
     * @param bool                             $saveDebugImage   сохранить копию PNG в temp/stroke_render (отладка)
     *
     * @return resource поток с бинарным содержимым PNG (читаемый с начала)
     */
    public function stream(
        array $strokes,
        int $whiteboardWidth,
        int $whiteboardHeight,
        bool $saveDebugImage = false,
    ) {
        if ($whiteboardWidth <= 0 || $whiteboardHeight <= 0) {
            throw new RuntimeException("Некорректный размер холста: {$whiteboardWidth}x{$whiteboardHeight}");
        }

        $geometry = $this->canvasGeometry($strokes, $whiteboardWidth, $whiteboardHeight);

        $svg = $this->buildSvg(
            $strokes,
            $geometry['width'],
            $geometry['height'],
            $geometry['viewBoxX'],
            $geometry['viewBoxY'],
            $geometry['viewBoxW'],
            $geometry['viewBoxH'],
        );

        $stream = $this->rasterizeToStream($svg, $geometry['width'], $geometry['height']);

        // SVG-строка может быть крупной — не держим её до конца вызова.
        unset($svg);

        if ($saveDebugImage) {
            $this->saveDebugCopy($stream);
        }

        return $stream;
    }

    /**
     * Геометрия холста для рендера: размер PNG и viewBox в координатах SVG.
     *
     * Чернила обрезаются по границам штрихов и увеличиваются так, чтобы
     * область (по горизонтали) заняла около TARGET_WIDTH пикселей. Масштаб
     * применяется к самому холсту через viewBox — линии остаются векторами
     * до момента растеризации, поэтому текст выходит чётким без артефактов.
     *
     * Если чернил нет (пустой ответ или одни ластики), холст отдаётся 1:1:
     * модель должна увидеть, что решения нет.
     *
     * @param array<int, array<string, mixed>> $strokes
     *
     * @return array{width: int, height: int, viewBoxX: float, viewBoxY: float, viewBoxW: float, viewBoxH: float}
     */
    private function canvasGeometry(array $strokes, int $whiteboardWidth, int $whiteboardHeight): array
    {
        $bounds = $this->computeInkBounds($strokes, $whiteboardWidth, $whiteboardHeight);

        if ($bounds === null) {
            return [
                'width'    => $whiteboardWidth,
                'height'   => $whiteboardHeight,
                'viewBoxX' => 0.0,
                'viewBoxY' => 0.0,
                'viewBoxW' => (float) $whiteboardWidth,
                'viewBoxH' => (float) $whiteboardHeight,
            ];
        }

        [$minX, $minY, $maxX, $maxY] = $bounds;

        $cropW = max(1.0, $maxX - $minX);
        $cropH = max(1.0, $maxY - $minY);

        // Целевой масштаб по ширине чернил + пределы, чтобы не раздувать PNG:
        // MAX_SCALE для крошечных чернил и MAX_OUTPUT по каждому измерению
        // для огромных, иначе крупный черновик упрётся в память rsvg-convert.
        $maxScaleByW = (self::MAX_OUTPUT - 2 * self::OUTPUT_MARGIN) / $cropW;
        $maxScaleByH = (self::MAX_OUTPUT - 2 * self::OUTPUT_MARGIN) / $cropH;

        $scale = min(self::TARGET_WIDTH / $cropW, self::MAX_SCALE, $maxScaleByW, $maxScaleByH);

        // MIN_SCALE применяем последним: минимальное увеличение важнее
        // лимита MAX_OUTPUT — иначе мелкие чернила останутся нечитаемыми.
        $scale = max(self::MIN_SCALE, $scale);

        $outputW = (int) round($cropW * $scale + 2 * self::OUTPUT_MARGIN);
        $outputH = (int) round($cropH * $scale + 2 * self::OUTPUT_MARGIN);

        $innerW = $outputW - 2 * self::OUTPUT_MARGIN;
        $innerH = $outputH - 2 * self::OUTPUT_MARGIN;

        // Размер области viewBox выводим из внутренних размеров PNG, а не из
        // scale напрямую: так пропорции PNG и viewBox совпадают точно, без
        // белых полос при preserveAspectRatio="none".
        $offsetX = ($innerW / $cropW - 1) / 2;
        $offsetY = ($innerH / $cropH - 1) / 2;

        return [
            'width'    => $outputW,
            'height'   => $outputH,
            'viewBoxX' => $minX - $cropW * $offsetX,
            'viewBoxY' => $minY - $cropH * $offsetY,
            'viewBoxW' => $innerW,
            'viewBoxH' => $innerH,
        ];
    }

    /**
     * Границы видимых чернил в координатах SVG.
     *
     * Учитывает максимальный радиус пятна и CROP_PADDING. Давление раздувает
     * перо сильнее, чем size/2, поэтому берём реальный максимум по точкам.
     * Если штрихов нет или все они ластики — возвращает null.
     *
     * @param array<int, array<string, mixed>> $strokes
     *
     * @return array{0: float, 1: float, 2: float, 3: float}|null
     */
    private function computeInkBounds(
        array $strokes,
        int $canvasWidth,
        int $canvasHeight,
    ): ?array {
        $minX = PHP_FLOAT_MAX;
        $minY = PHP_FLOAT_MAX;
        $maxX = -PHP_FLOAT_MAX;
        $maxY = -PHP_FLOAT_MAX;

        foreach ($strokes as $stroke) {
            if (!is_array($stroke) || !empty($stroke['eraser'])) {
                continue;
            }

            $points = $this->validPoints($stroke);
            if ($points === []) {
                continue;
            }

            $half = $this->strokeMaxRadius($stroke);

            foreach ($points as $point) {
                $x = (float) $point['x'];
                $y = (float) $point['y'];

                $minX = min($minX, $x - $half);
                $maxX = max($maxX, $x + $half);
                $minY = min($minY, $y - $half);
                $maxY = max($maxY, $y + $half);
            }
        }

        if ($minX > $maxX) {
            return null;
        }

        $minX = max(0.0, $minX - self::CROP_PADDING);
        $minY = max(0.0, $minY - self::CROP_PADDING);
        $maxX = min((float) $canvasWidth, $maxX + self::CROP_PADDING);
        $maxY = min((float) $canvasHeight, $maxY + self::CROP_PADDING);

        if ($maxX <= $minX || $maxY <= $minY) {
            return null;
        }

        return [$minX, $minY, $maxX, $maxY];
    }

    /**
     * Толщина штриха с защитой от некорректных значений из JSON.
     *
     * @param array<string, mixed> $stroke
     */
    private function strokeSize(array $stroke): float
    {
        $size = is_numeric($stroke['size'] ?? null) ? (float) $stroke['size'] : self::DEFAULT_SIZE;

        return max(self::MIN_STROKE_SIZE, $size);
    }

    /**
     * Отладочная копия отрендеренного PNG в локальном temp/stroke_render.
     * Позиция потока сохраняется: после копирования он снова в начале.
     *
     * @param resource $stream
     */
    private function saveDebugCopy($stream): void
    {
        $path = self::DIRECTORY . '/' . bin2hex(random_bytes(16)) . '.png';

        Storage::disk(self::DISK)->writeStream($path, $stream);

        rewind($stream);
    }

    /**
     * Рендерит все вайтборды из answers прохождения.
     *
     * answers — фронтенд-структура блоков: [{version, strokes, width?, height?}, ...].
     * Блоки без strokes пропускаются. Размер холста берётся из блока,
     * иначе — из переданных $defaultWidth/$defaultHeight.
     *
     * @return list<string> пути PNG относительно корня диска local
     */
    public function renderLearn(Learn $learn, int $defaultWidth = 854, int $defaultHeight = 314): array
    {
        $paths = [];

        foreach ((array) ($learn->answers ?? []) as $block) {
            if (!is_array($block) || !is_array($block['strokes'] ?? null)) {
                continue;
            }

            $width  = is_numeric($block['width'] ?? null) ? (int) $block['width'] : $defaultWidth;
            $height = is_numeric($block['height'] ?? null) ? (int) $block['height'] : $defaultHeight;

            $paths[] = $this->render($block['strokes'], $width, $height);
        }

        return $paths;
    }

    /**
     * @param array<int, array<string, mixed>> $strokes
     */
    public function buildSvg(
        array $strokes,
        int $width,
        int $height,
        ?float $viewBoxX = null,
        ?float $viewBoxY = null,
        ?float $viewBoxW = null,
        ?float $viewBoxH = null,
    ): string {
        // Оптимизация: вместо конкатенации строки на каждом штрихе (O(n²)
        // переаллокаций на больших холстах) SVG строится по частям и
        // склеивается один раз через implode.
        $parts = [
            $this->svgHeader(
                $width,
                $height,
                $viewBoxX ?? 0.0,
                $viewBoxY ?? 0.0,
                $viewBoxW ?? (float) $width,
                $viewBoxH ?? (float) $height,
            ),
        ];

        foreach ($strokes as $stroke) {
            $element = $this->buildStrokeElement($stroke);
            if ($element !== null) {
                $parts[] = $element;
            }
        }

        $parts[] = '</g></svg>';

        return implode('', $parts);
    }

    /**
     * Готовит точки штриха: отбрасывает битые, возвращает только валидные.
     *
     * @param array<string, mixed> $stroke
     * @return list<array<string, mixed>>
     */
    private function validPoints(array $stroke): array
    {
        $points = is_array($stroke['points'] ?? null) ? $stroke['points'] : [];

        $valid = [];
        foreach ($points as $point) {
            if (is_array($point) && is_numeric($point['x'] ?? null) && is_numeric($point['y'] ?? null)) {
                $valid[] = $point;
            }
        }

        return $valid;
    }

    /**
     * Один штрих whiteboard → SVG-элемент. null — штрих пропускается
     * (не массив, ластик, нет валидных точек).
     *
     * @param mixed $stroke
     */
    private function buildStrokeElement($stroke): ?string
    {
        if (!is_array($stroke)) {
            return null;
        }

        // TODO: eraser via SVG <mask> (destination-out) — пока штрихи-ластики пропускаются.
        if (!empty($stroke['eraser'])) {
            return null;
        }

        $points = $this->validPoints($stroke);
        if ($points === []) {
            return null;
        }

        $color = $this->normalizeColor($stroke['color'] ?? null);

        if (count($points) === 1) {
            $radius = $this->strokeRadius($stroke, $points[0], $this->strokeUsesPressure($stroke));

            return '<circle cx="' . $this->f((float) $points[0]['x'])
                . '" cy="' . $this->f((float) $points[0]['y'])
                . '" r="' . $this->f($radius)
                . '" fill="' . $color . '" stroke="none"/>';
        }

        // Переменная толщина по давлению: рисуем не обводкой постоянной
        // ширины, а залитым контуром (см. buildCapsulePath()).
        $samples = $this->sampleStroke($points, $stroke);
        if (count($samples) < 2) {
            return null;
        }

        return '<path d="' . $this->buildCapsulePath($samples)
            . '" fill="' . $color . '" stroke="none"/>';
    }

    /**
     * Открывающая часть SVG — до первого штриха.
     *
     * Фон рисуется по viewBox, а не по width/height: при обрезке по чернилам
     * белый прямоугольник должен покрывать именно видимую область.
     * preserveAspectRatio="none" — размеры viewBox и PNG в canvasGeometry()
     * согласованы, поэтому растягивать нечего, а meet/mice дали бы полосы
     * из-за округления размеров.
     */
    private function svgHeader(
        int $width,
        int $height,
        float $viewBoxX,
        float $viewBoxY,
        float $viewBoxW,
        float $viewBoxH,
    ): string {
        $vbX = $this->f($viewBoxX);
        $vbY = $this->f($viewBoxY);
        $vbW = $this->f($viewBoxW);
        $vbH = $this->f($viewBoxH);

        return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<svg xmlns="http://www.w3.org/2000/svg" width="' . $width . '" height="' . $height . '"'
            . ' viewBox="' . $vbX . ' ' . $vbY . ' ' . $vbW . ' ' . $vbH . '"'
            . ' preserveAspectRatio="none" version="1.1">'
            . '<rect x="' . $vbX . '" y="' . $vbY . '" width="' . $vbW . '" height="' . $vbH
            . '" fill="' . self::BACKGROUND . '"/>'
            . '<g fill="none" stroke-linecap="round" stroke-linejoin="round" shape-rendering="geometricPrecision">';
    }

    /**
     * Сглаживание квадратичными Безье через срединные точки (реплика redrawStroke() из Whiteboard.vue).
     *
     * @param array<int, array<string, mixed>> $points уже очищенные точки
     */
    public function buildPath(array $points): string
    {
        $n = count($points);

        if ($n < 2) {
            return '';
        }

        $x  = static fn (array $p): float => (float) $p['x'];
        $y  = static fn (array $p): float => (float) $p['y'];
        $mx = static fn (array $a, array $b): float => ($x($a) + $x($b)) / 2;
        $my = static fn (array $a, array $b): float => ($y($a) + $y($b)) / 2;

        $d = 'M ' . $this->f($x($points[0])) . ' ' . $this->f($y($points[0]))
            . ' L ' . $this->f($mx($points[0], $points[1])) . ' ' . $this->f($my($points[0], $points[1]));

        for ($i = 1; $i <= $n - 2; $i++) {
            $d .= ' Q ' . $this->f($x($points[$i])) . ' ' . $this->f($y($points[$i]))
                . ' ' . $this->f($mx($points[$i], $points[$i + 1])) . ' ' . $this->f($my($points[$i], $points[$i + 1]));
        }

        return $d . ' L ' . $this->f($x($points[$n - 1])) . ' ' . $this->f($y($points[$n - 1]));
    }

    /**
     * Радиус пятна в точке штриха — повторяет рендер Whiteboard.vue.
     *
     * Новое перо пишет не линией постоянной толщины, а пятнами с радиусом
     * R = Rbase + pressure·pscale: чем сильнее нажатие, тем толще линия.
     * В JSON сохраняются только size и pressure, поэтому кривая собирается из
     * дефолтов формы профиля (minPressureWidth / maxPressureWidth), если штрих
     * не несёт собственных параметров пера.
     *
     * @param array<string, mixed> $stroke
     * @param array<string, mixed> $point
     */
    private function strokeRadius(array $stroke, array $point, bool $usePressure): float
    {
        $base = $this->strokeSize($stroke) / 2.0;
        if (! $usePressure) {
            return max(self::MIN_RADIUS, $base);
        }

        $pressure = is_numeric($point['pressure'] ?? null)
            ? $this->clamp((float) $point['pressure'], 0.0, 1.0)
            : self::DEFAULT_PRESSURE;

        $pscale = $this->strokePscale($stroke);
        if ($pscale !== null) {
            // pscale уже в px: эталонный режим pen.js (Rbase = size/2).
            $radiusBase = is_numeric($stroke['radiusBase'] ?? null)
                ? max(0.0, (float) $stroke['radiusBase'])
                : $base;

            return max(self::MIN_RADIUS, $radiusBase + $pressure * $pscale);
        }

        [$lo, $hi] = $this->pressureWidthRange($stroke);

        return max(self::MIN_RADIUS, $base * ($lo + $pressure * ($hi - $lo)));
    }

    /**
     * Максимальный радиус, который штрих даёт на всём протяжении.
     * Нужен для границ обрезки: давление раздувает пятно сильнее, чем size/2.
     *
     * @param array<string, mixed> $stroke
     */
    private function strokeMaxRadius(array $stroke): float
    {
        $usePressure = $this->strokeUsesPressure($stroke);
        $max = 0.0;

        foreach ($this->validPoints($stroke) as $point) {
            $max = max($max, $this->strokeRadius($stroke, $point, $usePressure));
        }

        return $max > 0.0 ? $max : max(self::MIN_RADIUS, $this->strokeSize($stroke) / 2.0);
    }

    /**
     * Учитывать ли давление у штриха.
     *
     * Явные pressureEnabled/usePressure (если появятся в JSON) в приоритете.
     * Иначе — как в прежней версии Whiteboard: давление значимо, только когда
     * оно реально меняется. У мыши/touch и в старых документах все точки 0.5,
     * такому штриху рисуем ровную линию толщиной size.
     *
     * @param array<string, mixed> $stroke
     */
    private function strokeUsesPressure(array $stroke): bool
    {
        foreach (['pressureEnabled', 'usePressure'] as $key) {
            if (array_key_exists($key, $stroke)) {
                return (bool) $stroke[$key];
            }
        }

        foreach ($this->validPoints($stroke) as $point) {
            if (is_numeric($point['pressure'] ?? null)
                && abs((float) $point['pressure'] - self::DEFAULT_PRESSURE) > 1e-9) {
                return true;
            }
        }

        return false;
    }

    /**
     * Явный pscale из штриха (px). null — считать из min/max множителей.
     *
     * @param array<string, mixed> $stroke
     */
    private function strokePscale(array $stroke): ?float
    {
        if (! is_numeric($stroke['pscale'] ?? null)) {
            return null;
        }

        return $this->clamp((float) $stroke['pscale'], 0.0, self::MAX_PSCALE);
    }

    /**
     * Диапазон множителей толщины: при нулевом и максимальном давлении.
     *
     * @param array<string, mixed> $stroke
     * @return array{0: float, 1: float}
     */
    private function pressureWidthRange(array $stroke): array
    {
        $lo = is_numeric($stroke['minPressureWidth'] ?? null)
            ? $this->clamp((float) $stroke['minPressureWidth'], 0.0, 1.0)
            : self::MIN_PRESSURE_WIDTH;
        $hi = is_numeric($stroke['maxPressureWidth'] ?? null)
            ? $this->clamp((float) $stroke['maxPressureWidth'], 1.0, 3.0)
            : self::MAX_PRESSURE_WIDTH;

        return [$lo, $hi];
    }

    /**
     * Разворачивает штрих в плотную последовательность точек с радиусом.
     *
     * Точки от руки приходят с шагом в несколько пикселей. Чтобы линия была
     * плавной, а не ломаной из отрезков, центр интерполируется
     * центростремительным Catmull-Rom (alpha = 0.5): он проходит через
     * исходные точки и не даёт петель на резких поворотах. Радиус
     * интерполируется вместе с координатами.
     *
     * @param array<int, array<string, mixed>> $points
     * @param array<string, mixed> $stroke
     * @return array<int, array{x: float, y: float, r: float}>
     */
    private function sampleStroke(array $points, array $stroke): array
    {
        $count = count($points);
        if ($count === 0) {
            return [];
        }

        $usePressure = $this->strokeUsesPressure($stroke);
        $nodes = [];
        $radii = [];
        foreach ($points as $point) {
            $radius = $this->strokeRadius($stroke, $point, $usePressure);
            $radii[] = $radius;
            $nodes[] = [(float) $point['x'], (float) $point['y'], $radius];
        }

        if ($count === 1) {
            return [['x' => $nodes[0][0], 'y' => $nodes[0][1], 'r' => $radii[0]]];
        }

        $totalLength = 0.0;
        for ($i = 1; $i < $count; $i++) {
            $totalLength += hypot($nodes[$i][0] - $nodes[$i - 1][0], $nodes[$i][1] - $nodes[$i - 1][1]);
        }

        // Шаг адаптивный: тонкое перо требует более частых сэмплов, длинные
        // штрихи ограничиваем, чтобы SVG не разросся.
        $step = $this->clamp(min($radii) * 0.75, self::MIN_SAMPLE_STEP, self::MAX_SAMPLE_STEP);
        if ($totalLength > 0.0 && $totalLength / $step > self::MAX_SAMPLES_PER_STROKE) {
            $step = $totalLength / self::MAX_SAMPLES_PER_STROKE;
        }

        $samples = [];

        for ($i = 0; $i < $count - 1; $i++) {
            $p0 = $nodes[max(0, $i - 1)];
            $p1 = $nodes[$i];
            $p2 = $nodes[$i + 1];
            $p3 = $nodes[min($count - 1, $i + 2)];

            $segmentLength = hypot($p2[0] - $p1[0], $p2[1] - $p1[1]);
            $steps = max(1, (int) ceil($segmentLength / $step));

            // Конец последнего сегмента добавляем отдельно, иначе точка
            // стыка сегментов попадёт в выборку дважды.
            $lastIndex = $i === $count - 2 ? $steps : $steps - 1;
            for ($k = 0; $k <= $lastIndex; $k++) {
                $samples[] = $this->catmullRomSample($p0, $p1, $p2, $p3, $k / $steps);
            }
        }

        return $samples;
    }

    /**
     * Центростремительный Catmull-Rom (схема Barry–Goldman) на отрезке p1→p2.
     *
     * @param array{0: float, 1: float, 2: float} $p0
     * @param array{0: float, 1: float, 2: float} $p1
     * @param array{0: float, 1: float, 2: float} $p2
     * @param array{0: float, 1: float, 2: float} $p3
     * @return array{x: float, y: float, r: float}
     */
    private function catmullRomSample(array $p0, array $p1, array $p2, array $p3, float $u): array
    {
        $alpha = 0.5;
        $eps = 1e-6;

        $t0 = 0.0;
        $t1 = $t0 + max($eps, hypot($p1[0] - $p0[0], $p1[1] - $p0[1]) ** $alpha);
        $t2 = $t1 + max($eps, hypot($p2[0] - $p1[0], $p2[1] - $p1[1]) ** $alpha);
        $t3 = $t2 + max($eps, hypot($p3[0] - $p2[0], $p3[1] - $p2[1]) ** $alpha);

        $t = $t1 + ($t2 - $t1) * $u;

        $a1 = $this->lerpNode($p0, $p1, ($t1 - $t) / ($t1 - $t0));
        $a2 = $this->lerpNode($p1, $p2, ($t - $t1) / ($t2 - $t1));
        $a3 = $this->lerpNode($p2, $p3, ($t - $t2) / ($t3 - $t2));
        $b1 = $this->lerpNode($a1, $a2, ($t2 - $t) / ($t2 - $t0));
        $b2 = $this->lerpNode($a2, $a3, ($t3 - $t) / ($t3 - $t1));
        $node = $this->lerpNode($b1, $b2, ($t2 - $t) / ($t2 - $t1));

        return [
            'x' => $node[0],
            'y' => $node[1],
            'r' => max(self::MIN_RADIUS, $node[2]),
        ];
    }

    /**
     * Линейная интерполяция узла [x, y, radius].
     *
     * @param array{0: float, 1: float, 2: float} $a
     * @param array{0: float, 1: float, 2: float} $b
     * @return array{0: float, 1: float, 2: float}
     */
    private function lerpNode(array $a, array $b, float $t): array
    {
        return [
            $a[0] + ($b[0] - $a[0]) * $t,
            $a[1] + ($b[1] - $a[1]) * $t,
            $a[2] + ($b[2] - $a[2]) * $t,
        ];
    }

    /**
     * Залитый путь переменной толщины: по капсуле на каждый отрезок между
     * соседними сэмплами — как перекрывающиеся штампы в Whiteboard.vue.
     *
     * Капсула — контур «стадион» с радиусами r_a и r_b, все капсулы обходятся
     * в одном направлении. При заливке nonzero перекрытия складываются,
     * поэтому стыки и острые повороты не дают дырок, в отличие от одного
     * самопересекающегося контура. Края сглаживает растеризатор
     * (shape-rendering="geometricPrecision" в svgHeader()).
     *
     * @param array<int, array{x: float, y: float, r: float}> $samples
     */
    private function buildCapsulePath(array $samples): string
    {
        $count = count($samples);
        $d = '';

        for ($i = 0; $i < $count - 1; $i++) {
            $a = $samples[$i];
            $b = $samples[$i + 1];
            $dx = $b['x'] - $a['x'];
            $dy = $b['y'] - $a['y'];
            $length = hypot($dx, $dy);

            if ($length < 1e-9) {
                $d .= $this->circleSubpath($a['x'], $a['y'], $a['r']);
                continue;
            }

            $nx = -$dy / $length;
            $ny = $dx / $length;

            $ax1 = $a['x'] + $nx * $a['r'];
            $ay1 = $a['y'] + $ny * $a['r'];
            $ax2 = $a['x'] - $nx * $a['r'];
            $ay2 = $a['y'] - $ny * $a['r'];
            $bx1 = $b['x'] + $nx * $b['r'];
            $by1 = $b['y'] + $ny * $b['r'];
            $bx2 = $b['x'] - $nx * $b['r'];
            $by2 = $b['y'] - $ny * $b['r'];

            // Левая сторона → закругление в b → правая сторона → закругление
            // в a. sweep-flag 0 — дуга идёт через направление движения.
            $d .= 'M ' . $this->f($ax1) . ' ' . $this->f($ay1)
                . ' L ' . $this->f($bx1) . ' ' . $this->f($by1)
                . ' A ' . $this->f($b['r']) . ' ' . $this->f($b['r'])
                . ' 0 0 0 ' . $this->f($bx2) . ' ' . $this->f($by2)
                . ' L ' . $this->f($ax2) . ' ' . $this->f($ay2)
                . ' A ' . $this->f($a['r']) . ' ' . $this->f($a['r'])
                . ' 0 0 0 ' . $this->f($ax1) . ' ' . $this->f($ay1)
                . ' Z ';
        }

        return trim($d);
    }

    /**
     * Круг как подпуть с направлением обхода, совпадающим с капсулами.
     */
    private function circleSubpath(float $x, float $y, float $radius): string
    {
        return 'M ' . $this->f($x - $radius) . ' ' . $this->f($y)
            . ' A ' . $this->f($radius) . ' ' . $this->f($radius) . ' 0 0 0 '
            . $this->f($x + $radius) . ' ' . $this->f($y)
            . ' A ' . $this->f($radius) . ' ' . $this->f($radius) . ' 0 0 0 '
            . $this->f($x - $radius) . ' ' . $this->f($y)
            . ' Z ';
    }

    private function clamp(float $value, float $min, float $max): float
    {
        return min($max, max($min, $value));
    }

    private function normalizeColor(mixed $color): string
    {
        return is_string($color) && preg_match('/^#[0-9a-fA-F]{3,8}$/', $color) === 1
            ? $color
            : self::DEFAULT_COLOR;
    }

    /**
     * Растеризует SVG в PNG, не материализуя результат в строку PHP.
     *
     * Почему не stdout процесса в поток PHP: Symfony Process sendOutput(),
     * отдающий stdout в наш поток, молча пишет 0 байт (проверено на этой
     * версии Symfony) — процесс завершается успешно, но PNG теряется.
     * Поэтому rsvg-convert пишет в файл (-o), файл лежит в /dev/shm (tmpfs,
     * это RAM-ФС), мы открываем его на чтение и сразу удаляем из каталога:
     * inode живёт, пока открыт дескриптор, а после fclose автоматически
     * освобождается. Так PNG не появляется в памяти PHP и не остаётся на диске.
     *
     * @return resource поток с PNG, позиция — в начале
     */
    private function rasterizeToStream(string $svg, int $width, int $height)
    {
        $tmpDir  = is_writable('/dev/shm') ? '/dev/shm' : sys_get_temp_dir();
        $tmpPath = rtrim($tmpDir, '/') . '/stroke_' . bin2hex(random_bytes(16)) . '.png';

        $process = new Process([
            'rsvg-convert',
            '-f', 'png',
            '-w', (string) $width,
            '-h', (string) $height,
            '-o', $tmpPath,
        ]);
        $process->setInput($svg);
        $process->run();

        // При ошибке важно отдать stderr, иначе диагностика сводится к
        // «пустой PNG» и не видно, почему rsvg-convert не сработал.
        if (!$process->isSuccessful()) {
            @unlink($tmpPath);

            throw new ProcessFailedException($process);
        }

        // @unlink сразу после fopen: если файл пустой или открыть не вышло,
        // временный файл всё равно убираем, а данные дочитываем из дескриптора.
        $stream = @fopen($tmpPath, 'rb');
        @unlink($tmpPath);

        if ($stream === false) {
            throw new RuntimeException('rsvg-convert не создал PNG-файл');
        }

        $stat = fstat($stream);
        if ($stat === false || $stat['size'] === 0) {
            fclose($stream);

            throw new RuntimeException(
                'rsvg-convert вернул пустой PNG. stderr: ' . trim($process->getErrorOutput())
            );
        }

        return $stream;
    }

    private function f(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.') ?: '0';
    }
}
