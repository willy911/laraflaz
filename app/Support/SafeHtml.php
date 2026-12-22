<?php

namespace App\Support;

use DOMCdataSection;
use DOMComment;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMProcessingInstruction;
use DOMXPath;
use Throwable;

/**
 * Sanitasi HTML allowlist untuk konten legacy yang dirender dengan
 * dangerouslySetInnerHTML (info.content, info_popup, websiteNews,
 * order_info, deposit_info, register_tos).
 *
 * Aturan:
 *  - Tag allowlist dipertahankan tanpa atribut (kecuali a[href]/a[title]).
 *  - Tag berbahaya dibuang beserta isinya (script, style, iframe, object,
 *    embed, svg, math, template, noscript, form, input, dll.).
 *  - Tag tak dikenal di-unwrap: pembungkus dibuang, isi tetap disaring.
 *  - href hanya http(s), mailto, tel, path relatif /... (bukan //),
 *    atau anchor #...; javascript:, data:, vbscript:, karakter kontrol,
 *    dan whitespace ditolak. Atribut link lain tidak ditambahkan agar isi
 *    HTML lama yang aman tetap identik.
 *  - Utamakan DOMDocument (UTF-8), fallback tokenizer aman bila DOM tidak
 *    tersedia atau gagal memuat.
 */
class SafeHtml
{
    /** @var list<string> */
    private const ALLOWED_TAGS = [
        'p', 'br', 'strong', 'b', 'em', 'i', 'u', 's', 'ul', 'ol', 'li',
        'a', 'blockquote', 'code', 'pre', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
        'span', 'div', 'table', 'thead', 'tbody', 'tr', 'th', 'td', 'hr',
    ];

    /** @var list<string> */
    private const DANGEROUS_TAGS = [
        'script', 'style', 'iframe', 'object', 'embed', 'svg', 'math',
        'template', 'noscript', 'link', 'meta', 'base', 'form', 'input',
        'button', 'textarea', 'select', 'option', 'optgroup', 'applet',
        'frame', 'frameset', 'canvas', 'audio', 'video', 'source', 'track',
        'xmp', 'noembed', 'plaintext', 'title', 'head', 'body', 'html',
    ];

    /**
     * Tag berbahaya yang void di HTML: libxml HTML4 kadang menempatkan node
     * setelahnya sebagai child, jadi child di-unwrap (tetap disaring) agar
     * konten berikutnya tidak ikut terbuang.
     *
     * @var list<string>
     */
    private const DANGEROUS_VOID_TAGS = [
        'embed', 'input', 'link', 'meta', 'base', 'source', 'track',
    ];

    private const ROOT_ID = '__safe_html_root';

    public static function sanitize(?string $html): string
    {
        if ($html === null) {
            return '';
        }

        if (function_exists('mb_scrub') && ! mb_check_encoding($html, 'UTF-8')) {
            $html = mb_scrub($html, 'UTF-8');
        }

        if (trim($html) === '') {
            return '';
        }

        if (class_exists(DOMDocument::class)) {
            try {
                $clean = self::sanitizeWithDom($html);

                if ($clean !== null) {
                    return $clean;
                }
            } catch (Throwable) {
                // Jatuh ke fallback tokenizer di bawah.
            }
        }

        return self::sanitizeFallback($html);
    }

    /**
     * Sanitasi nilai href. Mengembalikan href yang aman atau null bila ditolak.
     */
    public static function sanitizeHref(?string $href): ?string
    {
        if ($href === null) {
            return null;
        }

        $value = trim($href);

        if ($value === '') {
            return null;
        }

        // Tolak karakter kontrol, whitespace (termasuk unicode), dan UTF-8
        // invalid: browser dapat mengabaikan karakter ini saat parsing scheme.
        $hasForbidden = preg_match('/[\x00-\x1F\x7F]|\s/u', $value);

        if ($hasForbidden !== 0) {
            // 1 = ditemukan, false = UTF-8 invalid.
            return null;
        }

        if (str_contains($value, '\\')) {
            return null;
        }

        // Anchor halaman.
        if (str_starts_with($value, '#')) {
            return $value;
        }

        // Path relatif tunggal (bukan protocol-relative //).
        if (str_starts_with($value, '/')) {
            return str_starts_with($value, '//') ? null : $value;
        }

        if (preg_match('~^(?:https?://|mailto:|tel:)~i', $value) === 1) {
            return $value;
        }

        return null;
    }

    private static function sanitizeWithDom(string $html): ?string
    {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);

        try {
            $wrapped = '<?xml encoding="UTF-8"><div id="'.self::ROOT_ID.'">'.$html.'</div>';

            $loaded = $dom->loadHTML(
                $wrapped,
                LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET
            );
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if ($loaded === false) {
            return null;
        }

        $root = self::findRoot($dom);

        if ($root === null) {
            return null;
        }

        self::sanitizeNodeChildren($root);

        $output = '';

        foreach ($root->childNodes as $child) {
            $output .= $dom->saveHTML($child);
        }

        return $output;
    }

    private static function findRoot(DOMDocument $dom): ?DOMElement
    {
        $xpath = new DOMXPath($dom);
        $nodes = $xpath->query('//div[@id="'.self::ROOT_ID.'"]');

        if ($nodes === false) {
            return null;
        }

        $node = $nodes->item(0);

        return $node instanceof DOMElement ? $node : null;
    }

