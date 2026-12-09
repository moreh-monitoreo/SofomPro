<?php

namespace App\Services\Documents;

use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;
use ZipArchive;

/**
 * Convierte un Word (.docx) a HTML para imprimirlo en PDF con dompdf, sin programas externos.
 * Cubre lo que usan los contratos y anexos: párrafos con alineación, sangrías y espaciado; negritas, cursivas,
 * subrayado, tamaños y colores; listas numeradas y viñetas; tablas con celdas combinadas y bordes; imágenes;
 * saltos de página; y el encabezado (con el RECA) y el pie que se repiten en cada hoja.
 */
class DocxHtml
{
    private const W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    private const R = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const A = 'http://schemas.openxmlformats.org/drawingml/2006/main';
    private const WP = 'http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing';

    private ZipArchive $zip;

    /** @var array<string, array{p: array, r: array}> estilos de párrafo por id */
    private array $styles = [];

    private array $defaults = ['size' => 11.0];

    /** @var array<string, array<int, array{fmt: string, text: string, start: int, indent: float}>> */
    private array $numbering = [];

    /** @var array<string, int[]> contadores de listas por numId */
    private array $counters = [];

    public function render(string $docxPath): string
    {
        $this->zip = new ZipArchive;
        if ($this->zip->open($docxPath) !== true) {
            throw new RuntimeException('No se pudo abrir el documento de Word.');
        }

        try {
            $this->loadStyles();
            $this->loadNumbering();

            $document = $this->xml('word/document.xml');
            $xp = $this->xpath($document);
            $body = $xp->query('//w:body')->item(0);
            $rels = $this->relationships('word/_rels/document.xml.rels');

            [$page, $margins] = $this->pageSetup($xp);
            $header = $this->partHtml($xp, 'headerReference', $rels);
            $footer = $this->partHtml($xp, 'footerReference', $rels);

            $content = '';
            foreach ($body->childNodes as $node) {
                if ($node instanceof DOMElement) {
                    $content .= $this->block($node, $xp, $rels);
                }
            }

            return $this->wrap($content, $header, $footer, $page, $margins);
        } finally {
            $this->zip->close();
        }
    }

    // ---- Estructura del documento -------------------------------------------------------------

    private function block(DOMElement $node, DOMXPath $xp, array $rels): string
    {
        return match ($node->localName) {
            'p' => $this->paragraph($node, $xp, $rels),
            'tbl' => $this->table($node, $xp, $rels),
            'sdt' => implode('', array_map(fn ($n) => $n instanceof DOMElement ? $this->block($n, $xp, $rels) : '', iterator_to_array($xp->query('w:sdtContent/*', $node)))),
            default => '',
        };
    }

