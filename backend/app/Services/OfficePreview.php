<?php

namespace App\Services;

use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * Shows Word (.docx) and Excel (.xlsx) files as a plain web page so people can read them in the browser without
 * downloading them. Everything happens on our server (nothing is sent to an outside viewer). The text is escaped and
 * only our own markup is used, so a document cannot run anything in the page.
 */
class OfficePreview
{
    private const W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    private const MAX_ROWS = 1000;

    private const MAX_COLS = 40;

    private const MAX_SHEETS = 10;

    private const MAX_IMAGES_BYTES = 6_000_000;

    public static function supports(string $ext): bool
    {
        return in_array(strtolower($ext), ['docx', 'xlsx'], true);
    }

    /** A whole HTML page for the file at $path (a local copy). */
    public static function page(string $path, string $ext, string $title): string
    {
        $files = self::unzip($path);
        $body = $files === null ? null : (strtolower($ext) === 'docx' ? self::word($files) : self::sheets($files));
        $body ??= '<p class="none">This file could not be read. It may be damaged or password-protected.</p>';

        return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'
            .e($title).'</title><style>'
            .'html{background:#f4f1ee}body{margin:0;padding:16px;font:15px/1.6 "Segoe UI",Helvetica,Arial,sans-serif;color:#1c1a19}'
            .'.paper{max-width:820px;margin:0 auto;background:#fff;border:1px solid #e8e3e0;border-radius:10px;padding:clamp(18px,5vw,48px);box-sizing:border-box;overflow-wrap:anywhere}'
            .'h1,h2,h3{line-height:1.3;margin:1.1em 0 .5em}h1{font-size:1.5em}h2{font-size:1.25em}h3{font-size:1.1em}p{margin:0 0 .7em}'
            .'.c{text-align:center}.r{text-align:right}.j{text-align:justify}img{max-width:100%;height:auto}'
            .'table{border-collapse:collapse;margin:0 0 1em;font-size:13.5px}td,th{border:1px solid #ddd6d1;padding:5px 8px;vertical-align:top}'
            .'.wrap{overflow-x:auto;max-width:100%}.sheet h2{font-size:15px;margin:0 0 8px;color:#86660f}.sheet{margin-bottom:28px}'
            .'.sheet th{background:#f6f2ef;color:#6b6660;font-weight:600;position:sticky;top:0}.sheet td{white-space:nowrap}.n{text-align:right;font-variant-numeric:tabular-nums}'
            .'.none{color:#6b6660;text-align:center;padding:30px 0}.note{color:#6b6660;font-size:12.5px}</style></head><body><div class="paper">'
            .$body.'</div></body></html>';
    }

    // ---- Word -----------------------------------------------------------------------------------------

    private static function word(array $files): ?string
    {
        $xml = $files['word/document.xml'] ?? null;
        if (! $xml) {
            return null;
        }
        $doc = self::dom($xml);
        if (! $doc) {
            return null;
        }
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('w', self::W);
        $rels = self::rels($files['word/_rels/document.xml.rels'] ?? '');
        $budget = self::MAX_IMAGES_BYTES;
        $body = $xp->query('/w:document/w:body')->item(0);
        if (! $body) {
            return null;
        }
        $out = self::blocks($body, $xp, $files, $rels, $budget);

        return trim($out) === '' ? '<p class="none">This document has no text to show.</p>' : $out;
    }

