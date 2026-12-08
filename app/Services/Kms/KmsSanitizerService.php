<?php

namespace App\Services\Kms;

use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * Sanitasi HTML artikel serta validasi URL YouTube dan tautan eksternal KMS.
 */
class KmsSanitizerService
{
    /**
     * Tag HTML aman yang diizinkan pada artikel pengetahuan.
     */
    private const ALLOWED_TAGS = [
        'p', 'br', 'strong', 'b', 'em', 'i', 'u', 's',
        'h2', 'h3', 'h4', 'ul', 'ol', 'li', 'blockquote',
        'code', 'pre', 'a', 'hr', 'table', 'thead', 'tbody', 'tr', 'th', 'td',
    ];

    /**
     * Atribut aman yang dipertahankan per elemen HTML.
     */
    private const ALLOWED_ATTRS = [
        'a' => ['href', 'title', 'target', 'rel'],
        'th' => ['colspan', 'rowspan'],
        'td' => ['colspan', 'rowspan'],
    ];

    /**
     * Membersihkan markup HTML berbahaya (script, iframe sembarang, atribut event on*, skema javascript:/data:).
     */
    public function sanitizeHtml(?string $html): ?string
    {
        if ($html === null) {
            return null;
        }

        $trimmed = trim($html);
        if ($trimmed === '') {
            return '';
        }

        $prev = libxml_use_internal_errors(true);
        $dom = new DOMDocument('1.0', 'UTF-8');

        $wrapped = '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body><div id="kms-root">'
            . $trimmed
            . '</div></body></html>';

        $dom->loadHTML($wrapped, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        $root = $dom->getElementById('kms-root');
        if (!$root) {
            return strip_tags($trimmed);
        }

        $this->cleanNodeChildren($root);

        $output = '';
        foreach ($root->childNodes as $child) {
            $output .= $dom->saveHTML($child);
        }

        return trim($output);
    }

    protected function cleanNodeChildren(DOMNode $parent): void
    {
        $children = [];
        foreach ($parent->childNodes as $child) {
            $children[] = $child;
        }

        foreach ($children as $child) {
            if (!$child instanceof DOMElement) {
                continue;
            }

            $tag = strtolower($child->tagName);
            if (in_array($tag, ['script', 'style', 'iframe', 'object', 'embed', 'form', 'svg', 'math'], true)) {
                $parent->removeChild($child);
                continue;
            }

            $this->cleanNodeChildren($child);

            if (!in_array($tag, self::ALLOWED_TAGS, true)) {
                while ($child->firstChild) {
                    $parent->insertBefore($child->firstChild, $child);
                }
                $parent->removeChild($child);
                continue;
            }

            $allowedAttrs = self::ALLOWED_ATTRS[$tag] ?? [];
            $toRemove = [];
            foreach ($child->attributes as $attr) {
                $attrName = strtolower($attr->nodeName);
                if (str_starts_with($attrName, 'on') || !in_array($attrName, $allowedAttrs, true)) {
                    $toRemove[] = $attr->nodeName;
                }
            }
            foreach ($toRemove as $attrName) {
                $child->removeAttribute($attrName);
            }

            if ($tag === 'a') {
                $href = trim((string) $child->getAttribute('href'));
                if ($href === '' || !$this->isSafeExternalUrl($href)) {
                    $child->removeAttribute('href');
                } else {
                    $child->setAttribute('rel', 'noopener noreferrer');
                    $child->setAttribute('target', '_blank');
                }
            }
        }
    }

    /**
     * Mengekstrak Video ID YouTube 11 karakter bila URL berasal dari host resmi YouTube.
     *
     * @param array<int, string> $allowedHosts
     */
    public function extractYoutubeVideoId(?string $url, array $allowedHosts = ['youtube.com', 'www.youtube.com', 'youtu.be', 'm.youtube.com']): ?string
    {
        if (!$url) {
            return null;
        }

        $parts = parse_url(trim($url));
        if (!is_array($parts)) {
            return null;
        }

        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return null;
        }

        $normalizedHosts = array_map(fn ($h) => strtolower(trim((string) $h)), $allowedHosts);
        if (!in_array($host, $normalizedHosts, true)) {
            return null;
        }

        $path = trim((string) ($parts['path'] ?? ''), '/');

        if ($host === 'youtu.be') {
            $candidate = explode('/', $path)[0] ?? '';

            return preg_match('/^[A-Za-z0-9_-]{11}$/', $candidate) ? $candidate : null;
        }

        if (!empty($parts['query'])) {
            parse_str($parts['query'], $query);
            if (!empty($query['v']) && preg_match('/^[A-Za-z0-9_-]{11}$/', (string) $query['v'])) {
                return (string) $query['v'];
            }
        }

        if (preg_match('#^(?:embed|shorts|live|v)/([A-Za-z0-9_-]{11})(?:$|[/?])#', $path, $m)) {
            return $m[1];
        }

        return null;
    }

    /**
     * Validasi URL eksternal (menolak javascript:, data:, localhost, dan IP privat/reserved).
     */
    public function isSafeExternalUrl(?string $url): bool
    {
        if (!$url) {
            return false;
        }

        $trimmed = trim($url);
        if (!filter_var($trimmed, FILTER_VALIDATE_URL)) {
            return false;
        }

        $parts = parse_url($trimmed);
        if (!is_array($parts)) {
            return false;
        }

        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');

        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return false;
        }

        if (
            $host === 'localhost'
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.internal')
        ) {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return filter_var(
                $host,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
            ) !== false;
        }

        return true;
    }
}