    private static function sanitizeNodeChildren(DOMNode $parent): void
    {
        $children = [];

        foreach ($parent->childNodes as $child) {
            $children[] = $child;
        }

        foreach ($children as $child) {
            if ($child instanceof DOMComment || $child instanceof DOMProcessingInstruction) {
                $parent->removeChild($child);

                continue;
            }

            if ($child instanceof DOMCdataSection) {
                $text = $parent->ownerDocument->createTextNode($child->data);
                $parent->replaceChild($text, $child);

                continue;
            }

            if (! $child instanceof DOMElement) {
                // Text node dipertahankan apa adanya.
                continue;
            }

            $tag = strtolower($child->tagName);

            if (in_array($tag, self::DANGEROUS_TAGS, true)) {
                if (in_array($tag, self::DANGEROUS_VOID_TAGS, true)) {
                    // Child hanyalah artefak parser: saring lalu keluarkan.
                    self::sanitizeNodeChildren($child);

                    while ($child->firstChild !== null) {
                        $parent->insertBefore($child->firstChild, $child);
                    }

                    $parent->removeChild($child);

                    continue;
                }

                // Buang tag berbahaya beserta isinya.
                $parent->removeChild($child);

                continue;
            }

            if (! in_array($tag, self::ALLOWED_TAGS, true)) {
                // Tag tak dikenal: unwrap, isi tetap disaring.
                self::sanitizeNodeChildren($child);

                $fragment = $parent->ownerDocument->createDocumentFragment();

                while ($child->firstChild !== null) {
                    $fragment->appendChild($child->firstChild);
                }

                $parent->replaceChild($fragment, $child);

                continue;
            }

            $href = null;
            $title = null;

            if ($tag === 'a') {
                if ($child->hasAttribute('href')) {
                    $href = $child->getAttribute('href');
                }

                if ($child->hasAttribute('title')) {
                    $title = $child->getAttribute('title');
                }
            }

            // Semua atribut (on*, style, class, src, dst.) dibuang.
            $attributeNames = [];

            foreach ($child->attributes as $attribute) {
                $attributeNames[] = $attribute->nodeName;
            }

            foreach ($attributeNames as $attributeName) {
                $child->removeAttribute($attributeName);
            }

            if ($tag === 'a') {
                $safeHref = self::sanitizeHref($href);

                if ($safeHref !== null) {
                    $child->setAttribute('href', $safeHref);
                }

                if ($title !== null) {
                    $cleanTitle = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $title));

                    if ($cleanTitle !== '') {
                        $child->setAttribute('title', $cleanTitle);
                    }
                }
            }

            self::sanitizeNodeChildren($child);
        }
    }

    /**
     * Fallback aman tanpa DOM: buang blok berbahaya lalu tokenisasi tag.
     */
    private static function sanitizeFallback(string $html): string
    {
        $dangerous = implode('|', array_map(
            static fn (string $tag): string => preg_quote($tag, '~'),
            self::DANGEROUS_TAGS
        ));

        // Buang pasangan tag berbahaya beserta isinya (termasuk nested).
        $pairedPattern = '~<\s*('.$dangerous.')\b[^>]*>.*?<\s*/\s*\1\s*>~is';

        do {
            $previous = $html;
            $html = preg_replace($pairedPattern, '', $html) ?? '';
        } while ($html !== $previous);

        // Tag berbahaya tanpa penutup: buang sampai akhir agar isinya tidak bocor.
        $html = preg_replace('~<\s*(?:'.$dangerous.')\b[^>]*>.*$~is', '', $html) ?? '';

        // Sisa tag berbahaya (self-closing / stray).
        $html = preg_replace('~<\s*/?\s*(?:'.$dangerous.')\b[^>]*>~is', '', $html) ?? '';

        $parts = preg_split(
            '~(<\/?[a-zA-Z][a-zA-Z0-9]*\b[^<>]*>|<\/?[a-zA-Z][a-zA-Z0-9]*\b[^<>]*$|<)~s',
            $html,
            -1,
            PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY
        );

        if ($parts === false) {
            return htmlspecialchars($html, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
        }

        $output = '';

        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }

            if ($part[0] !== '<') {
                $output .= $part;

                continue;
            }

            if (preg_match('~^<\s*(/?)\s*([a-zA-Z][a-zA-Z0-9]*)(.*?)>$~s', $part, $matches) !== 1) {
                // Bukan tag valid: escape agar tidak menjadi markup.
                $output .= htmlspecialchars($part, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');

                continue;
            }

            $closing = $matches[1] === '/';
            $tag = strtolower($matches[2]);
            $attributes = $matches[3];

            if (in_array($tag, self::DANGEROUS_TAGS, true)) {
                continue;
            }

            if (! in_array($tag, self::ALLOWED_TAGS, true)) {
                // Unwrap: drop tag, teks di sekitarnya tetap.
                continue;
            }

            if ($closing) {
                $output .= '</'.$tag.'>';

                continue;
            }

            if ($tag === 'a') {
                $output .= self::rebuildAnchorFallback($attributes);
            } else {
                $output .= '<'.$tag.'>';
            }
        }

        return $output;
    }

    private static function rebuildAnchorFallback(string $attributes): string
    {
        $href = null;
        $title = null;

        $pattern = '~\b(href|title)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+))~i';

        if (preg_match_all($pattern, $attributes, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL) !== false) {
            foreach ($matches as $match) {
                $name = strtolower((string) ($match[1] ?? ''));
                $raw = (string) ($match[2] ?? $match[3] ?? $match[4] ?? '');
                $decoded = html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8');

                if ($name === 'href') {
                    $href = $decoded;
                } elseif ($name === 'title') {
                    $title = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $decoded));
                }
            }
        }

        $output = '<a';
        $safeHref = self::sanitizeHref($href);

        if ($safeHref !== null) {
            $output .= ' href="'.htmlspecialchars($safeHref, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8').'"';
        }

        if ($title !== null && $title !== '') {
            $output .= ' title="'.htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8').'"';
        }

        return $output.'>';
    }
}