    private function paragraph(DOMElement $p, DOMXPath $xp, array $rels): string
    {
        $pPr = $xp->query('w:pPr', $p)->item(0);
        $styleId = $pPr ? $this->attr($xp->query('w:pStyle', $pPr)->item(0)) : null;
        $style = $this->styles[$styleId ?? 'Normal'] ?? $this->styles['Normal'] ?? ['p' => [], 'r' => []];
        $props = array_merge($style['p'], $pPr ? $this->paragraphProps($pPr, $xp) : []);
        $runBase = $style['r'];

        $css = [];
        if (! empty($props['align'])) {
            $css[] = 'text-align:'.$props['align'];
        }
        $css[] = 'margin:'.($props['before'] ?? 0).'pt 0 '.($props['after'] ?? 4).'pt '.($props['left'] ?? 0).'pt';
        if (isset($props['firstLine'])) {
            $css[] = 'text-indent:'.$props['firstLine'].'pt';
        }
        if (! empty($props['lineHeight'])) {
            $css[] = 'line-height:'.$props['lineHeight'];
        }

        $prefix = '';
        $numPr = $pPr ? $xp->query('w:numPr', $pPr)->item(0) : null;
        if ($numPr) {
            $numId = $this->attr($xp->query('w:numId', $numPr)->item(0));
            $level = (int) $this->attr($xp->query('w:ilvl', $numPr)->item(0));
            [$prefix, $indent] = $this->listMarker($numId, $level);
            if ($indent && ! isset($props['left'])) {
                $css[1] = 'margin:'.($props['before'] ?? 0).'pt 0 '.($props['after'] ?? 4).'pt '.$indent.'pt';
            }
        }

        $html = '';
        $pageBreak = false;
        foreach ($p->childNodes as $child) {
            if (! $child instanceof DOMElement) {
                continue;
            }
            if ($child->localName === 'r') {
                [$text, $break] = $this->run($child, $xp, $rels, $runBase);
                $html .= $text;
                $pageBreak = $pageBreak || $break;
            } elseif (in_array($child->localName, ['hyperlink', 'smartTag', 'ins', 'fldSimple'], true)) {
                foreach ($xp->query('.//w:r', $child) as $r) {
                    $html .= $this->run($r, $xp, $rels, $runBase)[0];
                }
            }
        }

        if ($prefix !== '') {
            $html = '<span class="marker">'.e($prefix).'</span>'.$html;
        }
        $out = '<p style="'.implode(';', $css).'">'.($html === '' ? '&nbsp;' : $html).'</p>';

        return $pageBreak ? $out.'<div class="page-break"></div>' : $out;
    }

    /** @return array{0: string, 1: bool} el HTML del fragmento y si trae salto de página */
    private function run(DOMElement $r, DOMXPath $xp, array $rels, array $base): array
    {
        $rPr = $xp->query('w:rPr', $r)->item(0);
        $props = array_merge($base, $rPr ? $this->runProps($rPr, $xp) : []);
        $html = '';
        $pageBreak = false;

        foreach ($r->childNodes as $child) {
            if (! $child instanceof DOMElement) {
                continue;
            }
            switch ($child->localName) {
                case 't':
                    $text = $child->textContent;
                    $html .= e(! empty($props['caps']) ? mb_strtoupper($text) : $text);
                    break;
                case 'tab':
                    $html .= '&nbsp;&nbsp;&nbsp;&nbsp;';
                    break;
                case 'br':
                    if ($child->getAttributeNS(self::W, 'type') === 'page') {
                        $pageBreak = true;
                    } else {
                        $html .= '<br>';
                    }
                    break;
                case 'drawing':
                    $html .= $this->image($child, $xp, $rels);
                    break;
                case 'instrText':
                case 'fldChar':
                    break;
            }
        }

        if ($html === '') {
            return ['', $pageBreak];
        }

        $css = [];
        if (! empty($props['bold'])) {
            $css[] = 'font-weight:bold';
        }
        if (! empty($props['italic'])) {
            $css[] = 'font-style:italic';
        }
        $decorations = array_filter([! empty($props['underline']) ? 'underline' : null, ! empty($props['strike']) ? 'line-through' : null]);
        if ($decorations) {
            $css[] = 'text-decoration:'.implode(' ', $decorations);
        }
        if (! empty($props['size'])) {
            $css[] = 'font-size:'.$props['size'].'pt';
        }
        if (! empty($props['color']) && $props['color'] !== 'auto') {
            $css[] = 'color:#'.$props['color'];
        }
        if (! empty($props['highlight'])) {
            $css[] = 'background:'.$props['highlight'];
        }
        if (! empty($props['vertAlign'])) {
            $css[] = 'vertical-align:'.($props['vertAlign'] === 'superscript' ? 'super' : 'sub').';font-size:70%';
        }

        return [$css ? '<span style="'.implode(';', $css).'">'.$html.'</span>' : $html, $pageBreak];
    }