    private static function blocks(DOMElement $parent, DOMXPath $xp, array $files, array $rels, int &$budget): string
    {
        $out = '';
        $list = false;
        foreach ($parent->childNodes as $n) {
            if (! $n instanceof DOMElement || $n->namespaceURI !== self::W) {
                continue;
            }
            if ($n->localName === 'p') {
                $isItem = $xp->query('w:pPr/w:numPr', $n)->length > 0;
                if ($isItem && ! $list) {
                    $out .= '<ul>';
                    $list = true;
                } elseif (! $isItem && $list) {
                    $out .= '</ul>';
                    $list = false;
                }
                $out .= self::paragraph($n, $xp, $files, $rels, $budget, $isItem);
            } elseif ($n->localName === 'tbl') {
                if ($list) {
                    $out .= '</ul>';
                    $list = false;
                }
                $out .= '<div class="wrap"><table>';
                foreach ($xp->query('w:tr', $n) as $tr) {
                    $out .= '<tr>';
                    foreach ($xp->query('w:tc', $tr) as $tc) {
                        $span = (int) ($xp->query('w:tcPr/w:gridSpan', $tc)->item(0)?->getAttributeNS(self::W, 'val') ?: 1);
                        $out .= '<td'.($span > 1 ? ' colspan="'.$span.'"' : '').'>'.self::blocks($tc, $xp, $files, $rels, $budget).'</td>';
                    }
                    $out .= '</tr>';
                }
                $out .= '</table></div>';
            } elseif (in_array($n->localName, ['sdt', 'sdtContent', 'customXml'], true)) {
                $out .= self::blocks($n, $xp, $files, $rels, $budget);
            }
        }

        return $out.($list ? '</ul>' : '');
    }

    private static function paragraph(DOMElement $p, DOMXPath $xp, array $files, array $rels, int &$budget, bool $item): string
    {
        $style = strtolower((string) $xp->query('w:pPr/w:pStyle', $p)->item(0)?->getAttributeNS(self::W, 'val'));
        $align = (string) $xp->query('w:pPr/w:jc', $p)->item(0)?->getAttributeNS(self::W, 'val');
        $html = '';
        foreach ($xp->query('.//w:r', $p) as $r) {
            $text = '';
            foreach ($r->childNodes as $c) {
                if (! $c instanceof DOMElement) {
                    continue;
                }
                if ($c->localName === 't') {
                    $text .= e($c->textContent);
                } elseif ($c->localName === 'tab') {
                    $text .= ' &nbsp; ';
                } elseif ($c->localName === 'br' || $c->localName === 'cr') {
                    $text .= '<br>';
                } elseif ($c->localName === 'drawing' || $c->localName === 'pict') {
                    $text .= self::picture($c, $files, $rels, $budget);
                }
            }
            if ($text === '') {
                continue;
            }
            $on = fn ($tag) => ($el = $xp->query('w:rPr/w:'.$tag, $r)->item(0)) && ! in_array($el->getAttributeNS(self::W, 'val'), ['0', 'false', 'none'], true);
            if ($on('b')) {
                $text = '<b>'.$text.'</b>';
            }
            if ($on('i')) {
                $text = '<i>'.$text.'</i>';
            }
            if ($on('u')) {
                $text = '<u>'.$text.'</u>';
            }
            if ($on('strike')) {
                $text = '<s>'.$text.'</s>';
            }
            $html .= $text;
        }
        $cls = ['center' => ' class="c"', 'right' => ' class="r"', 'end' => ' class="r"', 'both' => ' class="j"'][$align] ?? '';
        if ($item) {
            return '<li'.$cls.'>'.$html.'</li>';
        }
        if (preg_match('/^(title|heading1)$/', $style)) {
            return '<h1'.$cls.'>'.$html.'</h1>';
        }
        if (preg_match('/^(subtitle|heading2)$/', $style)) {
            return '<h2'.$cls.'>'.$html.'</h2>';
        }
        if (preg_match('/^heading[3-6]$/', $style)) {
            return '<h3'.$cls.'>'.$html.'</h3>';
        }

        return '<p'.$cls.'>'.($html === '' ? '&nbsp;' : $html).'</p>';
    }

