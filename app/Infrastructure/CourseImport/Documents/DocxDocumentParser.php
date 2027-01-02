<?php

declare(strict_types=1);

namespace App\Infrastructure\CourseImport\Documents;

use App\Application\CourseImport\DTO\CourseImportPreparedDocument;
use App\Domain\CourseImport\Exceptions\CourseImportFailure;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use ZipArchive;

/**
 * DOCX → нормализованный HTML для LLM.
 *
 * Текст, заголовки, списки, таблицы и картинки идут в естественном порядке.
 * OMML-формулы конвертируются в LaTeX (OmmlToLatexConverter), картинки
 * складываются в work/images/ и заменяются плейсхолдерами
 * <img data-import-image="img_0001">. Внешние (r:link) изображения не
 * читаем: это может быть произвольный локальный путь.
 */
final class DocxDocumentParser
{
    private const W_NS = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    private const R_NS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    private const A_NS = 'http://schemas.openxmlformats.org/drawingml/2006/main';

    private const M_NS = 'http://schemas.openxmlformats.org/officeDocument/2006/math';

    private ?ZipArchive $zip = null;

    private ?DocumentAssetCollector $assets = null;

    /** @var array<string, string> rId → target внутри word/ */
    private array $relationships = [];

    /** @var array<string, string|null> rId → image id или null */
    private array $imageIds = [];

    /** @var array<string, string> "{numId}:{ilvl}" → bullet|ordered */
    private array $listFormats = [];

    public function __construct(private readonly OmmlToLatexConverter $omml) {}

    public function parse(string $sourcePath, string $workDir): CourseImportPreparedDocument
    {
        $this->zip = new ZipArchive;
        $this->imageIds = [];
        $this->relationships = [];
        $this->listFormats = [];

        if ($this->zip->open($sourcePath) !== true) {
            throw new CourseImportFailure('invalid_docx', 'Не удалось открыть DOCX-файл.');
        }

        try {
            $this->assets = new DocumentAssetCollector(
                workDir: $workDir,
                minWidth: (int) config('course_import.images.min_width', 32),
                minHeight: (int) config('course_import.images.min_height', 32),
                maxImages: (int) config('course_import.limits.max_images', 300),
                maxImageBytes: (int) config('course_import.images.max_bytes', 10485760),
            );

            $documentXml = $this->zip->getFromName('word/document.xml');

            if (! is_string($documentXml) || $documentXml === '') {
                throw new CourseImportFailure('invalid_docx', 'В DOCX-файле нет основного документа.');
            }

            $this->loadRelationships();
            $this->loadNumbering();

            $dom = new DOMDocument;
            $previous = libxml_use_internal_errors(true);

            try {
                $loaded = $dom->loadXML($documentXml, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE);
            } finally {
                libxml_clear_errors();
                libxml_use_internal_errors($previous);
            }

            if (! $loaded) {
                throw new CourseImportFailure('invalid_docx', 'Не удалось разобрать структуру DOCX-файла.');
            }

            $xpath = new DOMXPath($dom);
            $xpath->registerNamespace('w', self::W_NS);
            $bodyNodes = $xpath->query('//w:body');

            if ($bodyNodes === false || $bodyNodes->length === 0) {
                throw new CourseImportFailure('invalid_docx', 'В DOCX-файле нет тела документа.');
            }

            $html = '';

            foreach ($bodyNodes->item(0)->childNodes as $child) {
                $html .= $this->renderBlock($child);
            }

            $html = trim($html);
            $images = $this->assets->images();

            if ($html === '' && $images === []) {
                throw new CourseImportFailure('empty_document', 'В документе не найден учебный текст.');
            }

            return new CourseImportPreparedDocument(
                format: 'docx',
                html: $html,
                images: $images,
                pages: [],
                pageCount: 0,
                warnings: $this->assets->warnings,
            );
        } finally {
            $this->zip->close();
            $this->assets = null;
        }
    }