    private function table(DOMElement $tbl, DOMXPath $xp, array $rels): string
    {
        $grid = [];
        foreach ($xp->query('w:tblGrid/w:gridCol', $tbl) as $col) {
            $grid[] = (int) $col->getAttributeNS(self::W, 'w');
        }
        $total = array_sum($grid) ?: 1;
        $bordered = $xp->query('w:tblPr/w:tblBorders/*', $tbl)->length > 0
            && $xp->query('w:tblPr/w:tblBorders/*[@w:val="nil" or @w:val="none"]', $tbl)->length < 4;

        $rows = [];
        foreach ($xp->query('w:tr', $tbl) as $tr) {
            $cells = [];
            foreach ($xp->query('w:tc', $tr) as $tc) {
                $tcPr = $xp->query('w:tcPr', $tc)->item(0);
                $span = (int) ($this->attr($tcPr ? $xp->query('w:gridSpan', $tcPr)->item(0) : null) ?: 1);
                $vMerge = $tcPr ? $xp->query('w:vMerge', $tcPr)->item(0) : null;
                $shading = $tcPr ? $xp->query('w:shd', $tcPr)->item(0) : null;
                $fill = $shading?->getAttributeNS(self::W, 'fill');
                $content = '';
                foreach ($tc->childNodes as $child) {
                    if ($child instanceof DOMElement && $child->localName !== 'tcPr') {
                        $content .= $this->block($child, $xp, $rels);
                    }
                }
                $cells[] = [
                    'span' => $span,
                    'merge' => $vMerge ? ($vMerge->getAttributeNS(self::W, 'val') === 'restart' ? 'restart' : 'continue') : null,
                    'fill' => $fill && $fill !== 'auto' ? $fill : null,
                    'html' => $content,
                    'rowspan' => 1,
                ];
            }
            $rows[] = $cells;
        }

        // Celdas combinadas verticalmente: la primera abarca las filas, las demás no se dibujan
        foreach ($rows as $r => $cells) {
            $col = 0;
            foreach ($cells as $c => $cell) {
                if ($cell['merge'] === 'restart') {
                    for ($below = $r + 1; isset($rows[$below]); $below++) {
                        $match = $this->cellAt($rows[$below], $col);
                        if ($match === null || $rows[$below][$match]['merge'] !== 'continue') {
                            break;
                        }
                        $rows[$r][$c]['rowspan']++;
                    }
                }
                $col += $cell['span'];
            }
        }

        $html = '<table class="'.($bordered ? 'bordered' : 'plain').'">';
        foreach ($rows as $cells) {
            $html .= '<tr>';
            $col = 0;
            foreach ($cells as $cell) {
                $width = array_sum(array_slice($grid, $col, $cell['span']));
                $col += $cell['span'];
                if ($cell['merge'] === 'continue') {
                    continue;
                }
                $attrs = $cell['span'] > 1 ? ' colspan="'.$cell['span'].'"' : '';
                $attrs .= $cell['rowspan'] > 1 ? ' rowspan="'.$cell['rowspan'].'"' : '';
                $style = 'width:'.round($width / $total * 100, 2).'%'.($cell['fill'] ? ';background:#'.$cell['fill'] : '');
                $html .= '<td'.$attrs.' style="'.$style.'">'.($cell['html'] ?: '&nbsp;').'</td>';
            }
            $html .= '</tr>';
        }

        return $html.'</table>';
    }

    private function cellAt(array $cells, int $column): ?int
    {
        $col = 0;
        foreach ($cells as $i => $cell) {
            if ($col === $column) {
                return $i;
            }
            $col += $cell['span'];
        }

        return null;
    }