    private static function picture(DOMElement $el, array $files, array $rels, int &$budget): string
    {
        $out = '';
        foreach ($el->getElementsByTagName('*') as $n) {
            $id = $n->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'embed')
                ?: $n->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');
            if (! $id || ! isset($rels[$id])) {
                continue;
            }
            $path = self::resolve('word/', $rels[$id]);
            $data = $files[$path] ?? null;
            $mime = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp'][strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? null;
            if ($data !== null && $mime && strlen($data) <= $budget) {
                $budget -= strlen($data);
                $out .= '<img alt="" src="data:'.$mime.';base64,'.base64_encode($data).'">';
            }
            break;
        }

        return $out;
    }

    // ---- Excel ----------------------------------------------------------------------------------------

    private static function sheets(array $files): ?string
    {
        $wb = isset($files['xl/workbook.xml']) ? self::dom($files['xl/workbook.xml']) : null;
        if (! $wb) {
            return null;
        }
        $rels = self::rels($files['xl/_rels/workbook.xml.rels'] ?? '');
        $shared = [];
        if (isset($files['xl/sharedStrings.xml']) && ($ss = self::dom($files['xl/sharedStrings.xml']))) {
            foreach ($ss->getElementsByTagName('si') as $si) {
                $t = '';
                foreach ($si->getElementsByTagName('t') as $x) {
                    $t .= $x->textContent;
                }
                $shared[] = $t;
            }
        }
        $out = '';
        $count = 0;
        foreach ($wb->getElementsByTagName('sheet') as $sheet) {
            if (++$count > self::MAX_SHEETS) {
                $out .= '<p class="note">Only the first '.self::MAX_SHEETS.' sheets are shown.</p>';
                break;
            }
            $rid = $sheet->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');
            $path = isset($rels[$rid]) ? self::resolve('xl/', $rels[$rid]) : null;
            $doc = $path && isset($files[$path]) ? self::dom($files[$path]) : null;
            if (! $doc) {
                continue;
            }
            $grid = [];
            $maxCol = 0;
            $rows = 0;
            $cut = false;
            foreach ($doc->getElementsByTagName('row') as $row) {
                if (++$rows > self::MAX_ROWS) {
                    $cut = true;
                    break;
                }
                $r = (int) $row->getAttribute('r') ?: $rows;
                foreach ($row->getElementsByTagName('c') as $c) {
                    $col = self::column(preg_replace('/\d+/', '', $c->getAttribute('r')));
                    if ($col >= self::MAX_COLS) {
                        continue;
                    }
                    $type = $c->getAttribute('t');
                    $v = $c->getElementsByTagName('v')->item(0)?->textContent;
                    if ($type === 's') {
                        $v = $shared[(int) $v] ?? '';
                    } elseif ($type === 'inlineStr') {
                        $v = $c->getElementsByTagName('t')->item(0)?->textContent ?? '';
                    } elseif ($type === 'b') {
                        $v = $v === '1' ? 'TRUE' : 'FALSE';
                    }
                    if ($v === null || $v === '') {
                        continue;
                    }
                    $grid[$r][$col] = $v;
                    $maxCol = max($maxCol, $col + 1);
                }
            }
            $out .= '<section class="sheet"><h2>'.e($sheet->getAttribute('name')).'</h2>';
            if (! $grid) {
                $out .= '<p class="note">Empty sheet.</p></section>';

                continue;
            }
            ksort($grid);
            $out .= '<div class="wrap"><table><tr><th></th>';
            for ($i = 0; $i < $maxCol; $i++) {
                $out .= '<th>'.self::letters($i).'</th>';
            }
            $out .= '</tr>';
            foreach ($grid as $r => $cells) {
                $out .= '<tr><th>'.$r.'</th>';
                for ($i = 0; $i < $maxCol; $i++) {
                    $v = $cells[$i] ?? '';
                    $num = $v !== '' && is_numeric($v);
                    if ($num && str_contains($v, '.') && strlen($v) > 12) {
                        $v = rtrim(rtrim(number_format((float) $v, 6, '.', ''), '0'), '.');
                    }
                    $out .= '<td'.($num ? ' class="n"' : '').'>'.e($v).'</td>';
                }
                $out .= '</tr>';
            }
            $out .= '</table></div>'.($cut ? '<p class="note">Only the first '.self::MAX_ROWS.' rows are shown.</p>' : '').'</section>';
        }

        return $out === '' ? null : $out;
    }

    private static function column(string $letters): int
    {
        $n = 0;
        foreach (str_split(strtoupper($letters)) as $ch) {
            $n = $n * 26 + (ord($ch) - 64);
        }

        return max(0, $n - 1);
    }

    private static function letters(int $i): string
    {
        $s = '';
        for ($i++; $i > 0; $i = intdiv($i - 1, 26)) {
            $s = chr(65 + ($i - 1) % 26).$s;
        }

        return $s;
    }

    // ---- helpers --------------------------------------------------------------------------------------

    private static function dom(string $xml): ?DOMDocument
    {
        $d = new DOMDocument;
        // No network, no entity expansion.
        $ok = @$d->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE);

        return $ok ? $d : null;
    }

    /** @return array<string,string> relationship id → target */
    private static function rels(string $xml): array
    {
        $out = [];
        $d = $xml !== '' ? self::dom($xml) : null;
        foreach ($d ? $d->getElementsByTagName('Relationship') : [] as $r) {
            if ($r->getAttribute('TargetMode') !== 'External') {
                $out[$r->getAttribute('Id')] = $r->getAttribute('Target');
            }
        }

        return $out;
    }

    private static function resolve(string $base, string $target): string
    {
        $path = str_starts_with($target, '/') ? ltrim($target, '/') : $base.$target;
        $parts = [];
        foreach (explode('/', $path) as $p) {
            if ($p === '..') {
                array_pop($parts);
            } elseif ($p !== '.' && $p !== '') {
                $parts[] = $p;
            }
        }

        return implode('/', $parts);
    }

    /**
     * Reads a zip file without the zip extension (it is not on every server). Only the parts we need, each capped,
     * so a "zip bomb" cannot use up the memory.
     *
     * @return array<string,string>|null
     */
    public static function unzip(string $path): ?array
    {
        $raw = @file_get_contents($path);
        if ($raw === false || strlen($raw) < 22) {
            return null;
        }
        $eocd = strrpos($raw, "PK\x05\x06");
        if ($eocd === false) {
            return null;
        }
        $e = unpack('vdisk/vcdisk/ventries/vtotal/Vsize/Voffset', substr($raw, $eocd + 4, 16));
        $pos = $e['offset'];
        $files = [];
        $left = 60_000_000;
        for ($i = 0; $i < $e['total'] && $pos + 46 <= strlen($raw); $i++) {
            if (substr($raw, $pos, 4) !== "PK\x01\x02") {
                break;
            }
            $h = unpack('vmade/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vusize/vnlen/velen/vclen/vdisk/vint/Vext/Vlocal', substr($raw, $pos + 4, 42));
            $name = substr($raw, $pos + 46, $h['nlen']);
            $pos += 46 + $h['nlen'] + $h['elen'] + $h['clen'];
            $wanted = preg_match('~^(word/document\.xml|word/_rels/document\.xml\.rels|word/media/.+|xl/workbook\.xml|xl/_rels/workbook\.xml\.rels|xl/sharedStrings\.xml|xl/worksheets/[^/]+\.xml)$~', $name);
            if (! $wanted || $h['usize'] > 40_000_000 || $h['usize'] > $left || ($h['flags'] & 1)) {
                continue;
            }
            $lh = unpack('vnlen/velen', substr($raw, $h['local'] + 26, 4));
            $data = substr($raw, $h['local'] + 30 + $lh['nlen'] + $lh['elen'], $h['csize']);
            if ($h['method'] === 8) {
                $data = @gzinflate($data, $h['usize'] ?: 0);
            } elseif ($h['method'] !== 0) {
                continue;
            }
            if ($data === false) {
                continue;
            }
            $left -= strlen($data);
            $files[$name] = $data;
        }

        return $files ?: null;
    }
}
