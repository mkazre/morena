<?php

namespace App\Platform\Site;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

/**
 * The text written in the console's editor, made safe to show on the website: only these tags and attributes survive,
 * links and pictures only to real addresses, videos only from YouTube and Vimeo. Everything else is dropped.
 */
class Html
{
    private const TAGS = ['p', 'h2', 'h3', 'h4', 'strong', 'em', 'u', 's', 'ul', 'ol', 'li', 'blockquote', 'a', 'img', 'figure', 'figcaption', 'hr', 'br', 'code', 'pre',
        'table', 'thead', 'tbody', 'tr', 'th', 'td', 'iframe'];

    private const RENAME = ['b' => 'strong', 'i' => 'em', 'h1' => 'h2', 'h5' => 'h4', 'h6' => 'h4', 'div' => 'p', 'strike' => 's', 'del' => 's', 'section' => 'p', 'article' => 'p'];

    private const DROP = ['script', 'style', 'noscript', 'template', 'object', 'embed', 'form', 'input', 'button', 'textarea', 'select', 'svg', 'math', 'head', 'title', 'meta', 'link', 'base',
        'frame', 'frameset', 'applet', 'audio', 'video', 'canvas'];

    /** Blocks stand on their own: never inside a paragraph. */
    private const BLOCK = '~^<(?:p|h[234]|ul|ol|blockquote|figure|hr|pre|table|iframe)\b~';

    public static function clean(?string $html): string
    {
        $html = trim((string) $html);
        if ($html === '') {
            return '';
        }
        $doc = new DOMDocument;
        $was = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?><html><body>'.$html.'</body></html>', LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($was);
        $body = $doc->getElementsByTagName('body')->item(0);

        return $body ? trim(self::blocks($body)) : '';
    }

    /** Children as blocks: loose text and inline tags next to each other become one paragraph. */
    private static function blocks(DOMNode $n): string
    {
        $out = $loose = '';
        $flush = function () use (&$out, &$loose) {
            if (trim(preg_replace('~(?:<br>|\s|\x{00a0})+~u', '', $loose)) !== '') {
                $out .= '<p>'.trim(preg_replace('~^(?:\s|<br>)+|(?:\s|<br>)+$~', '', $loose)).'</p>';
            }
            $loose = '';
        };
        foreach ($n->childNodes as $c) {
            $s = self::node($c);
            if (preg_match(self::BLOCK, $s)) {
                $flush();
                $out .= $s;
            } else {
                $loose .= $s;
            }
        }
        $flush();

        return $out;
    }

    private static function inline(DOMNode $n): string
    {
        $out = '';
        foreach ($n->childNodes as $c) {
            $out .= self::node($c);
        }

        return $out;
    }

    private static function node(DOMNode $n): string
    {
        $e = fn (string $v) => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        if ($n instanceof DOMText) {
            return $e($n->nodeValue);
        }
        if (! $n instanceof DOMElement) {
            return '';
        }
        $tag = strtolower($n->nodeName);
        if (in_array($tag, self::DROP, true)) {
            return '';
        }
        $tag = self::RENAME[$tag] ?? $tag;
        switch ($tag) {
            case 'br': case 'hr':
                return "<$tag>";
            case 'p':
                return self::blocks($n);
            case 'blockquote':
                return ($in = self::blocks($n)) === '' ? '' : "<blockquote>$in</blockquote>";
            case 'a':
                $in = self::inline($n);
                $href = self::address($n->getAttribute('href'));
                if (! $href || trim($in) === '') {
                    return $in;
                }

                return '<a href="'.$e($href).'"'.(preg_match('~^https?:~i', $href) ? ' target="_blank" rel="noopener noreferrer"' : '').'>'.$in.'</a>';
            case 'img':
                $src = trim($n->getAttribute('src'));

                return preg_match('~^(?:/site-media/\d+/[^\s"<>]+|https://[^\s"<>]+)$~', $src) ? '<img src="'.$e($src).'" alt="'.$e($n->getAttribute('alt')).'" loading="lazy">' : '';
            case 'iframe':
                $src = trim($n->getAttribute('src'));
                if (! preg_match('~^https://(?:www\.youtube-nocookie\.com/embed/[\w-]+|player\.vimeo\.com/video/\d+)$~', $src)) {
                    return '';
                }

                return '<iframe src="'.$e($src).'" title="Video" allow="fullscreen; picture-in-picture" allowfullscreen loading="lazy" referrerpolicy="strict-origin-when-cross-origin"></iframe>';
            case 'th': case 'td':
                $span = '';
                foreach (['colspan', 'rowspan'] as $a) {
                    $v = min(20, (int) $n->getAttribute($a));
                    $span .= $v > 1 ? " $a=\"$v\"" : '';
                }

                return "<$tag$span>".self::inline($n)."</$tag>";
        }
        $in = self::inline($n);
        if (! in_array($tag, self::TAGS, true)) {
            return $in;
        }

        return trim($in) === '' && $tag !== 'td' ? ($in === '' ? '' : ' ') : "<$tag>$in</$tag>";
    }

    /** https, http, mailto, tel, a page on our own site, or an anchor — nothing else (no javascript:, no data:). */
    public static function address(?string $href): ?string
    {
        $href = trim((string) $href);
        if ($href === '' || preg_match('~[\x00-\x1f"<>]~', $href)) {
            return null;
        }
        if (preg_match('~^(?:https?://\S+|mailto:\S+|tel:[+\d\s()-]+|#[\w-]+|/(?![/\\\\])\S*)$~i', $href)) {
            return $href;
        }

        return preg_match('~^[a-z0-9-]+(?:\.[a-z0-9-]+)+(?:/\S*)?$~i', $href) ? 'https://'.$href : null; // typed without https
    }

    public static function text(?string $html, int $max = 0): string
    {
        $t = strip_tags(preg_replace('~</(?:p|h\d|li|tr|td|th|blockquote|figcaption)>|<br>~', ' ', (string) $html));
        $t = trim(preg_replace('/\s+/u', ' ', html_entity_decode($t, ENT_QUOTES | ENT_HTML5, 'UTF-8')));

        return $max && mb_strlen($t) > $max ? rtrim(mb_substr($t, 0, $max - 1)).'…' : $t;
    }
}
