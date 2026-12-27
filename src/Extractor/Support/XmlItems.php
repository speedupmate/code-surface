<?php

declare(strict_types=1);

namespace CodeSurface\Extractor\Support;

use CodeSurface\Extractor\ExtractionContext;
use CodeSurface\Extractor\Extractor;
use CodeSurface\Package\PackageTree;
use CodeSurface\Parse\Xml\XmlService;
use CodeSurface\Snapshot\ExtractorRef;
use CodeSurface\Snapshot\Item;
use CodeSurface\Snapshot\Kind;
use CodeSurface\Snapshot\SourceLocation;
use CodeSurface\Snapshot\StringCap;

/**
 * Base of extractors that read one kind from a module's XML files. A key that is declared more than once is one item:
 * what a later declaration sets wins, what it leaves out stays.
 */
abstract class XmlItems implements Extractor
{
    /** @var array<string, array{attributes: array<string, mixed>, sources: list<SourceLocation>}> */
    private array $found = [];
    protected ?ExtractionContext $context = null;

    /** @return array<string, string> file regex (relative to the module) => method that reads a file's root element */
    abstract protected function files(): array;

    public function kind(): Kind
    {
        return Kind::from($this->id());
    }

    public function dependsOn(): array
    {
        return [];
    }

    /** @return list<Item> */
    public function extract(PackageTree $tree, ExtractionContext $context): iterable
    {
        $xml = $context->service(XmlService::class);
        $this->found = [];
        $this->context = $context;
        foreach ($this->files() as $regex => $read) {
            foreach ($xml->moduleFiles($regex) as $file) {
                $doc = $xml->load($file);
                if (!$doc->ok()) {
                    $context->diagnostics->increment('xml_error');
                    continue;
                }
                $this->$read($doc->dom->documentElement, $file);
            }
        }
        $ref = new ExtractorRef($this->id(), $this->version());
        $items = [];
        foreach ($this->found as $key => $f) {
            $items[] = new Item($this->kind(), (string) $key, $f['attributes'], $f['sources'], $ref);
        }
        $this->found = [];
        $this->context = null;
        return $items;
    }

    /** @param array<string, mixed> $attributes */
    protected function add(string $key, array $attributes, string $file, \DOMElement $el): void
    {
        foreach ($attributes as $a => $v) {
            $this->found[$key]['attributes'][$a] = $v === null || $v === [] ? $this->found[$key]['attributes'][$a] ?? $v : $v;
        }
        $this->found[$key]['sources'][] = new SourceLocation($file, max(1, $el->getLineNo()));
    }

    /** The value of an attribute that names the item; without one the element is counted and left out. */
    protected function name(\DOMElement $el, string $attribute): ?string
    {
        $v = trim($el->getAttribute($attribute));
        if ($v === '') {
            $this->context?->diagnostics->increment("{$el->localName}_without_$attribute");
            return null;
        }
        return $v;
    }

    protected static function text(\DOMElement $el, string $attribute): ?string
    {
        $v = XmlService::attr($el, $attribute);
        return $v === null || trim($v) === '' ? null : StringCap::apply(trim($v));
    }

    protected static function className(\DOMElement $el, string $attribute): ?string
    {
        $v = self::text($el, $attribute);
        return $v === null ? null : ltrim($v, '\\');
    }

    /** Text of a child element. */
    protected static function child(\DOMElement $el, string $name): ?string
    {
        $v = trim((XmlService::children($el, $name)[0] ?? null)->textContent ?? '');
        return $v === '' ? null : StringCap::apply($v);
    }
}