    private function image(DOMElement $drawing, DOMXPath $xp, array $rels): string
    {
        $blip = $xp->query('.//a:blip', $drawing)->item(0);
        $id = $blip?->getAttributeNS(self::R, 'embed');
        if (! $id || ! isset($rels[$id])) {
            return '';
        }
        $data = $this->zip->getFromName('word/'.ltrim(str_replace('../', '', $rels[$id]), '/'));
        if ($data === false) {
            return '';
        }
        $extent = $xp->query('.//wp:extent', $drawing)->item(0);
        $width = $extent ? round((int) $extent->getAttribute('cx') / 12700, 1) : null;
        $height = $extent ? round((int) $extent->getAttribute('cy') / 12700, 1) : null;
        $mime = str_ends_with(strtolower($rels[$id]), '.png') ? 'image/png' : 'image/jpeg';

        return '<img src="data:'.$mime.';base64,'.base64_encode($data).'"'.($width ? ' style="width:'.$width.'pt;height:'.$height.'pt"' : '').'>';
    }

    // ---- Encabezado, pie y página --------------------------------------------------------------

    private function partHtml(DOMXPath $xp, string $reference, array $rels): string
    {
        $refs = $xp->query('//w:sectPr/w:'.$reference);
        $chosen = null;
        foreach ($refs as $ref) {
            if (in_array($ref->getAttributeNS(self::W, 'type'), ['default', ''], true)) {
                $chosen = $ref;
            }
        }
        $chosen ??= $refs->item(0);
        $id = $chosen?->getAttributeNS(self::R, 'id');
        if (! $id || ! isset($rels[$id])) {
            return '';
        }

        $path = 'word/'.$rels[$id];
        $part = $this->xml($path);
        $partXp = $this->xpath($part);
        $partRels = $this->relationships('word/_rels/'.basename($path).'.rels');
        $html = '';
        foreach ($part->documentElement->childNodes as $node) {
            if ($node instanceof DOMElement) {
                $html .= $this->block($node, $partXp, $partRels);
            }
        }

        return $html;
    }

    /** @return array{0: array{0: float, 1: float}, 1: array{top: float, right: float, bottom: float, left: float, header: float, footer: float}} en puntos */
    private function pageSetup(DOMXPath $xp): array
    {
        $size = $xp->query('//w:body/w:sectPr/w:pgSz')->item(0);
        $mar = $xp->query('//w:body/w:sectPr/w:pgMar')->item(0);
        $tw = fn (?DOMElement $el, string $attr, float $default) => $el && $el->getAttributeNS(self::W, $attr) !== '' ? (int) $el->getAttributeNS(self::W, $attr) / 20 : $default;

        return [
            [$tw($size, 'w', 612), $tw($size, 'h', 792)],
            [
                'top' => $tw($mar, 'top', 72), 'right' => $tw($mar, 'right', 72), 'bottom' => $tw($mar, 'bottom', 72),
                'left' => $tw($mar, 'left', 72), 'header' => $tw($mar, 'header', 36), 'footer' => $tw($mar, 'footer', 36),
            ],
        ];
    }

    /** Alto aproximado del encabezado o pie: la imagen más alta o los renglones de texto, lo que sea mayor. */
    private function estimateHeight(string $html): float
    {
        if ($html === '') {
            return 0;
        }
        preg_match_all('/height:([\d.]+)pt/', $html, $images);
        $tallest = $images[1] ? max(array_map('floatval', $images[1])) : 0;
        $lines = substr_count($html, '<p ') + substr_count($html, '<br>');

        return min(max($tallest, $lines * 11), 160);
    }