    private function renderBlock(DOMNode $node): string
    {
        if (! $node instanceof DOMElement) {
            return '';
        }

        if ($node->namespaceURI === self::M_NS) {
            return $this->renderMath($node);
        }

        if ($node->namespaceURI !== self::W_NS) {
            return '';
        }

        return match ($node->localName) {
            'p' => $this->renderParagraph($node),
            'tbl' => $this->renderTable($node),
            'sdt' => $this->renderSdt($node),
            'ins', 'smartTag', 'customXml' => $this->renderChildrenAsBlocks($node),
            'sectPr', 'bookmarkStart', 'bookmarkEnd', 'proofErr' => '',
            default => '',
        };
    }

    private function renderChildrenAsBlocks(DOMElement $element): string
    {
        $html = '';

        foreach ($element->childNodes as $child) {
            $html .= $this->renderBlock($child);
        }

        return $html;
    }

    private function renderSdt(DOMElement $element): string
    {
        $content = $this->directChild($element, 'sdtContent');

        return $content ? $this->renderChildrenAsBlocks($content) : '';
    }

    private function renderTable(DOMElement $table): string
    {
        $rows = '';

        foreach ($table->childNodes as $row) {
            if (
                ! $row instanceof DOMElement
                || $row->namespaceURI !== self::W_NS
                || $row->localName !== 'tr'
            ) {
                continue;
            }

            $cells = '';

            foreach ($row->childNodes as $cell) {
                if (
                    ! $cell instanceof DOMElement
                    || $cell->namespaceURI !== self::W_NS
                    || $cell->localName !== 'tc'
                ) {
                    continue;
                }

                $content = '';

                foreach ($cell->childNodes as $child) {
                    $content .= $this->renderBlock($child);
                }

                $cells .= '<td>'.$content.'</td>';
            }

            $rows .= '<tr>'.$cells.'</tr>';
        }

        return $rows === '' ? '' : '<table><tbody>'.$rows.'</tbody></table>';
    }

    private function renderParagraph(DOMElement $paragraph): string
    {
        $properties = $this->directChild($paragraph, 'pPr');
        $content = '';

        foreach ($paragraph->childNodes as $child) {
            $content .= $this->renderInline($child);
        }

        $content = trim($content);

        if ($content === '') {
            return '';
        }

        $list = $this->listKind($properties);

        if ($list !== null) {
            $tag = $list === 'ordered' ? 'ol' : 'ul';

            return '<'.$tag.'><li>'.$content.'</li></'.$tag.'>';
        }

        $heading = $this->headingLevel($properties);

        if ($heading !== null) {
            return '<h'.$heading.'>'.$content.'</h'.$heading.'>';
        }

        return '<p>'.$content.'</p>';
    }

    private function renderInline(DOMNode $node): string
    {
        if ($node->nodeType === XML_TEXT_NODE) {
            return $this->escape($node->nodeValue ?? '');
        }

        if (! $node instanceof DOMElement) {
            return '';
        }

        if ($node->namespaceURI === self::M_NS) {
            return $this->renderMath($node);
        }

        if ($node->namespaceURI !== self::W_NS) {
            return $this->renderInlineChildren($node);
        }

        return match ($node->localName) {
            'r' => $this->renderRun($node),
            't' => $this->escape($node->textContent),
            'tab' => ' ',
            'br', 'cr' => '<br>',
            'noBreakHyphen' => '-',
            'drawing' => $this->renderImageElement($node),
            'pict' => $this->renderImageElement($node),
            'instrText', 'delText', 'rPr', 'pPr', 'bookmarkStart', 'bookmarkEnd',
            'proofErr', 'commentRangeStart', 'commentRangeEnd', 'del' => '',
            'hyperlink', 'ins', 'smartTag', 'sdt', 'sdtContent', 'fldSimple' => $this->renderInlineChildren($node),
            default => $this->renderInlineChildren($node),
        };
    }

    private function renderInlineChildren(DOMElement $element): string
    {
        $out = '';

        foreach ($element->childNodes as $child) {
            $out .= $this->renderInline($child);
        }

        return $out;
    }

