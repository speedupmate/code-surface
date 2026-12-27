<?php

declare(strict_types=1);

namespace CodeSurface\Check;

use CodeSurface\Diff\Usage as UsageType;
use CodeSurface\Snapshot\Obj;

/**
 * A reference from an extension to an item of a package surface. `key` may be raw (unresolved)
 * until the checker resolves it against snapshots.
 */
final class Usage
{
    public const HOWS = ['extends', 'implements', 'overrides-method', 'plugin', 'preference', 'di-type', 'di-argument', 'di-object', 'virtual-type',
        'new', 'static-call', 'const', 'class-ref', 'type-hint', 'instance-call', 'inherited-call', 'inherited-property', 'observer', 'layout-handle',
        'layout-reference', 'layout-template', 'template-override', 'layout-class', 'layout-argument', 'layout-update', 'template-id', 'browser-listen',
        'browser-dispatch', 'js-api', 'config-path', 'system-xml', 'chained-call', 'url-route', 'routes-xml', 'db-table', 'db-column',
        'config-method', 'acl-resource', 'cron-job', 'webapi-route', 'graphql-type', 'graphql-field', 'queue-topic'];

    public function __construct(
        public readonly string $package,
        public readonly string $kind,
        public readonly string $key,
        public readonly UsageType $usage,
        public readonly string $file,
        public readonly int $line,
        public readonly string $how,
        /** the class the extension names, whose member this is; the key names the class that declares it */
        public readonly ?string $receiver = null,
        /** @var array<string, mixed>|null the extension's own method that overrides or implements this one, as a php-api item's attributes */
        public readonly ?array $own = null,
        /** @var array<string, array<string, mixed>> the plugin's methods for this one: beforeX, aroundX, afterX => attributes */
        public readonly array $plugin = [],
        /** @var array{args?: ?int, result?: bool, written?: bool}|null for a call: the number of arguments, and whether the result is used */
        public readonly ?array $call = null,
        /** @var array{area: string, handles: list<string>}|null for a layout reference: the area and handles of its file */
        public readonly ?array $layout = null,
    ) {
        if (!in_array($how, self::HOWS, true) && !isset(\CodeSurface\Pack\Packs::merge(static fn (\CodeSurface\Pack\Pack $p): array => $p->hows())[$how])) {
            throw new \InvalidArgumentException("Unknown usage how '$how'");
        }
    }

    public function toObj(): Obj
    {
        return new Obj(['file' => $this->file, 'how' => $this->how, 'key' => $this->key, 'kind' => $this->kind, 'line' => $this->line, 'package' => $this->package, 'usage' => $this->usage->value]);
    }

    public function id(): string
    {
        return implode("\0", [$this->package, $this->kind, $this->key, $this->usage->value, $this->file, $this->line, $this->how]);
    }
}
