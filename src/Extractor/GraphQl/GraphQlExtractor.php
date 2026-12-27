<?php

declare(strict_types=1);

namespace CodeSurface\Extractor\GraphQl;

use CodeSurface\Extractor\ExtractionContext;
use CodeSurface\Extractor\Extractor;
use CodeSurface\Extractor\Support\ItemCollector;
use CodeSurface\Package\PackageTree;
use CodeSurface\Parse\GraphQl\SchemaError;
use CodeSurface\Parse\GraphQl\SchemaParser;
use CodeSurface\Parse\Xml\XmlService;
use CodeSurface\Snapshot\ExtractorRef;
use CodeSurface\Snapshot\Kind;
use CodeSurface\Snapshot\SourceLocation;
use CodeSurface\Snapshot\StringCap;

/**
 * `graphql`: what a module adds in `etc/schema.graphqls`: `type:<Name>`, `field:<Type>/<field>` (queries are fields of `Query`,
 * mutations of `Mutation`) and `value:<Enum>/<VALUE>`. Several modules can declare parts of one type.
 */
final class GraphQlExtractor implements Extractor
{
    public const VERSION = 1;
    public const FILES = '~^etc/(?:graphql/)?schema\.graphqls$~';

    public function id(): string
    {
        return 'graphql';
    }

    public function kind(): Kind
    {
        return Kind::from('graphql');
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
        $items = new ItemCollector($this->kind(), new ExtractorRef($this->id(), $this->version()));
        $set = static function (string $key, array $attributes, SourceLocation $place) use ($items): void {
            if (!$items->has($key)) {
                $items->set($key, $attributes, $place);
                return;
            }
            $items->replaceAttributes($key, array_replace((array) $items->attributes($key), array_filter($attributes, static fn (mixed $v): bool => $v !== null && $v !== [])));
            $items->addSource($key, $place);
        };
        foreach ($context->service(XmlService::class)->moduleFiles(self::FILES) as $file) {
            try {
                $types = (new SchemaParser())->parse($tree->read($file));
            } catch (SchemaError) {
                $context->diagnostics->increment('graphql_error');
                continue;
            }
            foreach ($types as $t) {
                $set("type:{$t['name']}", ['deprecated' => self::deprecated($t['directives']), 'implements' => $t['implements'], 'members' => $t['members'],
                    'resolver' => self::class($t['directives'], 'typeResolver') ?? self::class($t['directives'], 'implementation'), 'type' => $t['kind']], new SourceLocation($file, $t['line']));
                foreach ($t['fields'] as $f) {
                    $place = new SourceLocation($file, $f['line']);
                    if ($t['kind'] === 'enum') {
                        $set("value:{$t['name']}/{$f['name']}", ['deprecated' => self::deprecated($f['directives'])], $place);
                        continue;
                    }
                    $args = array_map(static fn (array $a): string => StringCap::apply("{$a['name']}: {$a['type']}" . ($a['default'] === null ? '' : " = {$a['default']}")), $f['args']);
                    $set("field:{$t['name']}/{$f['name']}", ['args' => $args, 'cache_identity' => self::class($f['directives'], 'cache', 'cacheIdentity'), 'default' => $f['default'] === null ? null : StringCap::apply($f['default']),
                        'deprecated' => self::deprecated($f['directives']), 'resolver' => self::class($f['directives'], 'resolver'), 'type' => $f['type']], $place);
                }
            }
        }
        return $items->items();
    }

    /** @param array<string, array<string, string>> $directives */
    public static function class(array $directives, string $directive, string $argument = 'class'): ?string
    {
        $c = ltrim(trim($directives[$directive][$argument] ?? ''), '\\');
        return $c === '' ? null : StringCap::apply($c);
    }

    /** @param array<string, array<string, string>> $directives */
    private static function deprecated(array $directives): ?string
    {
        $reason = trim($directives['deprecated']['reason'] ?? '');
        return !isset($directives['deprecated']) ? null : ($reason === '' ? 'no reason given' : StringCap::apply($reason));
    }
}
