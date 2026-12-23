<?php

declare(strict_types=1);

namespace CodeSurface\Extractor\Config;

use CodeSurface\Extractor\ExtractionContext;
use CodeSurface\Extractor\Extractor;
use CodeSurface\Extractor\Support\ItemCollector;
use CodeSurface\Package\PackageTree;
use CodeSurface\Parse\Xml\XmlService;
use CodeSurface\Snapshot\ExtractorRef;
use CodeSurface\Snapshot\Key;
use CodeSurface\Snapshot\Kind;
use CodeSurface\Snapshot\Obj;
use CodeSurface\Snapshot\SourceLocation;
use CodeSurface\Snapshot\StringCap;

/**
 * System.xml sections, groups and fields (includes resolved) and config.xml defaults.
 */
final class ConfigExtractor implements Extractor
{
    public const VERSION = 1;

    private XmlService $xml;
    private PackageTree $tree;
    private ExtractionContext $context;
    /** @var list<array{key: string, attrs: array<string, mixed>, loc: SourceLocation}> */
    private array $declarations = [];

    public function id(): string
    {
        return 'config';
    }

    public function kind(): Kind
    {
        return Kind::config();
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
        $this->xml = $context->service(XmlService::class);
        $this->tree = $tree;
        $this->context = $context;
        $this->declarations = [];
        foreach ($this->xml->moduleFiles('~^etc/adminhtml/system\.xml$~') as $file) {
            $doc = $this->xml->load($file);
            if (!$doc->ok()) {
                $context->diagnostics->increment('xml_error');
                continue;
            }
            foreach (XmlService::children($doc->dom->documentElement, 'system') as $system) {
                $this->walk($system, [], $file, [$file => true]);
            }
        }
        $items = new ItemCollector(Kind::config(), new ExtractorRef($this->id(), $this->version()));
        $this->merge($items);
        $this->defaults($items);
        return $items->items();
    }

    /** @param list<string> $path @param array<string, true> $stack files being included (cycle guard) */
    private function walk(\DOMElement $node, array $path, string $file, array $stack): void
    {
        foreach (XmlService::children($node) as $el) {
            $name = $el->localName;
            if ($name === 'include') {
                $this->include($el, $path, $file, $stack);
                continue;
            }
            if (!in_array($name, ['section', 'group', 'field'], true) || !$el->hasAttribute('id')) {
                continue;
            }
            if (($name === 'section') !== ($path === [])) {
                $this->context->diagnostics->increment('misplaced_element');
                continue;
            }
            $p = [...$path, Key::segment($el->getAttribute('id'))];
            $loc = new SourceLocation($file, max(1, $el->getLineNo()));
            $showIn = [];
            foreach (['default' => 'showInDefault', 'website' => 'showInWebsite', 'store' => 'showInStore'] as $scope => $attr) {
                if (XmlService::bool($el, $attr, false)) {
                    $showIn[] = $scope;
                }
            }
            $attrs = match ($name) {
                'section' => ['tab' => self::text($el, 'tab'), 'resource' => self::text($el, 'resource'), 'show_in' => $showIn],
                'group' => ['show_in' => $showIn, 'frontend_model' => self::model($el, 'frontend_model'), 'depends' => self::depends($el)],
                'field' => [
                    'type' => XmlService::attr($el, 'type'),
                    'source_model' => self::model($el, 'source_model'),
                    'backend_model' => self::model($el, 'backend_model'),
                    'frontend_model' => self::model($el, 'frontend_model'),
                    'config_path' => self::text($el, 'config_path'),
                    'show_in' => $showIn,
                    'can_restore' => XmlService::bool($el, 'canRestore', false),
                    'depends' => self::depends($el),
                    'validate' => self::text($el, 'validate'),
                ],
            };
            $this->declarations[] = ['key' => $name . ':' . implode('/', $p), 'attrs' => $attrs, 'loc' => $loc];
            if ($name !== 'field') {
                $this->walk($el, $p, $file, $stack);
            }
        }
    }

