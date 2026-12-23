<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Support;

use CodeSurface\Snapshot\CanonicalJson;
use CodeSurface\Snapshot\Obj;

/** Minimal surface.json documents for differ tests (only the fields the differ reads). */
final class SnapshotJson
{
    /**
     * @param list<array{0: string, 1: string, 2: array<string, mixed>, 3?: string, 4?: int}> $items kind, key, attributes, path, line
     * @param array<string, string> $requires
     * @param array<string, array<string, int>> $diagnostics
     */
    public static function make(string $version, array $items, array $requires = [], int $builder = 2, string $package = 'acme/demo', array $diagnostics = []): string
    {
        return CanonicalJson::encode(new Obj([
            'builder_version' => $builder,
            'diagnostics' => new Obj(array_map(static fn (array $d): Obj => new Obj($d), $diagnostics)),
            'items' => array_map(static fn (array $i): Obj => new Obj([
                'attributes' => new Obj($i[2]),
                'extractor' => new Obj(['id' => $i[0], 'version' => 1]),
                'key' => $i[1],
                'kind' => $i[0],
                'source' => [new Obj(['line' => $i[4] ?? 1, 'path' => $i[3] ?? 'src/x.php'])],
            ]), $items),
            'package' => new Obj(['modules' => [], 'name' => $package, 'requires' => new Obj($requires), 'type' => 'library', 'version' => $version]),
        ]));
    }

    /** @return array<string, mixed> */
    public static function method(array $params = [], ?string $return = 'void', string $visibility = 'public'): array
    {
        return ['abstract' => false, 'api' => false, 'by_ref_return' => false, 'deprecated' => null, 'final' => false, 'params' => $params, 'doc_return_type' => null, 'magic' => false, 'php_attributes' => [], 'return_type' => $return, 'static' => false, 'visibility' => $visibility];
    }

    /** @return Obj */
    public static function param(string $name, ?string $type = null, ?string $default = null, ?string $promoted = null): Obj
    {
        return new Obj(['by_ref' => false, 'default' => $default, 'name' => $name, 'promoted' => $promoted, 'type' => $type, 'variadic' => false]);
    }

    /** @return array<string, mixed> */
    public static function klass(array $extends = [], string $type = 'class', array $implements = []): array
    {
        return ['abstract' => false, 'api' => false, 'deprecated' => null, 'enum_backing' => null, 'extends' => $extends, 'final' => false, 'implements' => $implements, 'php_attributes' => [], 'readonly' => false, 'traits' => [], 'type' => $type];
    }
}
