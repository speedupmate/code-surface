<?php

declare(strict_types=1);

namespace CodeSurface\Extractor\Layout;

use CodeSurface\Extractor\ExtractionContext;
use CodeSurface\Extractor\Extractor;
use CodeSurface\Extractor\Support\ItemCollector;
use CodeSurface\Package\PackageTree;
use CodeSurface\Parse\Xml\XmlService;
use CodeSurface\Snapshot\ExtractorRef;
use CodeSurface\Snapshot\Key;
use CodeSurface\Snapshot\KeyGrammar;
use CodeSurface\Snapshot\Kind;
use CodeSurface\Snapshot\Obj;
use CodeSurface\Snapshot\SourceLocation;
use CodeSurface\Snapshot\StringCap;

/**
 * Handles, page layouts and their elements from view/<area>/layout and page_layout XML.
 */
final class LayoutExtractor implements Extractor
{
    public const VERSION = 1;
    private const XSI = 'http://www.w3.org/2001/XMLSchema-instance';
    private const PARENTS = ['block', 'container', 'referenceBlock', 'referenceContainer'];

    public function id(): string
    {
        return 'layout';
    }

    public function kind(): Kind
    {
        return Kind::layout();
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
        $items = new ItemCollector(Kind::layout(), new ExtractorRef($this->id(), $this->version()));
        foreach ($xml->moduleFiles('~^view/[a-z_]+/(layout|page_layout)/[^/]+\.xml$~') as $file) {
            $area = $xml->area($file);
            $doc = $xml->load($file);
            if ($area === null || !$doc->ok()) {
                $context->diagnostics->increment($area === null ? 'unknown_area' : 'xml_error');
                continue;
            }
            $isPageLayout = str_contains($file, '/page_layout/');
            $name = Key::segment(basename($file, '.xml'));
            $root = $doc->dom->documentElement;
            $updates = [];
            foreach ($doc->dom->getElementsByTagName('update') as $u) {
                if ($u instanceof \DOMElement && $u->hasAttribute('handle')) {
                    $updates[] = $u->getAttribute('handle');
                }
            }
            $updates = array_values(array_unique($updates));
            $loc = new SourceLocation($file, max(1, $root->getLineNo()));
            if ($isPageLayout) {
                $this->put($items, "page-layout:$area/$name", ['updates' => $updates], $loc, $context);
            } else {
                $this->put($items, "handle:$area/$name", [
                    'updates' => $updates,
                    'page_layout' => XmlService::attr($root, 'layout'),
                ], $loc, $context);
            }
            $this->walk($root, null, "$area/$name", $file, $items, $context);
        }
        return $items->items();
    }

    private function walk(\DOMElement $node, ?string $parent, string $prefix, string $file, ItemCollector $items, ExtractionContext $context): void
    {
        foreach (XmlService::children($node) as $el) {
            $op = $el->localName;
            $childParent = $parent;
            if (array_key_exists($op, KeyGrammar::LAYOUT_OPS)) {
                $name = $this->nameOf($el, $op);
                $base = "element:$prefix/$op:" . Key::name($name);
                $key = $base;
                for ($n = 2; $items->has($key); $n++) {
                    $key = $base . '~' . $n;
                }
                $items->set($key, $this->attributes($el, $op, $parent), new SourceLocation($file, max(1, $el->getLineNo())));
                if (in_array($op, self::PARENTS, true)) {
                    $childParent = $op . ':' . $name;
                }
            }
            $this->walk($el, $childParent, $prefix, $file, $items, $context);
        }
    }

    private function nameOf(\DOMElement $el, string $op): string
    {
        $name = XmlService::attr($el, $op === 'move' ? 'element' : 'name');
        if ($name !== null && $name !== '') {
            return $name;
        }
        return '@anon(' . (XmlService::attr($el, 'template') ?? XmlService::attr($el, 'class') ?? '') . ')';
    }

    /** @return array<string, mixed> */
    private function attributes(\DOMElement $el, string $op, ?string $parent): array
    {
        $a = static fn (string $n): ?string => ($v = XmlService::attr($el, $n)) === null ? null : StringCap::apply($v);
        $all = [
            'class' => ($c = $a('class')) === null ? null : ltrim($c, '\\'),
            'template' => $a('template'),
            'parent' => $parent,
            'before' => $a('before'),
            'after' => $a('after'),
            'as' => $a('as'),
            'ifconfig' => $a('ifconfig'),
            'cacheable' => XmlService::bool($el, 'cacheable', null),
            'arguments' => $this->arguments($el),
            'actions' => $this->actions($el),
            'label_present' => $el->hasAttribute('label'),
            'html_tag' => $a('htmlTag'),
            'html_id' => $a('htmlId'),
            'html_class' => $a('htmlClass'),
            'remove' => XmlService::bool($el, 'remove', null),
            'display' => XmlService::bool($el, 'display', null),
            'destination' => $a('destination'),
            'component' => $a('component'),
        ];
        $out = [];
        foreach (KeyGrammar::LAYOUT_OPS[$op] as $name) {
            $out[$name] = $all[$name];
        }
        return $out;
    }

    private function arguments(\DOMElement $el): Obj
    {
        $out = [];
        foreach (XmlService::children($el, 'arguments') as $args) {
            foreach (XmlService::children($args, 'argument') as $arg) {
                $out[(string) $arg->getAttribute('name')] = $this->argument($arg);
            }
        }
        return new Obj($out);
    }

    private function argument(\DOMElement $arg): Obj
    {
        $type = $arg->getAttributeNS(self::XSI, 'type') ?: ($arg->getAttribute('xsi:type') ?: null);
        if ($type === 'array') {
            $items = [];
            foreach (XmlService::children($arg, 'item') as $item) {
                $items[(string) $item->getAttribute('name')] = $this->argument($item);
            }
            return new Obj(['type' => 'array', 'value' => new Obj($items)]);
        }
        $value = null;
        $text = trim($arg->textContent);
        if ($type === 'helper') {
            $value = XmlService::attr($arg, 'helper');
        } elseif ($type === 'url') {
            $value = XmlService::attr($arg, 'path');
        } elseif ($text !== '') {
            $value = in_array($type, ['object', 'const'], true) ? ltrim($text, '\\') : $text;
        }
        return new Obj(['type' => $type, 'value' => $value === null ? null : StringCap::apply($value)]);
    }

    /** @return list<string> */
    private function actions(\DOMElement $el): array
    {
        $out = [];
        foreach (XmlService::children($el, 'action') as $action) {
            if ($action->hasAttribute('method')) {
                $out[] = $action->getAttribute('method');
            }
        }
        return array_values(array_unique($out));
    }

    /** @param array<string, mixed> $attrs */
    private function put(ItemCollector $items, string $key, array $attrs, SourceLocation $loc, ExtractionContext $context): void
    {
        if ($items->has($key)) {
            $context->diagnostics->increment('duplicate_handle');
            $items->addSource($key, $loc);
            return;
        }
        $items->set($key, $attrs, $loc);
    }
}