    private function wrap(string $content, string $header, string $footer, array $page, array $m): string
    {
        [$w, $h] = $page;
        $size = $this->defaults['size'];
        // Como Word: si el encabezado o el pie no caben en el margen, el margen crece para que no tapen el texto
        $m['top'] = max($m['top'], $m['header'] + $this->estimateHeight($header) + 6);
        $m['bottom'] = max($m['bottom'], $m['footer'] + $this->estimateHeight($footer) + 6);

        return '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><style>'
            ."@page { size: {$w}pt {$h}pt; margin: {$m['top']}pt {$m['right']}pt {$m['bottom']}pt {$m['left']}pt; }"
            ."body { font-family: Helvetica, Arial, sans-serif; font-size: {$size}pt; line-height: 1.25; color: #000; }"
            .'p { orphans: 2; widows: 2; } .marker { display: inline-block; min-width: 18pt; }'
            .'table { width: 100%; border-collapse: collapse; margin: 2pt 0 6pt; page-break-inside: auto; } tr { page-break-inside: avoid; }'
            .'td { vertical-align: top; padding: 2pt 4pt; } table.bordered td { border: 0.6pt solid #000; } td p { margin: 0 !important; }'
            .'.page-break { page-break-after: always; }'
            ."#header { position: fixed; top: -".($m['top'] - $m['header'])."pt; left: 0; right: 0; }"
            ."#footer { position: fixed; bottom: -".($m['bottom'] - $m['footer'])."pt; left: 0; right: 0; font-size: 8pt; }"
            .'img { max-width: 100%; }'
            .'</style></head><body>'
            .($header !== '' ? '<div id="header">'.$header.'</div>' : '')
            .($footer !== '' ? '<div id="footer">'.$footer.'</div>' : '')
            .'<main>'.$content.'</main></body></html>';
    }

    // ---- Estilos y numeración ------------------------------------------------------------------

    private function loadStyles(): void
    {
        if ($this->zip->locateName('word/styles.xml') === false) {
            return;
        }
        $styles = $this->xml('word/styles.xml');
        $xp = $this->xpath($styles);

        $defaultRun = $xp->query('//w:docDefaults/w:rPrDefault/w:rPr')->item(0);
        if ($defaultRun) {
            $this->defaults = array_merge($this->defaults, array_filter($this->runProps($defaultRun, $xp)));
        }
        $defaultParagraph = $xp->query('//w:docDefaults/w:pPrDefault/w:pPr')->item(0);
        $base = $defaultParagraph ? $this->paragraphProps($defaultParagraph, $xp) : [];

        $raw = [];
        foreach ($xp->query('//w:style') as $style) {
            $id = $style->getAttributeNS(self::W, 'styleId');
            $pPr = $xp->query('w:pPr', $style)->item(0);
            $rPr = $xp->query('w:rPr', $style)->item(0);
            $raw[$id] = [
                'basedOn' => $this->attr($xp->query('w:basedOn', $style)->item(0)),
                'p' => $pPr ? $this->paragraphProps($pPr, $xp) : [],
                'r' => $rPr ? $this->runProps($rPr, $xp) : [],
            ];
        }

        $resolve = function (string $id, int $depth = 0) use (&$resolve, $raw, $base): array {
            $own = $raw[$id] ?? ['basedOn' => null, 'p' => [], 'r' => []];
            $parent = $own['basedOn'] && $depth < 10 ? $resolve($own['basedOn'], $depth + 1) : ['p' => $base, 'r' => []];

            return ['p' => array_merge($parent['p'], $own['p']), 'r' => array_merge($parent['r'], $own['r'])];
        };
        foreach (array_keys($raw) as $id) {
            $this->styles[$id] = $resolve($id);
        }
    }

    private function loadNumbering(): void
    {
        if ($this->zip->locateName('word/numbering.xml') === false) {
            return;
        }
        $doc = $this->xml('word/numbering.xml');
        $xp = $this->xpath($doc);

        $abstract = [];
        foreach ($xp->query('//w:abstractNum') as $node) {
            $levels = [];
            foreach ($xp->query('w:lvl', $node) as $lvl) {
                $ind = $xp->query('w:pPr/w:ind', $lvl)->item(0);
                $levels[(int) $lvl->getAttributeNS(self::W, 'ilvl')] = [
                    'fmt' => $this->attr($xp->query('w:numFmt', $lvl)->item(0)) ?? 'decimal',
                    'text' => $this->attr($xp->query('w:lvlText', $lvl)->item(0)) ?? '%1.',
                    'start' => (int) ($this->attr($xp->query('w:start', $lvl)->item(0)) ?? 1),
                    'indent' => $ind ? ((int) ($ind->getAttributeNS(self::W, 'left') ?: $ind->getAttributeNS(self::W, 'start'))) / 20 : 0,
                ];
            }
            $abstract[$node->getAttributeNS(self::W, 'abstractNumId')] = $levels;
        }
        foreach ($xp->query('//w:num') as $num) {
            $this->numbering[$num->getAttributeNS(self::W, 'numId')] = $abstract[$this->attr($xp->query('w:abstractNumId', $num)->item(0))] ?? [];
        }
    }

