<?php

declare(strict_types=1);

namespace App\Infrastructure\CourseImport\Documents;

use App\Application\CourseImport\DTO\CourseImportPreparedDocument;
use App\Domain\CourseImport\Exceptions\CourseImportFailure;
use Illuminate\Support\Facades\File;

/**
 * Старый .doc: пытаемся конвертировать в .docx через LibreOffice и
 * разобрать DOCX-парсером. Если LibreOffice нет/не смог — текстовый
 * fallback через antiword (без картинок и формул-LaTeX).
 */
final class DocDocumentParser
{
    public function __construct(
        private readonly DocumentCommandRunner $commands,
        private readonly DocxDocumentParser $docx,
    ) {}

    public function parse(string $sourcePath, string $workDir): CourseImportPreparedDocument
    {
        $soffice = $this->commands->find((string) config('course_import.binaries.soffice', 'soffice'));
        $lastError = null;

        if ($soffice !== null) {
            $tempDirectory = $workDir.'/doc-convert-'.bin2hex(random_bytes(4));
            @mkdir($tempDirectory.'/profile', 0775, true);

            try {
                $this->commands->run(
                    [
                        $soffice,
                        '-env:UserInstallation=file://'.$tempDirectory.'/profile',
                        '--headless',
                        '--norestore',
                        '--convert-to',
                        'docx:MS Word 2007 XML',
                        '--outdir',
                        $tempDirectory,
                        $sourcePath,
                    ],
                    'doc_conversion_failed',
                    'Не удалось преобразовать DOC-файл.',
                );

                $candidates = glob($tempDirectory.'/*.docx') ?: [];

                if ($candidates === []) {
                    throw new CourseImportFailure('doc_conversion_failed', 'Не удалось преобразовать DOC-файл.');
                }

                $document = $this->docx->parse($candidates[0], $workDir);

                return new CourseImportPreparedDocument(
                    format: 'doc',
                    html: $document->html,
                    images: $document->images,
                    pages: [],
                    pageCount: 0,
                    warnings: $document->warnings,
                );
            } catch (CourseImportFailure $e) {
                $lastError = $e;
            } finally {
                File::deleteDirectory($tempDirectory);
            }
        }

        $antiword = $this->commands->find((string) config('course_import.binaries.antiword', 'antiword'));

        if ($antiword !== null) {
            $text = $this->commands->run(
                [$antiword, $sourcePath],
                'doc_text_extraction_failed',
                'Не удалось извлечь текст из DOC-файла.',
            );

            $html = $this->plainTextToHtml($text);

            if ($html === '') {
                throw new CourseImportFailure('empty_document', 'В документе не найден учебный текст.');
            }

            return new CourseImportPreparedDocument(
                format: 'doc',
                html: $html,
                images: [],
                pages: [],
                pageCount: 0,
                warnings: [
                    'DOC обработан в текстовом режиме (antiword): изображения и формулы могут отсутствовать.',
                ],
            );
        }

        throw $lastError ?? new CourseImportFailure(
            'tool_missing',
            'Для DOC-файлов нужен LibreOffice (soffice) или antiword.',
        );
    }

    private function plainTextToHtml(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $parts = preg_split('/\n\s*\n/u', trim($text)) ?: [];
        $html = '';

        foreach ($parts as $part) {
            $part = trim($part);

            if ($part !== '') {
                $html .= '<p>'.nl2br(
                    htmlspecialchars($part, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8'),
                    false,
                ).'</p>';
            }
        }

        return $html;
    }
}
