<?php

declare(strict_types=1);

namespace App\Infrastructure\CourseImport\Documents;

use App\Application\CourseImport\DTO\CourseImportPreparedDocument;
use App\Domain\CourseImport\Exceptions\CourseImportFailure;
use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * HTML → нормализованный HTML для LLM.
 *
 * Убирает скрипты/стили/атрибуты, картинки (data: и внешние http(s))
 * складывает в work/images/ и заменяет плейсхолдерами. Относительные
 * картинки не читаем: загружен только один HTML-файл, соседних файлов нет.
 */
final class HtmlDocumentParser
{
    /** @var list<string> */
    private const ALLOWED = [
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p', 'br', 'hr', 'ul', 'ol', 'li',
        'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td', 'blockquote',
        'pre', 'code', 'strong', 'em', 'b', 'i', 'u', 's', 'sub', 'sup',
        'div', 'span', 'section', 'article', 'header', 'footer', 'figure',
        'figcaption', 'a', 'caption', 'dl', 'dt', 'dd',
    ];

    /** @var list<string> */
    private const DROP = [
        'script', 'style', 'noscript', 'iframe', 'object', 'embed', 'form',
        'input', 'button', 'select', 'textarea', 'meta', 'link', 'base',
        'svg', 'canvas', 'template', 'video', 'audio', 'source',
    ];

    private ?DocumentAssetCollector $assets = null;

    /** @var array<string, string|null> hash(src) → image id|null */
    private array $imageCache = [];

    public function __construct(private readonly RemoteImageFetcher $remoteImages) {}

    public function parse(string $sourcePath, string $workDir): CourseImportPreparedDocument
    {
        $html = @file_get_contents($sourcePath);

        if (! is_string($html) || trim($html) === '') {
            throw new CourseImportFailure('invalid_html', 'HTML-файл пуст.');
        }

        if (str_starts_with($html, "\xEF\xBB\xBF")) {
            $html = substr($html, 3);
        }

        if (! mb_check_encoding($html, 'UTF-8')) {
            $html = mb_convert_encoding($html, 'UTF-8', 'Windows-1251');
        }

        $this->assets = new DocumentAssetCollector(
            workDir: $workDir,
            minWidth: (int) config('course_import.images.min_width', 32),
            minHeight: (int) config('course_import.images.min_height', 32),
            maxImages: (int) config('course_import.limits.max_images', 300),
            maxImageBytes: (int) config('course_import.images.max_bytes', 10485760),
        );
        $this->imageCache = [];

        $dom = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);

        try {
            $loaded = $dom->loadHTML(
                '<?xml encoding="UTF-8">'.$html,
                LIBXML_NONET | LIBXML_COMPACT | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_PARSEHUGE,
            );
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if (! $loaded) {
            throw new CourseImportFailure('invalid_html', 'Не удалось разобрать HTML-файл.');
        }

        $body = $dom->getElementsByTagName('body')->item(0);
        $root = $body instanceof DOMElement ? $body : $dom->documentElement;

        if (! $root instanceof DOMElement) {
            throw new CourseImportFailure('invalid_html', 'В HTML-файле нет содержимого.');
        }

        $output = '';

        foreach ($root->childNodes as $child) {
            $output .= $this->renderNode($child, false);
        }

        $output = trim($output);
        $images = $this->assets->images();

        if ($output === '' && $images === []) {
            throw new CourseImportFailure('empty_document', 'В документе не найден учебный текст.');
        }

        return new CourseImportPreparedDocument(
            format: 'html',
            html: $output,
            images: $images,
            pages: [],
            pageCount: 0,
            warnings: $this->assets->warnings,
        );
    }

