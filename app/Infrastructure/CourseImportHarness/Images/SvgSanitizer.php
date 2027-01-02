<?php

declare(strict_types=1);

namespace App\Infrastructure\CourseImportHarness\Images;

use DOMCdataSection;
use DOMComment;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMProcessingInstruction;

/**
 * Строгий allowlist-санитайзер SVG: только векторные фигуры, текст и
 * минимальные presentation-атрибуты. Удаляет скрипты, foreignObject,
 * внешние ссылки, style/class, обработчики событий и DOCTYPE.
 */
final class SvgSanitizer
{
    private const SVG_NAMESPACE = 'http://www.w3.org/2000/svg';

    private const MAX_ELEMENTS = 5000;

    /** @var list<string> */
    private const ALLOWED_ELEMENTS = [
        'svg', 'g', 'path', 'rect', 'circle', 'ellipse', 'line', 'polyline',
        'polygon', 'text', 'tspan', 'defs', 'marker', 'linearGradient',
        'radialGradient', 'stop', 'clipPath', 'title', 'desc',
    ];

    /** @var list<string> */
    private const ALLOWED_ATTRIBUTES = [
        'xmlns', 'viewBox', 'width', 'height', 'preserveAspectRatio', 'id',
        'fill', 'fill-opacity', 'fill-rule', 'stroke', 'stroke-width',
        'stroke-opacity', 'stroke-linecap', 'stroke-linejoin',
        'stroke-miterlimit', 'stroke-dasharray', 'stroke-dashoffset',
        'opacity', 'transform', 'clip-path', 'clip-rule', 'marker-start',
        'marker-mid', 'marker-end', 'color', 'display', 'visibility', 'd',
        'x', 'y', 'x1', 'y1', 'x2', 'y2', 'cx', 'cy', 'r', 'rx', 'ry',
        'points', 'dx', 'dy', 'font-family', 'font-size', 'font-weight',
        'font-style', 'text-anchor', 'dominant-baseline', 'alignment-baseline',
        'letter-spacing', 'text-decoration', 'markerWidth', 'markerHeight',
        'refX', 'refY', 'orient', 'markerUnits', 'gradientUnits',
        'gradientTransform', 'spreadMethod', 'fx', 'fy', 'fr', 'offset',
        'stop-color', 'stop-opacity',
    ];

    public function sanitize(string $svg, int $maxBytes = 0): ?string
    {
        $svg = trim($svg);

        if ($svg === '' || stripos($svg, '<!DOCTYPE') !== false || stripos($svg, '<!ENTITY') !== false) {
            return null;
        }

        $previous = libxml_use_internal_errors(true);

        try {
            $dom = new DOMDocument('1.0', 'UTF-8');
            $loaded = $dom->loadXML($svg, LIBXML_NONET | LIBXML_COMPACT);

            if (! $loaded) {
                return null;
            }

            $root = $dom->documentElement;

            if (
                $root === null
                || $root->localName !== 'svg'
                || $root->prefix !== ''
                || $root->namespaceURI !== self::SVG_NAMESPACE
            ) {
                return null;
            }

            $this->sanitizeElement($root);
            $elements = 0;

            if (! $this->hasDrawable($root, $elements)) {
                return null;
            }

            $output = $dom->saveXML($root);

            if (! is_string($output) || $output === '') {
                return null;
            }

            if ($maxBytes > 0 && strlen($output) > $maxBytes) {
                return null;
            }

            return $output;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function sanitizeElement(DOMElement $element): void
    {
        $children = [];

        foreach ($element->childNodes as $child) {
            $children[] = $child;
        }

        foreach ($children as $child) {
            if ($child instanceof DOMComment || $child instanceof DOMProcessingInstruction || $child instanceof DOMCdataSection) {
                $element->removeChild($child);

                continue;
            }

            if (! $child instanceof DOMElement) {
                continue;
            }

            if (
                $child->prefix !== ''
                || ! in_array($child->localName, self::ALLOWED_ELEMENTS, true)
            ) {
                $element->removeChild($child);

                continue;
            }

            $this->sanitizeElement($child);
        }

        $this->sanitizeAttributes($element);
    }

    private function sanitizeAttributes(DOMElement $element): void
    {
        $attributes = [];

        foreach ($element->attributes as $attribute) {
            $attributes[] = $attribute;
        }

        foreach ($attributes as $attribute) {
            $name = $attribute->nodeName;
            $value = $attribute->nodeValue ?? '';

            if (! in_array($name, self::ALLOWED_ATTRIBUTES, true)) {
                $element->removeAttributeNode($attribute);

                continue;
            }

            if ($name === 'xmlns' && $value !== self::SVG_NAMESPACE) {
                $element->removeAttributeNode($attribute);

                continue;
            }

            if (
                stripos($value, 'javascript:') !== false
                || stripos($value, 'data:') !== false
                || stripos($value, '<script') !== false
                || stripos($value, 'foreignobject') !== false
            ) {
                $element->removeAttributeNode($attribute);

                continue;
            }

            if (preg_match('/url\s*\(/i', $value) === 1) {
                if (preg_match('/^url\(\s*#[A-Za-z0-9_.:-]+\s*\)$/i', $value) !== 1) {
                    $element->removeAttributeNode($attribute);
                }
            }
        }
    }

    private function hasDrawable(DOMNode $node, int &$elements): bool
    {
        if ($node instanceof DOMElement) {
            // Содержимое defs/marker/clipPath не рисуется само по себе; для
            // видимости нужна фигура вне этих контейнеров.
            if (in_array($node->localName, ['defs', 'marker', 'clipPath'], true)) {
                return false;
            }

            if (in_array($node->localName, ['path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon', 'text'], true)) {
                $elements++;

                return true;
            }
        }

        foreach ($node->childNodes as $child) {
            if (! $child instanceof DOMElement) {
                continue;
            }

            $elements++;

            if ($elements > self::MAX_ELEMENTS) {
                return false;
            }

            if ($this->hasDrawable($child, $elements)) {
                return true;
            }
        }

        return false;
    }
}
