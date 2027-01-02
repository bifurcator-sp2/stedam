<?php

declare(strict_types=1);

namespace App\Infrastructure\CourseImport\Documents;

use App\Domain\CourseImport\Exceptions\CourseImportFailure;

/**
 * Читает закладки/оглавление PDF через qpdf --json.
 * Возвращает плоский список страниц-начал; при ошибке бросает
 * CourseImportFailure, чтобы вызывающий код мог откатиться на страницы.
 */
final readonly class PdfOutlineExtractor
{
    public function __construct(private DocumentCommandRunner $commands) {}

    /**
     * @return list<array{page:int, title:string}>
     */
    public function extract(string $sourcePath): array
    {
        $binary = $this->commands->find((string) config('course_import.binaries.qpdf', 'qpdf'));

        if ($binary === null) {
            throw new CourseImportFailure(
                'tool_missing',
                'Утилита qpdf для чтения закладок PDF не установлена.',
            );
        }

        $json = $this->commands->run(
            [$binary, '--json', '--json-key=outlines', $sourcePath],
            'pdf_outline_failed',
            'Не удалось прочитать закладки PDF.',
        );

        $decoded = json_decode($json, true);

        if (! is_array($decoded)) {
            throw new CourseImportFailure(
                'pdf_outline_failed',
                'Не удалось разобрать закладки PDF.',
            );
        }

        $nodes = $decoded['outlines'] ?? [];

        if (! is_array($nodes)) {
            return [];
        }

        $result = [];
        $this->flatten($nodes, $result);

        return $result;
    }

    /**
     * @param  array<int, mixed>  $nodes
     * @param  list<array{page:int, title:string}>  $result
     */
    private function flatten(array $nodes, array &$result): void
    {
        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }

            $page = $node['destpageposfrom1'] ?? null;

            if (is_int($page) && $page > 0) {
                $title = $node['title'] ?? null;

                $result[] = [
                    'page' => $page,
                    'title' => is_string($title) ? trim($title) : '',
                ];
            }

            $kids = $node['kids'] ?? null;

            if (is_array($kids)) {
                $this->flatten($kids, $result);
            }
        }
    }
}