    private function renderRun(DOMElement $run): string
    {
        $properties = $this->directChild($run, 'rPr');
        $content = '';

        foreach ($run->childNodes as $child) {
            if ($child instanceof DOMElement && $child->namespaceURI === self::W_NS && $child->localName === 'rPr') {
                continue;
            }

            $content .= $this->renderInline($child);
        }

        if ($content === '') {
            return '';
        }

        if ($properties !== null) {
            if ($this->isPropertyOn($this->directChild($properties, 'b'))) {
                $content = '<strong>'.$content.'</strong>';
            }

            if ($this->isPropertyOn($this->directChild($properties, 'i'))) {
                $content = '<em>'.$content.'</em>';
            }

            $vertical = $this->directChild($properties, 'vertAlign');
            $verticalValue = $vertical?->getAttributeNS(self::W_NS, 'val');

            if ($verticalValue === 'superscript') {
                $content = '<sup>'.$content.'</sup>';
            } elseif ($verticalValue === 'subscript') {
                $content = '<sub>'.$content.'</sub>';
            }
        }

        return $content;
    }

    private function renderMath(DOMElement $element): string
    {
        $latex = $this->omml->convert($element);

        if ($latex === '') {
            return '';
        }

        if ($element->localName === 'oMathPara') {
            return '\\['.$latex.'\\]';
        }

        return '\\('.$latex.'\\)';
    }

    private function renderImageElement(DOMElement $element): string
    {
        $relationshipId = null;

        foreach ($element->getElementsByTagName('*') as $descendant) {
            if (! $descendant instanceof DOMElement) {
                continue;
            }

            if (strtolower($descendant->localName) === 'blip') {
                $relationshipId = $descendant->getAttributeNS(self::R_NS, 'embed');
                break;
            }

            if (strtolower($descendant->localName) === 'imagedata') {
                $relationshipId = $descendant->getAttributeNS(self::R_NS, 'id');
                break;
            }
        }

        if ($relationshipId === null || $relationshipId === '') {
            return '';
        }

        if (array_key_exists($relationshipId, $this->imageIds)) {
            $imageId = $this->imageIds[$relationshipId];

            return $imageId === null
                ? ''
                : '<img data-import-image="'.$imageId.'" alt="">';
        }

        $target = $this->relationships[$relationshipId] ?? null;

        if ($target === null) {
            $this->imageIds[$relationshipId] = null;

            return '';
        }

        $zipPath = str_starts_with($target, '/') ? ltrim($target, '/') : 'word/'.$target;
        $encoded = $this->zip?->getFromName($zipPath);

        if (! is_string($encoded) || $encoded === '') {
            $this->imageIds[$relationshipId] = null;

            return '';
        }

        $image = $this->assets?->addImageFromString($encoded);

        if ($image === null) {
            $this->imageIds[$relationshipId] = null;

            return '';
        }

        $this->imageIds[$relationshipId] = $image->id;

        return '<img data-import-image="'.$image->id.'" alt="">';
    }

    private function loadRelationships(): void
    {
        $xml = $this->zip?->getFromName('word/_rels/document.xml.rels');

        if (! is_string($xml) || $xml === '') {
            return;
        }

        $dom = new DOMDocument;

        if (! @$dom->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT)) {
            return;
        }