    private function renderNode(DOMNode $node, bool $preserveWhitespace): string
    {
        if ($node->nodeType === XML_TEXT_NODE || $node->nodeType === XML_CDATA_SECTION_NODE) {
            $text = $node->nodeValue ?? '';

            if (! $preserveWhitespace) {
                $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
            }

            return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
        }

        if (! $node instanceof DOMElement) {
            return '';
        }

        $tag = strtolower($node->localName);

        if (in_array($tag, self::DROP, true)) {
            return '';
        }

        if ($tag === 'img') {
            return $this->renderImage($node);
        }

        if ($tag === 'body' || $tag === 'html') {
            return $this->renderChildren($node, $preserveWhitespace);
        }

        if ($tag === 'a') {
            $href = trim($node->getAttribute('href'));
            $scheme = strtolower((string) parse_url($href, PHP_URL_SCHEME));

            if (! in_array($scheme, ['http', 'https', 'mailto'], true)) {
                return $this->renderChildren($node, $preserveWhitespace);
            }

            return '<a href="'.htmlspecialchars($href, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8').'">'
                .$this->renderChildren($node, $preserveWhitespace)
                .'</a>';
        }

        if (! in_array($tag, self::ALLOWED, true)) {
            return $this->renderChildren($node, $preserveWhitespace);
        }

        if (in_array($tag, ['br', 'hr'], true)) {
            return '<'.$tag.'>';
        }

        $children = $this->renderChildren($node, $preserveWhitespace || in_array($tag, ['pre', 'code'], true));

        return '<'.$tag.'>'.$children.'</'.$tag.'>';
    }

    private function renderChildren(DOMElement $element, bool $preserveWhitespace): string
    {
        $output = '';

        foreach ($element->childNodes as $child) {
            $output .= $this->renderNode($child, $preserveWhitespace);
        }

        return $output;
    }

    private function renderImage(DOMElement $image): string
    {
        $source = trim($image->getAttribute('src'));

        if ($source === '') {
            return '';
        }

        if (str_starts_with(strtolower($source), 'data:image/')) {
            $binary = $this->decodeDataUri($source);

            if ($binary === null) {
                return '';
            }

            $cached = $this->cacheLookup($source, $binary);

            return $cached === null ? '' : '<img data-import-image="'.$cached.'" alt="">';
        }

        $scheme = strtolower((string) parse_url($source, PHP_URL_SCHEME));

        if (! in_array($scheme, ['http', 'https'], true)) {
            return '';
        }

        if (! (bool) config('course_import.images.fetch.enabled', true)) {
            return '';
        }

        $cacheKey = 'url:'.sha1($source);

        if (array_key_exists($cacheKey, $this->imageCache)) {
            $imageId = $this->imageCache[$cacheKey];

            return $imageId === null ? '' : '<img data-import-image="'.$imageId.'" alt="">';
        }

        $binary = $this->remoteImages->fetch($source);

        if ($binary === null) {
            $this->imageCache[$cacheKey] = null;

            return '';
        }

        $image = $this->assets?->addImageFromString($binary);
        $this->imageCache[$cacheKey] = $image?->id;

        return $image === null ? '' : '<img data-import-image="'.$image->id.'" alt="">';
    }

    private function cacheLookup(string $source, string $binary): ?string
    {
        $cacheKey = 'data:'.sha1($source);

        if (array_key_exists($cacheKey, $this->imageCache)) {
            return $this->imageCache[$cacheKey];
        }

        $image = $this->assets?->addImageFromString($binary);
        $this->imageCache[$cacheKey] = $image?->id;

        return $this->imageCache[$cacheKey];
    }

    private function decodeDataUri(string $source): ?string
    {
        if (preg_match('/^data:image\/(?:png|jpe?g|gif|webp|bmp);base64,(.*)$/is', $source, $matches) !== 1) {
            return null;
        }

        $payload = preg_replace('/\s+/', '', $matches[1]) ?? $matches[1];

        if (strlen($payload) > (int) ceil(config('course_import.images.max_bytes', 10485760) * 4 / 3) + 16) {
            return null;
        }

        $binary = base64_decode($payload, true);

        return is_string($binary) && $binary !== '' ? $binary : null;
    }
}
