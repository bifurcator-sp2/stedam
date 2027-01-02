<?php

declare(strict_types=1);

namespace App\Infrastructure\CourseImport\Html;

use App\Application\CourseImport\Ports\CourseImportHtmlSanitizerInterface;
use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * Whitelist-санитайзер учебного HTML. Свой, без внешних зависимостей:
 * контент приходит от LLM и не является доверенным.
 *
 * Разрешены только структурные теги и ссылки http(s)/mailto. Все атрибуты
 * кроме href/colspan/rowspan/start удаляются; script/style и любые img
 * выбрасываются. Формулы LaTeX остаются текстом внутри \( \) / \[ \].
 */
final class DomCourseImportHtmlSanitizer implements CourseImportHtmlSanitizerInterface
{
    /** @var list<string> */
    private const ALLOWED = [
        'p', 'br', 'hr', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
        'strong', 'em', 'b', 'i', 'u', 's', 'code', 'pre', 'blockquote',
        'ul', 'ol', 'li', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td',
        'sub', 'sup', 'a', 'div', 'span',
    ];

    /** @var list<string> */
    private const DROP = [
        'script', 'style', 'iframe', 'object', 'embed', 'form', 'input', 'button',
        'select', 'textarea', 'link', 'meta', 'base', 'svg', 'math', 'img',
        'video', 'audio', 'source', 'canvas', 'noscript', 'template',
    ];

    /** @var array<string, bool> */
    private const VOID = ['br' => true, 'hr' => true];

    public function __construct() {}

    public function sanitize(string $html): string
    {
        $html = trim($html);

        if ($html === '') {
            return '';
        }

        $html = $this->protectMathTags(mb_scrub($html, 'UTF-8'));

        $previous = libxml_use_internal_errors(true);
        $dom = new DOMDocument('1.0', 'UTF-8');

        try {
            $loaded = $dom->loadHTML(
                '<?xml encoding="UTF-8"><div id="course-import-sanitize-root">'.$html.'</div>',
                LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET,
            );
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if (! $loaded) {
            return $this->escapePlainText($html);
        }

        $root = $dom->getElementById('course-import-sanitize-root');

        if (! $root instanceof DOMElement) {
            $xpath = new \DOMXPath($dom);
            $nodes = $xpath->query('//*[@id="course-import-sanitize-root"]');
            $root = $nodes !== false && $nodes->length > 0 ? $nodes->item(0) : null;
        }

        if (! $root instanceof DOMElement) {
            return $this->escapePlainText($html);
        }

        $output = '';

        foreach ($root->childNodes as $child) {
            $output .= $this->renderNode($child);
        }

        return trim($output);
    }

    /**
     * В HTML символ '<' в математике должен быть сущностью, иначе парсер
     * примет его за начало тега. Модель может этого не сделать — чиним
     * содержимое \( \), \[ \] до разбора.
     */
    private function protectMathTags(string $html): string
    {
        $inlineOpen = preg_quote('\\(', '/');
        $inlineClose = preg_quote('\\)', '/');
        $blockOpen = preg_quote('\\[', '/');
        $blockClose = preg_quote('\\]', '/');

        $pattern = '/('.$inlineOpen.'.*?'.$inlineClose.'|'.$blockOpen.'.*?'.$blockClose.')/su';

        $replaced = preg_replace_callback(
            $pattern,
            static fn (array $match): string => str_replace(['<', '>'], ['&lt;', '&gt;'], $match[0]),
            $html,
        );

        return is_string($replaced) ? $replaced : $html;
    }

    private function renderNode(DOMNode $node): string
    {
        if ($node->nodeType === XML_TEXT_NODE || $node->nodeType === XML_CDATA_SECTION_NODE) {
            return htmlspecialchars(
                $node->nodeValue ?? '',
                ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5,
                'UTF-8',
            );
        }

        if ($node->nodeType !== XML_ELEMENT_NODE) {
            return '';
        }

        /** @var DOMElement $element */
        $element = $node;
        $tag = strtolower($element->nodeName);

        if (in_array($tag, self::DROP, true)) {
            return '';
        }

        $children = '';

        foreach ($element->childNodes as $child) {
            $children .= $this->renderNode($child);
        }

        if (! in_array($tag, self::ALLOWED, true)) {
            return $children;
        }

        if ($tag === 'a') {
            $href = $this->safeHref($element->getAttribute('href'));

            if ($href === null) {
                return $children;
            }

            return '<a href="'.htmlspecialchars($href, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8')
                .'" rel="nofollow noopener noreferrer">'.$children.'</a>';
        }

        if (isset(self::VOID[$tag])) {
            return '<'.$tag.'>';
        }

        $attributes = '';

        if (in_array($tag, ['td', 'th'], true)) {
            foreach (['colspan', 'rowspan'] as $name) {
                $value = $element->getAttribute($name);

                if (ctype_digit($value) && (int) $value >= 1 && (int) $value <= 100) {
                    $attributes .= ' '.$name.'="'.(int) $value.'"';
                }
            }
        }

        if ($tag === 'ol') {
            $start = $element->getAttribute('start');

            if (preg_match('/^-?\d+$/', $start) === 1) {
                $attributes .= ' start="'.(int) $start.'"';
            }
        }

        return '<'.$tag.$attributes.'>'.$children.'</'.$tag.'>';
    }

    private function safeHref(string $href): ?string
    {
        $href = trim($href);

        if ($href === '') {
            return null;
        }

        $scheme = strtolower((string) parse_url($href, PHP_URL_SCHEME));

        if (! in_array($scheme, ['http', 'https', 'mailto'], true)) {
            return null;
        }

        return $href;
    }

    private function escapePlainText(string $html): string
    {
        $text = trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        if ($text === '') {
            return '';
        }

        return '<p>'.htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8').'</p>';
    }
}