    /** @return array{0: string, 1: float} el marcador (1., a), •) y la sangría de la lista */
    private function listMarker(?string $numId, int $level): array
    {
        $levels = $this->numbering[$numId] ?? null;
        if (! $levels || ! isset($levels[$level])) {
            return ['', 0];
        }
        $def = $levels[$level];
        $counts = $this->counters[$numId] ?? [];
        $counts[$level] = ($counts[$level] ?? $def['start'] - 1) + 1;
        foreach (array_keys($counts) as $deeper) {
            if ($deeper > $level) {
                unset($counts[$deeper]);
            }
        }
        $this->counters[$numId] = $counts;

        if ($def['fmt'] === 'bullet') {
            return ['•', $def['indent']];
        }
        if ($def['fmt'] === 'none') {
            return ['', $def['indent']];
        }

        $marker = preg_replace_callback('/%(\d)/', function ($m) use ($levels, $counts) {
            $lvl = (int) $m[1] - 1;

            return $this->formatNumber($counts[$lvl] ?? ($levels[$lvl]['start'] ?? 1), $levels[$lvl]['fmt'] ?? 'decimal');
        }, $def['text']);

        return [$marker, $def['indent']];
    }

    private function formatNumber(int $n, string $fmt): string
    {
        return match ($fmt) {
            'lowerLetter' => $this->letters($n),
            'upperLetter' => strtoupper($this->letters($n)),
            'lowerRoman' => strtolower($this->roman($n)),
            'upperRoman' => $this->roman($n),
            default => (string) $n,
        };
    }

    private function letters(int $n): string
    {
        $s = '';
        while ($n > 0) {
            $n--;
            $s = chr(97 + $n % 26).$s;
            $n = intdiv($n, 26);
        }

        return $s;
    }

    private function roman(int $n): string
    {
        $map = ['M' => 1000, 'CM' => 900, 'D' => 500, 'CD' => 400, 'C' => 100, 'XC' => 90, 'L' => 50, 'XL' => 40, 'X' => 10, 'IX' => 9, 'V' => 5, 'IV' => 4, 'I' => 1];
        $out = '';
        foreach ($map as $numeral => $value) {
            while ($n >= $value) {
                $out .= $numeral;
                $n -= $value;
            }
        }

        return $out;
    }

    // ---- Propiedades ---------------------------------------------------------------------------

