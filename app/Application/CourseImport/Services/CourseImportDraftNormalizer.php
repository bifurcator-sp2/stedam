<?php

declare(strict_types=1);

namespace App\Application\CourseImport\Services;

use App\Application\CourseImport\DTO\CourseImportPreparedDocument;
use App\Application\CourseImport\Ports\CourseImportHtmlSanitizerInterface;
use App\Domain\CourseImport\Enums\CourseImportLessonKind;
use App\Domain\CourseImport\Exceptions\CourseImportFailure;
use App\Domain\CourseImport\ValueObjects\CourseImportLessonMeta;

/**
 * Приводит ответ LLM к безопасной структуре: санитизирует HTML, проверяет
 * картинки, отбрасывает пустые блоки, склеивает продолжения уроков между
 * чанками и собирает финальный course.json.
 *
 * Формат course.json: массив уроков, урок — массив блоков, блок —
 * { html: string, task: null | { question, reference_answer, solution },
 *   images: string[] }.
 */
final readonly class CourseImportDraftNormalizer
{
    public function __construct(private CourseImportHtmlSanitizerInterface $sanitizer) {}

    /**
     * @param  array<string, mixed>  $raw
     * @param  list<string>  $availableImageIds
     * @return array{lessons: list<array<string, mixed>>, warnings: list<string>}
     */
    public function normalizeChunk(array $raw, array $availableImageIds): array
    {
        $rawLessons = $raw['lessons'] ?? null;

        if (! is_array($rawLessons)) {
            throw new CourseImportFailure(
                'invalid_llm_response',
                'LLM вернула ответ без списка уроков.',
            );
        }

        $knownImages = array_fill_keys($availableImageIds, true);
        $lessons = [];
        $unknownImages = [];
        $skippedBlocks = 0;

        foreach ($rawLessons as $rawLesson) {
            if (! is_array($rawLesson) || ! is_array($rawLesson['blocks'] ?? null)) {
                continue;
            }

            $blocks = [];

            foreach ($rawLesson['blocks'] as $rawBlock) {
                if (! is_array($rawBlock)) {
                    $skippedBlocks++;

                    continue;
                }

                $block = $this->normalizeBlock($rawBlock, $knownImages, $unknownImages);

                if ($block === null) {
                    $skippedBlocks++;

                    continue;
                }

                $blocks[] = $block;
            }

            if ($blocks === []) {
                continue;
            }

            $continue = filter_var($rawLesson['continues_previous'] ?? false, FILTER_VALIDATE_BOOLEAN);

            $lessons[] = [
                'title' => $this->plainTitle($rawLesson['title'] ?? null),
                'kind' => $this->lessonKind($rawLesson['kind'] ?? null, $blocks),
                'continues_previous' => $continue,
                'blocks' => $blocks,
            ];
        }

        $warnings = [];

        if ($lessons === []) {
            // Титульная страница или служебный фрагмент могут не дать
            // уроков. Это не ошибка, пока курс в целом не пуст.
            $warnings[] = 'Фрагмент не дал содержательных уроков.';
        }

        if ($skippedBlocks > 0) {
            $warnings[] = "Пропущено пустых или некорректных блоков: {$skippedBlocks}.";
        }

        if ($unknownImages !== []) {
            $warnings[] = 'Модель сослалась на неизвестные изображения: '.count($unknownImages).'.';
        }

        return ['lessons' => $lessons, 'warnings' => $warnings];
    }

    /**
     * Склеивает lessons из чанков. Первый урок чанка с continues_previous
     * дописывается в последний уже собранный урок: так один большой урок
     * может быть разрезан границей чанка.
     *
     * @param  list<array<string, mixed>>  $lessons
     * @param  list<array<string, mixed>>  $chunkLessons
     * @return list<array<string, mixed>>
     */
    public function merge(array $lessons, array $chunkLessons): array
    {
        foreach ($chunkLessons as $chunkLesson) {
            $blocks = $chunkLesson['blocks'] ?? [];

            if (! is_array($blocks) || $blocks === []) {
                continue;
            }

            if (($chunkLesson['continues_previous'] ?? false) === true && $lessons !== []) {
                $lastIndex = count($lessons) - 1;
                $lessons[$lastIndex]['blocks'] = array_merge(
                    $lessons[$lastIndex]['blocks'],
                    $blocks,
                );

                if ($lessons[$lastIndex]['title'] === null && ($chunkLesson['title'] ?? null) !== null) {
                    $lessons[$lastIndex]['title'] = $chunkLesson['title'];
                }

                continue;
            }

            $lessons[] = [
                'title' => $chunkLesson['title'] ?? null,
                'kind' => $chunkLesson['kind'] ?? CourseImportLessonKind::Session,
                'blocks' => $blocks,
            ];
        }

        return $lessons;
    }

    /**
     * @param  list<array<string, mixed>>  $lessons
     * @param  list<string>  $warnings
     * @return array{
     *     course: list<list<array<string, mixed>>>,
     *     meta: list<CourseImportLessonMeta>,
     *     images: list<array{id: string, work_path: string, filename: string}>,
     *     warnings: list<string>
     * }
     */
    public function buildCourse(array $lessons, CourseImportPreparedDocument $document, array $warnings = []): array
    {
        $maxLessons = max(1, (int) config('course_import.limits.max_lessons', 100));
        $maxBlocks = max(1, (int) config('course_import.limits.max_total_blocks', 1000));
        $maxBlocksPerLesson = max(1, (int) config('course_import.limits.max_blocks_per_lesson', 100));

        $lessons = $this->mergeTitleLessons($lessons);

        if ($lessons === []) {
            throw new CourseImportFailure('empty_course', 'Не удалось собрать ни одного урока.');
        }

        if (count($lessons) > $maxLessons) {
            throw new CourseImportFailure(
                'too_many_lessons',
                "Получилось больше {$maxLessons} уроков. Разделите документ на части.",
            );
        }

        $course = [];
        $meta = [];
        $images = [];
        $totalBlocks = 0;

        foreach ($lessons as $lesson) {
            $blocks = $lesson['blocks'] ?? [];

            if (! is_array($blocks) || $blocks === []) {
                continue;
            }

            if (count($blocks) > $maxBlocksPerLesson) {
                throw new CourseImportFailure(
                    'too_many_blocks',
                    'В одном уроке слишком много блоков. Разделите материал на части.',
                );
            }

            $finalBlocks = [];

            foreach ($blocks as $block) {
                $finalImages = [];

                foreach ($block['images'] ?? [] as $imageId) {
                    if (! is_string($imageId)) {
                        continue;
                    }

                    $image = $document->image($imageId);

                    if ($image === null) {
                        $warnings[] = 'Изображение не найдено в исходнике и пропущено.';

                        continue;
                    }

                    $filename = basename($image->path);
                    $finalImages[] = 'images/'.$filename;
                    $images[$imageId] = [
                        'id' => $imageId,
                        'work_path' => $image->path,
                        'filename' => $filename,
                    ];
                }

                $finalBlocks[] = [
                    'html' => (string) ($block['html'] ?? ''),
                    'task' => $this->finalTask($block['task'] ?? null),
                    'images' => array_values(array_unique($finalImages)),
                ];
            }

            if ($finalBlocks === []) {
                continue;
            }

            $course[] = $finalBlocks;
            $meta[] = new CourseImportLessonMeta(
                title: $lesson['title'] ?? null,
                kind: $lesson['kind'] ?? CourseImportLessonKind::Session,
                blockCount: count($finalBlocks),
            );

            $totalBlocks += count($finalBlocks);

            if ($totalBlocks > $maxBlocks) {
                throw new CourseImportFailure(
                    'too_many_blocks',
                    'В курсе слишком много блоков. Разделите материал на части.',
                );
            }
        }

        if ($course === []) {
            throw new CourseImportFailure('empty_course', 'Не удалось собрать ни одного урока.');
        }

        return [
            'course' => $course,
            'meta' => $meta,
            'images' => array_values($images),
            'warnings' => array_values(array_unique($warnings)),
        ];
    }

    /**
     * @param  array<string, mixed>  $rawBlock
     * @param  array<string, bool>  $knownImages
     * @param  list<string>  $unknownImages
     * @return array{html: string, task: array<string, string|null>|null, images: list<string>}|null
     */
    private function normalizeBlock(array $rawBlock, array $knownImages, array &$unknownImages): ?array
    {
        $rawHtml = is_string($rawBlock['html'] ?? null) ? $rawBlock['html'] : '';
        $html = $this->sanitizeContent($rawHtml);
        $images = [];

        if (is_array($rawBlock['images'] ?? null)) {
            foreach ($rawBlock['images'] as $imageId) {
                if (! is_string($imageId) || $imageId === '') {
                    continue;
                }

                if (isset($knownImages[$imageId])) {
                    $images[] = $imageId;
                } else {
                    $unknownImages[] = $imageId;
                }
            }
        }

        // Модель могла оставить <img data-import-image> в html, несмотря на
        // запрет. Санитайзер его удалит, но ID изображения надо сохранить.
        if (preg_match_all('/data-import-image="([^"]+)"/', $rawHtml, $matches) > 0) {
            foreach ($matches[1] as $imageId) {
                if (isset($knownImages[$imageId])) {
                    $images[] = $imageId;
                }
            }
        }

        $task = $this->normalizeTask($rawBlock['task'] ?? null);

        $plain = $this->plain($html);

        if ($plain === '') {
            $html = '';
        }

        if ($html === '' && $task === null && $images === []) {
            return null;
        }

        return [
            'html' => $html,
            'task' => $task,
            'images' => array_values(array_unique($images)),
        ];
    }

    /**
     * @return array{question: string, reference_answer: string|null, solution: string|null}|null
     */
    private function normalizeTask(mixed $raw): ?array
    {
        if (is_string($raw)) {
            $question = $this->sanitizeContent($raw);

            if ($this->plain($question) === '') {
                return null;
            }

            return [
                'question' => $question,
                'reference_answer' => null,
                'solution' => null,
            ];
        }

        if (! is_array($raw)) {
            return null;
        }

        $question = $this->sanitizeContent($this->firstString($raw, ['question', 'condition', 'prompt', 'task', 'text']) ?? '');
        $answer = $this->sanitizeContent($this->firstString($raw, ['reference_answer', 'reference', 'answer', 'correct_answer']) ?? '');
        $solution = $this->sanitizeContent($this->firstString($raw, ['solution', 'explanation', 'reasoning']) ?? '');

        if ($this->plain($question) === '') {
            return null;
        }

        return [
            'question' => $question,
            'reference_answer' => $this->plain($answer) === '' ? null : $answer,
            'solution' => $this->plain($solution) === '' ? null : $solution,
        ];
    }

    /**
     * @param  array<string, mixed>  $task
     * @return array<string, string|null>
     */
    private function finalTask(mixed $task): ?array
    {
        if (! is_array($task)) {
            return null;
        }

        $question = (string) ($task['question'] ?? '');

        if ($question === '') {
            return null;
        }

        return [
            'question' => $question,
            'reference_answer' => is_string($task['reference_answer'] ?? null) ? $task['reference_answer'] : null,
            'solution' => is_string($task['solution'] ?? null) ? $task['solution'] : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $raw
     * @param  list<string>  $keys
     */
    private function firstString(array $raw, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (is_string($raw[$key] ?? null) && trim($raw[$key]) !== '') {
                return $raw[$key];
            }
        }

        return null;
    }

    /**
     * Титульный лист приходит от LLM служебным уроком kind=title, чтобы его
     * можно было выделить из любого чанка. В итоговом курсе отдельного
     * title-урока нет: его блоки переносятся в начало первого обычного урока.
     * Если обычных уроков нет, титул становится первым уроком (session).
     *
     * @param  list<array<string, mixed>>  $lessons
     * @return list<array<string, mixed>>
     */
    private function mergeTitleLessons(array $lessons): array
    {
        $titleBlocks = [];
        $titleLessonTitle = null;
        $regular = [];

        foreach ($lessons as $lesson) {
            if (($lesson['kind'] ?? null) === CourseImportLessonKind::Title) {
                $titleLessonTitle ??= $lesson['title'] ?? null;

                if (is_array($lesson['blocks'] ?? null)) {
                    $titleBlocks = array_merge($titleBlocks, $lesson['blocks']);
                }

                continue;
            }

            $regular[] = $lesson;
        }

        if ($titleBlocks === []) {
            return $regular;
        }

        if ($regular === []) {
            return [[
                'title' => $titleLessonTitle,
                'kind' => CourseImportLessonKind::Session,
                'blocks' => $titleBlocks,
            ]];
        }

        $regular[0]['blocks'] = array_merge($titleBlocks, (array) ($regular[0]['blocks'] ?? []));

        return $regular;
    }

    /**
     * @param  list<array<string, mixed>>  $blocks
     */
    private function lessonKind(mixed $rawKind, array $blocks): CourseImportLessonKind
    {
        if (is_string($rawKind)) {
            $kind = CourseImportLessonKind::tryFrom(strtolower(trim($rawKind)));

            if ($kind !== null) {
                return $kind;
            }
        }

        foreach ($blocks as $block) {
            if (($block['task'] ?? null) === null) {
                return CourseImportLessonKind::Session;
            }
        }

        return CourseImportLessonKind::Assignment;
    }

    private function plainTitle(mixed $raw): ?string
    {
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        $title = trim(strip_tags(html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8')));

        if ($title === '') {
            return null;
        }

        return mb_substr($title, 0, 255);
    }

    private function sanitizeContent(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }

        return $this->sanitizer->sanitize($html);
    }

    private function plain(string $html): string
    {
        return trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
}
