<?php

declare(strict_types=1);

namespace CodeSurface\Check;

use CodeSurface\Pack\Pack;
use CodeSurface\Pack\Packs;

/**
 * Explains the usages no checked package resolved: each gets a group, so "746 unmatched" reads as
 * "566 Magento core, 102 own, …". Groups:
 *
 * - `hyva-unchecked:<package>`: resolves against a snapshot of a Hyvä package this run did not check
 * - `structural`: names a class of a checked package (or its namespace) but did not resolve: a matching gap;
 *   CheckService gives each a reason and moves chains that stop at a value without a static type to `mixed-return`
 * - `own`: the extension's own classes, generated factories/proxies of them, own templates, events it both sends and receives
 * - `magento-core`, `php`, `js-library` (Alpine events and those a rule pack names), `route` (URL routes), `vendor:<namespace or module>`
 * - `name:<kind>`: events, handles, config paths, browser events, JS paths whose origin is unknown
 */
final class UnmatchedClassifier
{
    public const CLASS_HOWS = ['extends', 'implements', 'plugin', 'inherited-call', 'inherited-property', 'static-call', 'instance-call', 'const', 'new', 'type-hint', 'class-ref', 'preference', 'di-type', 'di-object', 'virtual-type', 'layout-class', 'layout-argument', 'di-argument', 'chained-call', 'config-method'];
    private const SPECIAL = ['self', 'static', 'parent', 'array', 'string', 'int', 'bool', 'float', 'mixed', 'void', 'null', 'callable', 'iterable', 'object', 'never', 'false', 'true'];

    /** @var array<string, true> */
    private array $ownEvents = [];
    /** @var array<string, true> names of the extension's own virtual types */
    private array $ownVirtualTypes = [];
    /** @var array<string, array{}|array{channel: string, sends: bool}> usage names of the rule packs */
    private readonly array $packHows;

    /**
     * @param list<string> $ownNamespaces PSR-4 prefixes of the extension (with trailing backslash)
     * @param list<string> $ownModules Magento module names of the extension
     * @param array<string, true> $checkedClasses lower-case FQCNs of the checked packages' from/to snapshots
     * @param list<string> $checkedNamespaces namespace prefixes of the checked packages (with trailing backslash)
     * @param list<RawUsage> $allRaws every usage of the extension (to find events it both sends and receives)
     */
    public function __construct(
        private readonly array $ownNamespaces,
        private readonly array $ownModules,
        private readonly array $checkedClasses,
        private readonly array $checkedNamespaces,
        array $allRaws,
    ) {
        $this->packHows = Packs::merge(static fn (Pack $p): array => $p->hows());
        $sent = [];
        $received = [];
        foreach ($allRaws as $r) {
            if ($r->how === 'virtual-type') {
                $this->ownVirtualTypes[(string) ($r->extra['name'] ?? '')] = true;
            }
            $ev = match ($r->how) {
                'browser-dispatch', 'browser-listen' => 'browser:' . $r->target,
                default => $this->packEvent($r),
            };
            if ($ev === null) {
                continue;
            }
            if ($r->how === 'browser-dispatch' || ($this->packHows[$r->how]['sends'] ?? false)) {
                $sent[$ev] = true;
            } else {
                $received[$ev] = true;
            }
        }
        $this->ownEvents = array_intersect_key($sent, $received);
    }

    public function group(RawUsage $r): string
    {
        if (in_array($r->how, self::CLASS_HOWS, true)) {
            return isset($this->ownVirtualTypes[self::targetClass($r)]) ? 'own' : $this->classGroup(self::targetClass($r));
        }
        $t = $r->target;
        return match ($r->how) {
            'template-id', 'layout-template', 'template-override' => $this->moduleGroup(str_contains($t, '::') ? explode('::', $t)[0] : ''),
            'browser-listen', 'browser-dispatch' => self::isLibraryEvent($t) ? 'js-library'
                : (isset($this->ownEvents['browser:' . $t]) ? 'own' : 'name:browser-event'),
            'config-path' => !empty($r->extra['url']) ? 'route' : 'name:config-path',
            'observer' => 'name:event',
            'acl-resource' => $this->moduleGroup(explode('::', $t)[0]),
            // an entry served by a class of the extension is its own
            'cron-job', 'webapi-route', 'graphql-field' => ($c = (string) ($r->extra['class'] ?? '')) !== '' && $this->classGroup($c) === 'own' ? 'own' : 'name:' . $r->how,
            'routes-xml' => array_diff((array) ($r->extra['modules'] ?? []), $this->ownModules) === [] ? 'own' : 'name:route',
            'layout-handle', 'layout-update', 'layout-reference' => 'name:layout',
            default => ($ev = $this->packEvent($r)) === null ? 'name:' . $r->how
                : (isset($this->ownEvents[$ev]) ? 'own' : "name:{$this->packHows[$r->how]['channel']}-event"),
        };
    }

    /** `<channel>:<event>` of a rule pack's event usage, else null */
    private function packEvent(RawUsage $r): ?string
    {
        $channel = $this->packHows[$r->how]['channel'] ?? null;
        return $channel === null ? null : "$channel:" . (string) ($r->extra['event'] ?? '');
    }

    private static function isLibraryEvent(string $event): bool
    {
        foreach (['alpine:', ...Packs::merge(static fn (Pack $p): array => $p->libraryEvents())] as $start) {
            if (str_starts_with($event, $start)) {
                return true;
            }
        }
        return false;
    }

    public static function targetClass(RawUsage $r): string
    {
        $t = $r->how === 'di-argument' ? explode('/', $r->target)[0] : $r->target;
        return ltrim(explode('::', $t)[0], '\\');
    }

    private function classGroup(string $c): string
    {
        if (in_array(strtolower($c), self::SPECIAL, true) || self::isBuiltin($c)) {
            return 'php';
        }
        $base = preg_replace('~(Factory|\\\\Proxy|\\\\Interceptor)$~', '', $c) ?? $c;
        foreach ($this->ownNamespaces as $ns) {
            if (str_starts_with($c, $ns) || str_starts_with($base, $ns)) {
                return 'own';
            }
        }
        if (isset($this->checkedClasses[strtolower($c)]) || isset($this->checkedClasses[strtolower($base)])) {
            return 'structural';
        }
        foreach ($this->checkedNamespaces as $ns) {
            if (str_starts_with($c, $ns)) {
                return 'structural';
            }
        }
        if (str_starts_with($c, 'Magento\\')) {
            return 'magento-core';
        }
        $parts = explode('\\', $c);
        if (count($parts) === 1) {
            return 'vendor:(global)';
        }
        return 'vendor:' . (count($parts) > 2 && in_array($parts[0], Packs::merge(static fn (Pack $p): array => $p->vendorNamespaces()), true) ? $parts[0] . '\\' . $parts[1] : $parts[0]);
    }

    private function moduleGroup(string $module): string
    {
        if ($module === '' || in_array($module, $this->ownModules, true)) {
            return 'own';
        }
        return str_starts_with($module, 'Magento_') ? 'magento-core' : 'vendor:' . $module;
    }

    private static function isBuiltin(string $c): bool
    {
        foreach (['class_exists', 'interface_exists', 'trait_exists', 'enum_exists'] as $f) {
            if ($f($c, false)) {
                return (new \ReflectionClass($c))->isInternal();
            }
        }
        return false;
    }
}
