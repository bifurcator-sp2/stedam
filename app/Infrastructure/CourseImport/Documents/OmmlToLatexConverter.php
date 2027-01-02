<?php

declare(strict_types=1);

namespace App\Infrastructure\CourseImport\Documents;

use DOMElement;

/**
 * Конвертер Office Math (OMML) в LaTeX.
 *
 * Поддерживает типовые конструкции школьной/вузовской математики:
 * дроби, степени, корни, суммы/интегралы, скобки, матрицы, системы,
 * акценты, функции. Неизвестные узлы разворачиваются в содержимое, чтобы
 * не терять формулу целиком. Формулы без OMML (картинки) распознаёт
 * vision-модель на этапе генерации.
 */
final class OmmlToLatexConverter
{
    private const MATH_NS = 'http://schemas.openxmlformats.org/officeDocument/2006/math';

    /**
     * @var array<string, string>
     */
    private const SYMBOLS = [
        'α' => '\alpha', 'β' => '\beta', 'γ' => '\gamma', 'δ' => '\delta',
        'ε' => '\varepsilon', 'ϵ' => '\epsilon', 'ζ' => '\zeta', 'η' => '\eta',
        'θ' => '\theta', 'ϑ' => '\vartheta', 'ι' => '\iota', 'κ' => '\kappa',
        'λ' => '\lambda', 'μ' => '\mu', 'ν' => '\nu', 'ξ' => '\xi',
        'ο' => 'o', 'π' => '\pi', 'ϖ' => '\varpi', 'ρ' => '\rho',
        'ϱ' => '\varrho', 'σ' => '\sigma', 'ς' => '\varsigma', 'τ' => '\tau',
        'υ' => '\upsilon', 'φ' => '\varphi', 'ϕ' => '\phi', 'χ' => '\chi',
        'ψ' => '\psi', 'ω' => '\omega',
        'Γ' => '\Gamma', 'Δ' => '\Delta', 'Θ' => '\Theta', 'Λ' => '\Lambda',
        'Ξ' => '\Xi', 'Π' => '\Pi', 'Σ' => '\Sigma', 'Υ' => '\Upsilon',
        'Φ' => '\Phi', 'Ψ' => '\Psi', 'Ω' => '\Omega',
        '≤' => '\le', '≥' => '\ge', '≠' => '\ne', '≈' => '\approx',
        '≡' => '\equiv', '±' => '\pm', '∓' => '\mp', '×' => '\times',
        '÷' => '\div', '·' => '\cdot', '⋅' => '\cdot', '∞' => '\infty',
        '→' => '\to', '⇒' => '\Rightarrow', '⇔' => '\Leftrightarrow',
        '←' => '\leftarrow', '∈' => '\in', '∉' => '\notin', '∋' => '\ni',
        '⊂' => '\subset', '⊆' => '\subseteq', '⊃' => '\supset',
        '⊇' => '\supseteq', '∪' => '\cup', '∩' => '\cap', '∅' => '\emptyset',
        '∃' => '\exists', '∀' => '\forall', '∂' => '\partial', '∇' => '\nabla',
        '∑' => '\sum', '∏' => '\prod', '∫' => '\int', '∬' => '\iint',
        '∭' => '\iiint', '∮' => '\oint', '⋃' => '\bigcup', '⋂' => '\bigcap',
        '…' => '\ldots', '⋯' => '\cdots', '⟨' => '\langle', '⟩' => '\rangle',
        '°' => '^{\circ}', '′' => "'", '″' => "''",
    ];

    public function convert(DOMElement $element): string
    {
        return trim($this->renderElement($element));
    }

    private function renderElement(DOMElement $element): string
    {
        if ($element->namespaceURI !== self::MATH_NS) {
            return '';
        }

        $name = $element->localName;

        if (str_ends_with($name, 'Pr')) {
            return '';
        }

        return match ($name) {
            'oMath', 'oMathPara' => $this->renderChildren($element),
            'r' => $this->renderRun($element),
            't' => $this->escapeMathText($element->textContent),
            'f' => $this->fraction($element),
            'sSup' => $this->script($element, null, 'sup'),
            'sSub' => $this->script($element, 'sub', null),
            'sSubSup' => $this->script($element, 'sub', 'sup'),
            'sPre' => $this->preScript($element),
            'rad' => $this->radical($element),
            'nary' => $this->nary($element),
            'd' => $this->delimiter($element),
            'func' => $this->functionApplication($element),
            'limLow' => $this->limit($element, 'sub'),
            'limUpp' => $this->limit($element, 'sup'),
            'm' => $this->matrix($element),
            'eqArr' => $this->equationArray($element),
            'acc' => $this->accent($element),
            'bar' => $this->bar($element),
            'groupChr' => $this->groupChar($element),
            'box', 'borderBox' => $this->box($element),
            'phant' => '',
            default => $this->renderChildren($element),
        };
    }

