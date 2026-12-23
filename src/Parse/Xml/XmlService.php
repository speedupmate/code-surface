<?php

declare(strict_types=1);

namespace CodeSurface\Parse\Xml;

use CodeSurface\Extractor\ExtractionContext;

/**
 * Safe DOM loading (no network, no external entities), cached per path, plus Magento area and
 * module-path resolution for tree-relative paths.
 */
final class XmlService
{
    public const AREAS = ['frontend', 'adminhtml', 'webapi_rest', 'webapi_soap', 'graphql', 'crontab', 'base'];

    private const MAX_BYTES = 16 << 20;

    /** @var array<string, XmlDocument> */
    private array $cache = [];

    public function __construct(private readonly ExtractionContext $context)
    {
    }

    public function load(string $path): XmlDocument
    {
        return $this->cache[$path] ??= self::loadString($path, $this->context->tree->read($path));
    }

    public static function loadString(string $path, string $xml): XmlDocument
    {
        $refused = self::refuse($xml);
        if ($refused !== null) {
            return new XmlDocument($path, null, [$refused]);
        }
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $dom = new \DOMDocument();
        $ok = trim($xml) !== '' && $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOCDATA);
        $errors = array_map(static fn (\LibXMLError $e): string => trim($e->message), libxml_get_errors());
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        return new XmlDocument($path, $ok ? $dom : null, $ok ? [] : ($errors ?: ['empty document']));
    }

    /**
     * Why a file is not parsed, or null. A document type can define entities that grow a small file to gigabytes while
     * libxml reads it (its memory is outside PHP's limit); Magento's XML files need none.
     */
    private static function refuse(string $xml): ?string
    {
        if (strlen($xml) > self::MAX_BYTES) {
            return 'larger than ' . self::MAX_BYTES . ' bytes';
        }
        if (str_starts_with($xml, "\xEF\xBB\xBF")) {
            $xml = substr($xml, 3);
        }
        $head = substr($xml, 0, (strpos($xml, '?>') ?: 0) + 2);
        // other encodings could hide a document type from the search below
        if (str_contains(substr($xml, 0, 200), "\0") || str_starts_with($xml, "\x4C") || (preg_match('~^\s*<\?xml\b[^>]*?\bencoding\s*=\s*["\']([^"\']*)~', $head, $m) === 1
            && preg_match('~^(utf-?8|us-ascii|ascii|iso-8859-\d+|windows-125\d)$~i', $m[1]) !== 1)) {
            return 'encoding not supported';
        }
        // only comments and processing instructions can stand before a document type
        for ($i = 0;;) {
            $i += strspn($xml, " \t\r\n", $i);
            [$start, $end] = substr_compare($xml, '<!--', $i, 4) === 0 ? ['<!--', '-->'] : ['<?', '?>'];
            $to = substr_compare($xml, $start, $i, strlen($start)) === 0 ? strpos($xml, $end, $i + strlen($start)) : false;
            if ($to === false) {
                return substr_compare($xml, '<!DOCTYPE', $i, 9) === 0 ? 'has a document type (DOCTYPE)' : null;
            }
            $i = $to + strlen($end);
        }
    }

    /**
     * Area of a module file: etc/x.xml => global, etc/<area>/... => area, view/<area>/... => area.
     * Null when the path is outside every module or has no area.
     */
    public function area(string $path): ?string
    {
        $inModule = $this->context->tree->metadata->pathInModule($path);
        if ($inModule === null) {
            return null;
        }
        $parts = explode('/', $inModule);
        if ($parts[0] === 'etc') {
            return count($parts) > 2 && in_array($parts[1], self::AREAS, true) ? $parts[1] : (count($parts) === 2 ? 'global' : null);
        }
        if ($parts[0] === 'view' && count($parts) > 2) {
            return in_array($parts[1], self::AREAS, true) ? $parts[1] : null;
        }
        return null;
    }

    /** @return list<string> selected files whose module-relative path matches the regex */
    public function moduleFiles(string $moduleRelativeRegex): array
    {
        $out = [];
        foreach ($this->context->tree->files as $f) {
            $in = $this->context->tree->metadata->pathInModule($f);
            if ($in !== null && preg_match($moduleRelativeRegex, $in) === 1) {
                $out[] = $f;
            }
        }
        return $out;
    }

    /** Direct child elements of a node, optionally filtered by local name. @return list<\DOMElement> */
    public static function children(\DOMNode $node, ?string $name = null): array
    {
        $out = [];
        foreach ($node->childNodes as $c) {
            if ($c instanceof \DOMElement && ($name === null || $c->localName === $name)) {
                $out[] = $c;
            }
        }
        return $out;
    }

    /** Attribute value or null when absent. */
    public static function attr(\DOMElement $el, string $name): ?string
    {
        return $el->hasAttribute($name) ? $el->getAttribute($name) : null;
    }

    /** "1"/"true" => true, "0"/"false" => false, absent => default. */
    public static function bool(\DOMElement $el, string $name, ?bool $default): ?bool
    {
        $v = self::attr($el, $name);
        if ($v === null) {
            return $default;
        }
        return in_array(strtolower(trim($v)), ['1', 'true'], true);
    }
}
