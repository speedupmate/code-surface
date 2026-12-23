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
        'new', 'static-call', 'const', 'class-ref', 'type-hint', 'instance-call', 'inherited-call', 'observer', 'layout-handle',
        'layout-reference', 'layout-template', 'template-override', 'layout-class', 'layout-argument', 'layout-update', 'template-id', 'browser-listen',
        'browser-dispatch', 'js-api', 'config-path', 'system-xml', 'chained-call', 'url-route', 'routes-xml'];

    public function __construct(
        public readonly string $package,
        public readonly string $kind,
        public readonly string $key,
        public readonly UsageType $usage,
        public readonly string $file,
        public readonly int $line,
        public readonly string $how,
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
