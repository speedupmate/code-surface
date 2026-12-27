<?php

declare(strict_types=1);

namespace CodeSurface\Extractor\DbSchema;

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
 * `db-schema`: what a package declares in `etc/db_schema.xml`. A table can be declared by several modules, each with its own
 * part: `creates` says whether this package has the table's primary key, so it creates the table and does not only extend it.
 */
final class DbSchemaExtractor implements Extractor
{
    public const VERSION = 1;
    private const XSI = 'http://www.w3.org/2001/XMLSchema-instance';

    public function id(): string
    {
        return 'db-schema';
    }

    public function kind(): Kind
    {
        return Kind::from('db-schema');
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
        /** @var array<string, array{attributes: array<string, mixed>, sources: list<SourceLocation>}> $found a later file completes an earlier one */
        $found = [];
        foreach ($xml->moduleFiles('~^etc/db_schema\.xml$~') as $file) {
            $doc = $xml->load($file);
            if (!$doc->ok()) {
                $context->diagnostics->increment('xml_error');
                continue;
            }
            foreach (XmlService::children($doc->dom->documentElement, 'table') as $table) {
                $name = trim($table->getAttribute('name'));
                if ($name === '') {
                    $context->diagnostics->increment('table_without_name');
                    continue;
                }
                foreach ([["table:" . Key::segment($name), self::table($table), $table], ...self::parts($table, Key::segment($name))] as [$key, $attributes, $el]) {
                    foreach ($attributes as $a => $v) {
                        $found[$key]['attributes'][$a] = $a === 'creates' ? $v || ($found[$key]['attributes'][$a] ?? false) : $v ?? $found[$key]['attributes'][$a] ?? null;
                    }
                    $found[$key]['sources'][] = new SourceLocation($file, max(1, $el->getLineNo()));
                }
            }
        }
        $items = new ItemCollector(Kind::from('db-schema'), new ExtractorRef($this->id(), $this->version()));
        foreach ($found as $key => $f) {
            $items->set($key, $f['attributes'], array_shift($f['sources']));
            foreach ($f['sources'] as $source) {
                $items->addSource($key, $source);
            }
        }
        return $items->items();
    }

    /** Whether the declaration has the table's primary key. */
    public static function creates(\DOMElement $table): bool
    {
        foreach (XmlService::children($table, 'constraint') as $c) {
            if (self::type($c) === 'primary' && XmlService::bool($c, 'disabled', false) === false) {
                return true;
            }
        }
        return false;
    }

    /** @return array<string, mixed> */
    private static function table(\DOMElement $t): array
    {
        return ['comment' => self::text($t, 'comment'), 'creates' => self::creates($t), 'disabled' => XmlService::bool($t, 'disabled', null),
            'engine' => self::text($t, 'engine'), 'on_create' => self::text($t, 'onCreate'), 'resource' => self::text($t, 'resource')];
    }

    /** @return list<array{0: string, 1: array<string, mixed>, 2: \DOMElement}> */
    private static function parts(\DOMElement $table, string $name): array
    {
        $out = [];
        $columns = static fn (\DOMElement $el): array => array_map(static fn (\DOMElement $c): string => $c->getAttribute('name'), XmlService::children($el, 'column'));
        foreach (XmlService::children($table) as $el) {
            $id = Key::segment(trim($el->getAttribute($el->localName === 'column' ? 'name' : 'referenceId')));
            if ($id === '') {
                continue;
            }
            $disabled = XmlService::bool($el, 'disabled', null);
            if ($el->localName === 'column') {
                // left out means the default, so writing it out later is no change; a part that only disables the column says nothing about it
                $flag = static fn (string $name, bool $default): ?bool => XmlService::bool($el, $name, $disabled === true ? null : $default);
                $size = self::text($el, 'length') ?? self::text($el, 'precision') ?? self::text($el, 'padding');
                $scale = self::text($el, 'scale');
                $out[] = ["column:$name/$id", ['comment' => self::text($el, 'comment'), 'default' => self::text($el, 'default'), 'disabled' => $disabled, 'identity' => $flag('identity', false),
                    'nullable' => $flag('nullable', true), 'on_create' => self::text($el, 'onCreate'), 'on_update' => $flag('on_update', false),
                    'size' => $size === null ? null : $size . ($scale === null ? '' : ",$scale"), 'type' => self::type($el), 'unsigned' => $flag('unsigned', false)], $el];
            } elseif ($el->localName === 'constraint') {
                $to = self::text($el, 'referenceTable');
                $out[] = ["constraint:$name/$id", ['columns' => self::text($el, 'column') === null ? $columns($el) : [self::text($el, 'column')], 'disabled' => $disabled, 'on_delete' => self::text($el, 'onDelete'),
                    'references' => $to === null ? null : $to . '/' . self::text($el, 'referenceColumn'), 'type' => self::type($el)], $el];
            } elseif ($el->localName === 'index') {
                $out[] = ["index:$name/$id", ['columns' => $columns($el), 'disabled' => $disabled, 'type' => self::text($el, 'indexType') ?? ($disabled === true ? null : 'btree')], $el];
            }
        }
        return $out;
    }

    private static function type(\DOMElement $el): ?string
    {
        return $el->getAttributeNS(self::XSI, 'type') ?: null;
    }

    private static function text(\DOMElement $el, string $name): ?string
    {
        $v = XmlService::attr($el, $name);
        return $v === null ? null : (string) StringCap::apply($v);
    }
}
