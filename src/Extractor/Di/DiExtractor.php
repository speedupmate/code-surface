<?php

declare(strict_types=1);

namespace CodeSurface\Extractor\Di;

use CodeSurface\Extractor\ExtractionContext;
use CodeSurface\Extractor\Extractor;
use CodeSurface\Extractor\Support\ItemCollector;
use CodeSurface\Package\PackageTree;
use CodeSurface\Parse\Xml\XmlService;
use CodeSurface\Snapshot\ExtractorRef;
use CodeSurface\Snapshot\Key;
use CodeSurface\Snapshot\Kind;
use CodeSurface\Snapshot\SourceLocation;
use CodeSurface\Snapshot\StringCap;

/**
 * Preferences, plugins, virtual types, type declarations and constructor arguments per area.
 */
final class DiExtractor implements Extractor
{
    public const VERSION = 1;
    private const XSI = 'http://www.w3.org/2001/XMLSchema-instance';

    private ItemCollector $items;
    private ExtractionContext $context;

    public function id(): string
    {
        return 'di';
    }

    public function kind(): Kind
    {
        return Kind::di();
    }

    public function version(): int
    {
        return self::VERSION;
    }

    public function dependsOn(): array
    {
        return [];
    }

    public function extract(PackageTree $tree, ExtractionContext $context): iterable
    {
        $xml = $context->service(XmlService::class);
        $this->items = new ItemCollector(Kind::di(), new ExtractorRef($this->id(), $this->version()));
        $this->context = $context;
        foreach ($xml->moduleFiles('~^etc/(?:[a-z_]+/)?di\.xml$~') as $file) {
            $area = $xml->area($file);
            $doc = $xml->load($file);
            if ($area === null || !$doc->ok()) {
                $context->diagnostics->increment($area === null ? 'unknown_area' : 'xml_error');
                continue;
            }
            foreach (XmlService::children($doc->dom->documentElement) as $el) {
                $loc = new SourceLocation($file, max(1, $el->getLineNo()));
                switch ($el->localName) {
                    case 'preference':
                        $this->put("preference:$area/" . self::seg($el->getAttribute('for')), ['type' => self::cls(XmlService::attr($el, 'type'))], $loc);
                        break;
                    case 'type':
                        $name = self::seg($el->getAttribute('name'));
                        if ($el->hasAttribute('shared')) {
                            $this->put("type:$area/$name", ['shared' => XmlService::bool($el, 'shared', null)], $loc);
                        }
                        foreach (XmlService::children($el, 'plugin') as $plugin) {
                            $sort = XmlService::attr($plugin, 'sortOrder');
                            $this->put("plugin:$area/$name/" . self::seg($plugin->getAttribute('name')), [
                                'type' => self::cls(XmlService::attr($plugin, 'type')),
                                'sort_order' => $sort === null || !is_numeric(trim($sort)) ? null : (int) $sort,
                                'disabled' => XmlService::bool($plugin, 'disabled', false),
                            ], new SourceLocation($file, max(1, $plugin->getLineNo())));
                        }
                        $this->arguments($el, "argument:$area/$name", $file);
                        break;
                    case 'virtualType':
                        $name = self::seg($el->getAttribute('name'));
                        $this->put("virtual-type:$area/$name", [
                            'type' => self::cls(XmlService::attr($el, 'type')),
                            'shared' => XmlService::bool($el, 'shared', null),
                        ], $loc);
                        $this->arguments($el, "argument:$area/$name", $file);
                        break;
                }
            }
        }
        return $this->items->items();
    }

    private function arguments(\DOMElement $owner, string $prefix, string $file): void
    {
        foreach (XmlService::children($owner, 'arguments') as $args) {
            foreach (XmlService::children($args, 'argument') as $arg) {
                $this->value($arg, $prefix . '/' . self::seg($arg->getAttribute('name')), $file);
            }
        }
    }

    private function value(\DOMElement $el, string $key, string $file): void
    {
        $type = $el->getAttributeNS(self::XSI, 'type') ?: ($el->getAttribute('xsi:type') ?: null);
        $loc = new SourceLocation($file, max(1, $el->getLineNo()));
        if ($type === 'array') {
            $this->put($key, ['xsi_type' => 'array', 'value' => null, 'shared' => null], $loc);
            foreach (XmlService::children($el, 'item') as $item) {
                $this->value($item, $key . '/' . self::seg($item->getAttribute('name')), $file);
            }
            return;
        }
        $text = trim($el->textContent);
        $value = match (true) {
            $type === 'null' => null,
            $type === 'options' => XmlService::attr($el, 'model'),
            $text === '' => null,
            $type === 'object' => ltrim($text, '\\'),
            default => $text,
        };
        $this->put($key, [
            'xsi_type' => $type,
            'value' => $value === null ? null : StringCap::apply($value),
            'shared' => $type === 'object' ? XmlService::bool($el, 'shared', null) : null,
        ], $loc);
    }

    /** @param array<string, mixed> $attrs */
    private function put(string $key, array $attrs, SourceLocation $loc): void
    {
        if ($this->items->has($key)) {
            $this->context->diagnostics->increment('duplicate');
            $this->items->replaceAttributes($key, $attrs);
            $this->items->addSource($key, $loc);
            return;
        }
        $this->items->set($key, $attrs, $loc);
    }

    private static function seg(string $name): string
    {
        return Key::segment(ltrim(trim($name), '\\'));
    }

    private static function cls(?string $name): ?string
    {
        return $name === null || trim($name) === '' ? null : ltrim(trim($name), '\\');
    }
}