    /** @param list<string> $path @param array<string, true> $stack */
    private function include(\DOMElement $el, array $path, string $file, array $stack): void
    {
        $ref = $el->getAttribute('path');
        if (preg_match('~^([A-Za-z0-9]+_[A-Za-z0-9]+)::(.+)$~', $ref, $m) !== 1) {
            $this->context->diagnostics->increment('include_invalid');
            return;
        }
        $module = null;
        foreach ($this->tree->metadata->modules as $mod) {
            if ($mod['name'] === $m[1]) {
                $module = $mod;
            }
        }
        if ($module === null) {
            $this->context->diagnostics->increment('include_external');
            return;
        }
        $target = ($module['path'] === '' ? '' : $module['path'] . '/') . 'etc/adminhtml/' . $m[2];
        if (!$this->tree->has($target) || isset($stack[$target])) {
            $this->context->diagnostics->increment(isset($stack[$target]) ? 'include_cycle' : 'include_missing');
            return;
        }
        $doc = $this->xml->load($target);
        if (!$doc->ok()) {
            $this->context->diagnostics->increment('xml_error');
            return;
        }
        $this->walk($doc->dom->documentElement, $path, $target, $stack + [$target => true]);
    }

    private function merge(ItemCollector $items): void
    {
        $byKey = [];
        foreach ($this->declarations as $d) {
            $byKey[$d['key']][] = $d;
        }
        foreach ($byKey as $key => $decls) {
            usort($decls, static fn (array $a, array $b): int => SourceLocation::compare($a['loc'], $b['loc']));
            $attrs = $decls[0]['attrs'];
            foreach (array_slice($decls, 1) as $d) {
                foreach ($d['attrs'] as $name => $value) {
                    if ($value === null || $value === [] || ($value instanceof Obj && $value->values === [])) {
                        continue;
                    }
                    $current = $attrs[$name];
                    $empty = $current === null || $current === [] || ($current instanceof Obj && $current->values === []);
                    if (!$empty && $current != $value) {
                        $this->context->diagnostics->increment('merge_conflict');
                    }
                    $attrs[$name] = $value;
                }
            }
            $items->set($key, $attrs, ...array_column($decls, 'loc'));
        }
    }

    private function defaults(ItemCollector $items): void
    {
        foreach ($this->xml->moduleFiles('~^etc/config\.xml$~') as $file) {
            $doc = $this->xml->load($file);
            if (!$doc->ok()) {
                $this->context->diagnostics->increment('xml_error');
                continue;
            }
            foreach (XmlService::children($doc->dom->documentElement) as $scope) {
                if ($scope->localName === 'default') {
                    $this->leaves($items, $scope, ['default'], $file);
                } elseif (in_array($scope->localName, ['websites', 'stores'], true)) {
                    foreach (XmlService::children($scope) as $code) {
                        $this->leaves($items, $code, [$scope->localName, Key::segment($code->localName)], $file);
                    }
                }
            }
        }
    }

    /** @param list<string> $path */
    private function leaves(ItemCollector $items, \DOMElement $node, array $path, string $file): void
    {
        foreach (XmlService::children($node) as $el) {
            $p = [...$path, Key::segment($el->localName)];
            if (XmlService::children($el) !== []) {
                $this->leaves($items, $el, $p, $file);
                continue;
            }
            $text = trim($el->textContent);
            $key = 'default:' . implode('/', $p);
            $loc = new SourceLocation($file, max(1, $el->getLineNo()));
            if ($items->has($key)) {
                $this->context->diagnostics->increment('duplicate_default');
                $items->replaceAttributes($key, ['value' => $text === '' ? null : StringCap::apply($text)]);
                $items->addSource($key, $loc);
                continue;
            }
            $items->set($key, ['value' => $text === '' ? null : StringCap::apply($text)], $loc);
        }
    }

    private static function text(\DOMElement $el, string $child): ?string
    {
        $c = XmlService::children($el, $child)[0] ?? null;
        $t = $c === null ? '' : trim($c->textContent);
        return $t === '' ? null : StringCap::apply($t);
    }

    private static function model(\DOMElement $el, string $name): ?string
    {
        $v = self::text($el, $name) ?? XmlService::attr($el, $name);
        return $v === null || $v === '' ? null : ltrim($v, '\\');
    }

    private static function depends(\DOMElement $el): Obj
    {
        $out = [];
        foreach (XmlService::children($el, 'depends') as $dep) {
            foreach (XmlService::children($dep, 'field') as $f) {
                $out[$f->getAttribute('id')] = StringCap::apply(trim($f->textContent));
            }
        }
        return new Obj($out);
    }
}