    private function renderChildren(DOMElement $element): string
    {
        $out = '';

        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $out .= $this->renderElement($child);
            }
        }

        return $out;
    }

    private function renderRun(DOMElement $run): string
    {
        $properties = $this->child($run, 'rPr');

        if ($properties !== null && $this->child($properties, 'nor') !== null) {
            return '\text{'.$this->escapeTextCommand($run->textContent).'}';
        }

        return $this->renderChildren($run);
    }

    private function fraction(DOMElement $fraction): string
    {
        $numerator = $this->child($fraction, 'num');
        $denominator = $this->child($fraction, 'den');

        return '\frac{'.($numerator ? $this->renderChildren($numerator) : '').'}'
            .'{'.($denominator ? $this->renderChildren($denominator) : '').'}';
    }

    private function script(DOMElement $element, ?string $sub, ?string $sup): string
    {
        $base = $this->child($element, 'e');
        $subElement = $sub !== null ? $this->child($element, $sub) : null;
        $supElement = $sup !== null ? $this->child($element, $sup) : null;

        $result = '{'.($base ? $this->renderChildren($base) : '').'}';

        if ($subElement !== null) {
            $result .= '_{'.$this->renderChildren($subElement).'}';
        }

        if ($supElement !== null) {
            $result .= '^{'.$this->renderChildren($supElement).'}';
        }

        return $result;
    }

    private function preScript(DOMElement $element): string
    {
        $sub = $this->child($element, 'sub');
        $sup = $this->child($element, 'sup');
        $base = $this->child($element, 'e');

        $result = '{}';

        if ($sub !== null) {
            $result .= '_{'.$this->renderChildren($sub).'}';
        }

        if ($sup !== null) {
            $result .= '^{'.$this->renderChildren($sup).'}';
        }

        return $result.'{'.($base ? $this->renderChildren($base) : '').'}';
    }

    private function radical(DOMElement $element): string
    {
        $degree = $this->child($element, 'deg');
        $content = $this->child($element, 'e');

        $degreeLatex = $degree ? $this->renderChildren($degree) : '';

        if ($degreeLatex === '') {
            return '\sqrt{'.($content ? $this->renderChildren($content) : '').'}';
        }

        return '\sqrt['.$degreeLatex.']{'.($content ? $this->renderChildren($content) : '').'}';
    }

    private function nary(DOMElement $element): string
    {
        $properties = $this->child($element, 'naryPr');
        $character = $properties ? $this->property($properties, 'chr') : null;
        $operator = $this->naryOperator($character);

        $sub = $this->child($element, 'sub');
        $sup = $this->child($element, 'sup');
        $content = $this->child($element, 'e');

        $result = $operator;

        if ($sub !== null) {
            $result .= '_{'.$this->renderChildren($sub).'}';
        }

        if ($sup !== null) {
            $result .= '^{'.$this->renderChildren($sup).'}';
        }

        return $result.' '.($content ? $this->renderChildren($content) : '');
    }

    private function delimiter(DOMElement $element): string
    {
        $properties = $this->child($element, 'dPr');
        $begin = $properties ? $this->property($properties, 'begChr') : null;
        $end = $properties ? $this->property($properties, 'endChr') : null;

        $begin = $this->delimiterCharacter($begin ?? '(', true);
        $end = $this->delimiterCharacter($end ?? ')', false);

        $parts = [];

        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement && $child->namespaceURI === self::MATH_NS && $child->localName === 'e') {
                $parts[] = $this->renderChildren($child);
            }
        }

        return '\left'.$begin.implode(', ', $parts).'\right'.$end;
    }

    private function functionApplication(DOMElement $element): string
    {
        $name = $this->child($element, 'fName');
        $argument = $this->child($element, 'e');

        $nameLatex = $name ? $this->renderChildren($name) : '';

        if (preg_match('/^[A-Za-zА-Яа-я]+$/u', $nameLatex) === 1) {
            $nameLatex = '\operatorname{'.$nameLatex.'}';
        }

        return $nameLatex.'\left('.($argument ? $this->renderChildren($argument) : '').'\right)';
    }

    private function limit(DOMElement $element, string $part): string
    {
        $base = $this->child($element, 'e');
        $limit = $this->child($element, $part);
        $marker = $part === 'sub' ? '_' : '^';

        return '{'.($base ? $this->renderChildren($base) : '').'}'
            .$marker.'{'.($limit ? $this->renderChildren($limit) : '').'}';
    }

    private function matrix(DOMElement $element): string
    {
        $rows = [];

        foreach ($element->childNodes as $row) {
            if (! $row instanceof DOMElement || $row->namespaceURI !== self::MATH_NS || $row->localName !== 'mr') {
                continue;
            }

            $cells = [];

            foreach ($row->childNodes as $cell) {
                if (! $cell instanceof DOMElement || $cell->namespaceURI !== self::MATH_NS || $cell->localName !== 'e') {
                    continue;
                }

                $cells[] = $this->renderChildren($cell);
            }

            $rows[] = implode(' & ', $cells);
        }

        return '\begin{matrix}'.implode(' \\\\ ', $rows).'\end{matrix}';
    }

    private function equationArray(DOMElement $element): string
    {
        $rows = [];

        foreach ($element->childNodes as $row) {
            if ($row instanceof DOMElement && $row->namespaceURI === self::MATH_NS && $row->localName === 'e') {
                $rows[] = $this->renderChildren($row);
            }
        }

        return '\begin{aligned}'.implode(' \\\\ ', $rows).'\end{aligned}';
    }

    private function accent(DOMElement $element): string
    {
        $properties = $this->child($element, 'accPr');
        $character = $properties ? $this->property($properties, 'chr') : null;
        $content = $this->child($element, 'e');

        $command = match ($character) {
            '¯', '‾', '-' => '\bar',
            '~' => '\tilde',
            '→' => '\vec',
            '˙', '⋅' => '\dot',
            '¨' => '\ddot',
            default => '\hat',
        };

        return $command.'{'.($content ? $this->renderChildren($content) : '').'}';
    }

    private function bar(DOMElement $element): string
    {
        $properties = $this->child($element, 'barPr');
        $position = $properties ? $this->property($properties, 'pos') : null;
        $content = $this->child($element, 'e');

        $command = $position === 'bot' ? '\underline' : '\overline';

        return $command.'{'.($content ? $this->renderChildren($content) : '').'}';
    }

    private function groupChar(DOMElement $element): string
    {
        $properties = $this->child($element, 'groupChrPr');
        $position = $properties ? $this->property($properties, 'pos') : null;
        $character = $properties ? $this->property($properties, 'chr') : null;
        $content = $this->child($element, 'e');

        $under = $position === 'bot' || $character === '⏟' || $character === '︸';

        $command = $under ? '\underbrace' : '\overbrace';

        return $command.'{'.($content ? $this->renderChildren($content) : '').'}';
    }

    private function box(DOMElement $element): string
    {
        $content = $this->child($element, 'e');

        return '\boxed{'.($content ? $this->renderChildren($content) : '').'}';
    }

    private function child(DOMElement $element, string $localName): ?DOMElement
    {
        foreach ($element->childNodes as $child) {
            if (
                $child instanceof DOMElement
                && $child->namespaceURI === self::MATH_NS
                && $child->localName === $localName
            ) {
                return $child;
            }
        }

        return null;
    }

    private function attribute(DOMElement $element, string $name): ?string
    {
        $value = $element->getAttributeNS(self::MATH_NS, $name);

        if ($value === '') {
            $value = $element->getAttribute('m:'.$name);
        }

        return $value !== '' ? $value : null;
    }

    /**
     * Свойство OMML задано дочерним элементом с m:val
     * (например m:chr, m:pos, m:begChr), а не атрибутом родителя.
     */
    private function property(DOMElement $properties, string $name): ?string
    {
        $property = $this->child($properties, $name);

        if ($property !== null) {
            return $this->attribute($property, 'val');
        }

        return $this->attribute($properties, $name);
    }

    private function naryOperator(?string $character): string
    {
        $character ??= '∫';

        return self::SYMBOLS[$character] ?? ('\mathop{'.$this->escapeMathText($character).'}');
    }

    private function delimiterCharacter(string $character, bool $opening): string
    {
        return match ($character) {
            '(' => '(',
            ')' => ')',
            '[' => '[',
            ']' => ']',
            '{' => '\{',
            '}' => '\}',
            '|' => '|',
            '‖' => '\|',
            '⟨', '<' => '\langle',
            '⟩', '>' => '\rangle',
            '' => '.',
            default => $opening ? '.' : '.',
        };
    }

    private function escapeMathText(string $text): string
    {
        if ($text === '') {
            return '';
        }

        $text = strtr($text, [
            '\\' => '\backslash ',
            '{' => '\{',
            '}' => '\}',
            '%' => '\%',
            '$' => '\$',
            '&' => '\&',
            '_' => '\_',
            '#' => '\#',
            '^' => '\^{}',
            '~' => '\~{}',
        ]);

        return strtr($text, self::SYMBOLS);
    }

    private function escapeTextCommand(string $text): string
    {
        return strtr($text, [
            '\\' => '\textbackslash{}',
            '{' => '\{',
            '}' => '\}',
            '%' => '\%',
            '$' => '\$',
            '&' => '\&',
            '#' => '\#',
            '_' => '\_',
            '^' => '\^{}',
            '~' => '\~{}',
        ]);
    }
}