    private function paragraphProps(DOMElement $pPr, DOMXPath $xp): array
    {
        $props = [];
        $jc = $this->attr($xp->query('w:jc', $pPr)->item(0));
        if ($jc) {
            $props['align'] = match ($jc) {
                'both', 'distribute' => 'justify',
                'center' => 'center',
                'right', 'end' => 'right',
                default => 'left',
            };
        }
        $spacing = $xp->query('w:spacing', $pPr)->item(0);
        if ($spacing) {
            if ($spacing->hasAttributeNS(self::W, 'before')) {
                $props['before'] = (int) $spacing->getAttributeNS(self::W, 'before') / 20;
            }
            if ($spacing->hasAttributeNS(self::W, 'after')) {
                $props['after'] = (int) $spacing->getAttributeNS(self::W, 'after') / 20;
            }
            $line = (int) $spacing->getAttributeNS(self::W, 'line');
            if ($line && in_array($spacing->getAttributeNS(self::W, 'lineRule'), ['', 'auto'], true)) {
                $props['lineHeight'] = round($line / 240 * 1.15, 2);
            }
        }
        $ind = $xp->query('w:ind', $pPr)->item(0);
        if ($ind) {
            $left = $ind->getAttributeNS(self::W, 'left') ?: $ind->getAttributeNS(self::W, 'start');
            if ($left !== '') {
                $props['left'] = (int) $left / 20;
            }
            if ($ind->getAttributeNS(self::W, 'firstLine') !== '') {
                $props['firstLine'] = (int) $ind->getAttributeNS(self::W, 'firstLine') / 20;
            } elseif ($ind->getAttributeNS(self::W, 'hanging') !== '') {
                $props['firstLine'] = -(int) $ind->getAttributeNS(self::W, 'hanging') / 20;
            }
        }

        return $props;
    }

    private function runProps(DOMElement $rPr, DOMXPath $xp): array
    {
        $on = function (string $tag) use ($rPr, $xp): ?bool {
            $el = $xp->query('w:'.$tag, $rPr)->item(0);
            if (! $el) {
                return null;
            }
            $val = $el->getAttributeNS(self::W, 'val');

            return ! in_array($val, ['0', 'false', 'none'], true);
        };

        $props = [];
        foreach (['bold' => 'b', 'italic' => 'i', 'strike' => 'strike', 'caps' => 'caps'] as $key => $tag) {
            if (($value = $on($tag)) !== null) {
                $props[$key] = $value;
            }
        }
        if (($value = $on('u')) !== null) {
            $props['underline'] = $value;
        }
        $size = $this->attr($xp->query('w:sz', $rPr)->item(0));
        if ($size) {
            $props['size'] = (int) $size / 2;
        }
        $color = $this->attr($xp->query('w:color', $rPr)->item(0));
        if ($color) {
            $props['color'] = $color;
        }
        $highlight = $this->attr($xp->query('w:highlight', $rPr)->item(0));
        if ($highlight && $highlight !== 'none') {
            $props['highlight'] = $highlight;
        }
        $vert = $this->attr($xp->query('w:vertAlign', $rPr)->item(0));
        if (in_array($vert, ['superscript', 'subscript'], true)) {
            $props['vertAlign'] = $vert;
        }

        return $props;
    }

    // ---- Utilidades ----------------------------------------------------------------------------

    private function xml(string $name): DOMDocument
    {
        $content = $this->zip->getFromName($name);
        if ($content === false) {
            throw new RuntimeException("El documento no tiene {$name}.");
        }
        $dom = new DOMDocument;
        $dom->loadXML($content, LIBXML_NONET | LIBXML_COMPACT);

        return $dom;
    }

    private function xpath(DOMDocument $dom): DOMXPath
    {
        $xp = new DOMXPath($dom);
        $xp->registerNamespace('w', self::W);
        $xp->registerNamespace('r', self::R);
        $xp->registerNamespace('a', self::A);
        $xp->registerNamespace('wp', self::WP);

        return $xp;
    }

    /** @return array<string, string> id de relación → ruta dentro de word/ */
    private function relationships(string $name): array
    {
        $content = $this->zip->getFromName($name);
        if ($content === false) {
            return [];
        }
        $dom = new DOMDocument;
        $dom->loadXML($content, LIBXML_NONET);
        $rels = [];
        foreach ($dom->getElementsByTagName('Relationship') as $rel) {
            $rels[$rel->getAttribute('Id')] = $rel->getAttribute('Target');
        }

        return $rels;
    }

    private function attr(?DOMElement $el): ?string
    {
        if (! $el) {
            return null;
        }
        $value = $el->getAttributeNS(self::W, 'val');

        return $value === '' ? null : $value;
    }
}