        foreach ($dom->getElementsByTagName('Relationship') as $relationship) {
            if (! $relationship instanceof DOMElement) {
                continue;
            }

            if ($relationship->getAttribute('TargetMode') === 'External') {
                continue;
            }

            $type = $relationship->getAttribute('Type');
            $id = $relationship->getAttribute('Id');
            $target = $relationship->getAttribute('Target');

            if ($type !== '' && str_ends_with($type, '/image') && $id !== '' && $target !== '') {
                $this->relationships[$id] = $target;
            }
        }
    }

    private function loadNumbering(): void
    {
        $xml = $this->zip?->getFromName('word/numbering.xml');

        if (! is_string($xml) || $xml === '') {
            return;
        }

        $dom = new DOMDocument;

        if (! @$dom->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT)) {
            return;
        }

        $abstractFormats = [];

        foreach ($dom->getElementsByTagNameNS(self::W_NS, 'abstractNum') as $abstractNum) {
            if (! $abstractNum instanceof DOMElement) {
                continue;
            }

            $abstractId = $abstractNum->getAttributeNS(self::W_NS, 'abstractNumId');

            if ($abstractId === '') {
                continue;
            }

            foreach ($abstractNum->getElementsByTagNameNS(self::W_NS, 'lvl') as $level) {
                if (! $level instanceof DOMElement) {
                    continue;
                }

                $levelIndex = $level->getAttributeNS(self::W_NS, 'ilvl');
                $numFmt = $level->getElementsByTagNameNS(self::W_NS, 'numFmt')->item(0);

                if ($numFmt instanceof DOMElement) {
                    $abstractFormats[$abstractId.':'.$levelIndex] = $numFmt->getAttributeNS(self::W_NS, 'val');
                }
            }
        }

        foreach ($dom->getElementsByTagNameNS(self::W_NS, 'num') as $num) {
            if (! $num instanceof DOMElement) {
                continue;
            }

            $numId = $num->getAttributeNS(self::W_NS, 'numId');
            $abstractRef = $num->getElementsByTagNameNS(self::W_NS, 'abstractNumId')->item(0);

            if ($numId === '' || ! $abstractRef instanceof DOMElement) {
                continue;
            }

            $abstractId = $abstractRef->getAttributeNS(self::W_NS, 'val');

            foreach ($abstractFormats as $key => $format) {
                if (str_starts_with($key, $abstractId.':')) {
                    $level = substr($key, strlen($abstractId) + 1);
                    $this->listFormats[$numId.':'.$level] = $format === 'bullet' ? 'bullet' : 'ordered';
                }
            }
        }
    }

    private function listKind(?DOMElement $properties): ?string
    {
        if ($properties === null) {
            return null;
        }

        $numPr = $this->directChild($properties, 'numPr');

        if ($numPr === null) {
            return null;
        }

        $numId = $this->directChild($numPr, 'numId')?->getAttributeNS(self::W_NS, 'val');
        $ilvl = $this->directChild($numPr, 'ilvl')?->getAttributeNS(self::W_NS, 'val') ?? '0';

        if ($numId === null || $numId === '' || $numId === '0') {
            return null;
        }

        $format = $this->listFormats[$numId.':'.$ilvl] ?? 'bullet';

        return $format === 'bullet' ? 'bullet' : 'ordered';
    }

    private function headingLevel(?DOMElement $properties): ?int
    {
        if ($properties === null) {
            return null;
        }

        $style = $this->directChild($properties, 'pStyle')?->getAttributeNS(self::W_NS, 'val');

        if (is_string($style)) {
            if (preg_match('/^(?:heading|заголовок|hs)\s*([1-6])$/iu', trim($style), $matches) === 1) {
                return (int) $matches[1];
            }

            if (strcasecmp($style, 'Title') === 0) {
                return 1;
            }
        }

        $outline = $this->directChild($properties, 'outlineLvl')?->getAttributeNS(self::W_NS, 'val');

        if (is_string($outline) && ctype_digit($outline)) {
            $level = (int) $outline + 1;

            if ($level >= 1 && $level <= 6) {
                return $level;
            }
        }

        return null;
    }

    private function isPropertyOn(?DOMElement $element): bool
    {
        if ($element === null) {
            return false;
        }

        $value = strtolower($element->getAttributeNS(self::W_NS, 'val'));

        return ! in_array($value, ['0', 'false', 'off', 'none'], true);
    }

    private function directChild(DOMElement $element, string $localName): ?DOMElement
    {
        foreach ($element->childNodes as $child) {
            if (
                $child instanceof DOMElement
                && $child->namespaceURI === self::W_NS
                && $child->localName === $localName
            ) {
                return $child;
            }
        }

        return null;
    }

    private function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
