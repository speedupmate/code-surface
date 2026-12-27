<?php

declare(strict_types=1);

namespace CodeSurface\Check;

use CodeSurface\Parse\Php\ClassIndex;

/**
 * What the extension meets after the upgrade: the to-versions of every package of the run, read as one. A diff compares
 * one package with itself; whether a member it lost is still there, inherited or from a trait of another package, only this
 * index can tell.
 */
final class NewVersion
{
    /** @var array<string, array{name: string, parents: list<string>, interfaces: list<string>, type: string}> lower FQCN => class */
    private array $classes = [];
    /** @var array<string, array{key: string, attributes: array<string, mixed>, package: string, place: ?array<string, mixed>}> `method|class::name`, names of classes and methods in lower case */
    private array $members = [];
    /** @var array<string, list<array{area: string, handle: string, package: string}>> layout element => where it is declared */
    private array $elements = [];
    /** @var array<string, array<string, list<string>>> area => handle => handles it includes */
    private array $updates = [];
    /** @var array<string, true> `area/Module::path` */
    private array $templates = [];
    /** @var array<string, string> `kind|key` of the kinds the rule packs fill => package */
    private array $packItems = [];

    /** @var list<string> */
    private array $packKinds;

    public function __construct()
    {
        $this->packKinds = array_keys(\CodeSurface\Pack\Packs::merge(static fn (\CodeSurface\Pack\Pack $p): array => $p->kinds()));
    }

    /** @param string|null $package the package's name in the store; a framework part has none in its snapshot */
    public function add(string $snapshotJson, ?string $package = null): void
    {
        $doc = json_decode($snapshotJson, true, 512, JSON_THROW_ON_ERROR);
        $package ??= (string) ($doc['package']['name'] ?? '');
        foreach ($doc['items'] as $i) {
            [$type, $rest] = explode(':', (string) $i['key'], 2) + [1 => ''];
            if ($i['kind'] === 'php-api') {
                if ($type === 'class') {
                    $a = $i['attributes'];
                    $this->classes[strtolower($rest)] ??= ['name' => $rest, 'parents' => [...$a['extends'], ...$a['traits']], 'interfaces' => $a['implements'] ?? [], 'type' => $a['type']];
                } elseif (in_array($type, ['method', 'const', 'case', 'property'], true)) {
                    $this->members[$type . '|' . self::memberId($type, $rest)] ??= ['key' => $i['key'], 'attributes' => $i['attributes'], 'package' => $package,
                        'place' => ChangedCode::place($package, (string) ($doc['package']['version'] ?? ''), $i['source'][0] ?? null)];
                }
            } elseif ($i['kind'] === 'layout' && $type === 'element' && preg_match('~^([^/]+)/([^/]+)/(block|container):(.+?)(?:\~\d+)?$~', $rest, $m) === 1) {
                $this->elements[$m[4]][] = ['area' => $m[1], 'handle' => $m[2], 'package' => $package];
            } elseif ($i['kind'] === 'layout' && $type === 'handle' && str_contains($rest, '/')) {
                [$area, $handle] = explode('/', $rest, 2);
                $this->updates[$area][$handle] = array_merge($this->updates[$area][$handle] ?? [], array_values(array_filter($i['attributes']['updates'] ?? [], is_string(...))));
            } elseif ($i['kind'] === 'templates' && $type === 'template') {
                $this->templates[$rest] = true;
            } elseif (in_array($i['kind'], $this->packKinds, true)) {
                $this->packItems["{$i['kind']}|{$i['key']}"] ??= $package;
            }
        }
    }

    /** The extension's own classes, so that a type of its own is known to be, say, a sub-class of the product's. */
    public function addOwn(ClassIndex $index): void
    {
        foreach ($index->all() as $c) {
            $this->classes[strtolower($c->fqcn)] ??= ['name' => $c->fqcn, 'parents' => [...($c->parent === null ? [] : [$c->parent]), ...$c->traits], 'interfaces' => $c->interfaces, 'type' => $c->type];
        }
    }

    /** @param string $key `area/Module::path` */
    public function hasTemplate(string $key): bool
    {
        return isset($this->templates[$key]);
    }

    /** The class's name as the new version writes it, null when no checked package has it. */
    public function className(string $class): ?string
    {
        return $this->classes[strtolower(ltrim($class, '\\'))]['name'] ?? null;
    }

    /**
     * The member a class has in the new version: its own, or the one of a parent, a trait or an interface.
     *
     * @return array{key: string, attributes: array<string, mixed>, package: string, place: ?array<string, mixed>}|null
     */
    public function member(string $class, string $member, string $type = 'method'): ?array
    {
        $member = self::memberName($type, $member);
        foreach ($this->line($class)['known'] as $c) {
            foreach ($type === 'const' ? ['const', 'case'] : [$type] as $t) {
                if (isset($this->members["$t|$c::$member"])) {
                    return $this->members["$t|$c::$member"];
                }
            }
        }
        return null;
    }

    /**
     * Where to look for a member of the class that the checked packages do not have, or have only as an interface's.
     *
     * @return list<string> classes in no checked package
     */
    public function needsFor(string $class, string $member): array
    {
        $now = $this->className($class) === null ? null : $this->member($class, $member);
        $declaring = $now === null ? null : strtolower(substr($now['key'], 7, (int) strrpos($now['key'], '::') - 7));
        return $this->className($class) !== null && ($now === null || (($this->classes[$declaring]['type'] ?? '') === 'interface' && $declaring !== strtolower(ltrim($class, '\\'))))
            ? $this->missing($class) : [];
    }

    /** Parents, traits and interfaces of the class (itself included) that no checked package has. @return list<string> */
    public function missing(string $class): array
    {
        return array_values(array_filter($this->line($class)['unknown'], static fn (string $c): bool => ChainIndex::generatedBase($c) === null && !self::builtin($c)));
    }

    public function isInterface(string $class): bool
    {
        return ($this->classes[strtolower(ltrim($class, '\\'))]['type'] ?? null) === 'interface';
    }

    /** Whether $class is $ancestor or a sub-type of it; null when a part of its line is not known. */
    public function isA(string $class, string $ancestor): ?bool
    {
        [$class, $ancestor] = [strtolower(ltrim($class, '\\')), strtolower(ltrim($ancestor, '\\'))];
        if ($class === $ancestor) {
            return true;
        }
        $line = $this->line($class);
        if (in_array($ancestor, $line['known'], true)) {
            return true;
        }
        $open = false;
        foreach ($line['unknown'] as $c) {
            if (strtolower($c) === $ancestor || (self::builtin($c) && self::builtin($ancestor) && is_a($c, $ancestor, true))) {
                return true;
            }
            $open = $open || !self::builtin($c);
        }
        return $open ? null : false;
    }

    /** @return list<array{area: string, handle: string, package: string}> */
    public function element(string $name): array
    {
        return $this->elements[$name] ?? [];
    }

    /**
     * Whether a layout file for these handles can meet what another handle declares: Magento loads `default` on every page, the
     * handles a handle includes, and handles that add to a page's name (`catalog_product_view_type_simple`).
     *
     * @param list<string> $handles
     */
    public function samePage(string $area, array $handles, string $other): bool
    {
        // a theme's variant of a handle is loaded with it: `hyva_customer_account_login`, `default_hyva`
        $plain = static fn (string $h): string => (string) preg_replace('~^[a-z]+_(?=[a-z]+_[a-z]+_[a-z]+)~', '', $h);
        $near = static fn (string $a, string $b): bool => str_starts_with("{$a}_", "{$b}_") || str_starts_with("{$b}_", "{$a}_");
        $closure = function (string $h) use ($area): array {
            $all = [];
            for ($queue = [$h]; $queue !== [];) {
                $h = (string) array_shift($queue);
                if (!isset($all[$h])) {
                    $all[$h] = true;
                    array_push($queue, ...$this->updates[$area][$h] ?? [], ...$this->updates['base'][$h] ?? []);
                }
            }
            return array_map(strval(...), array_keys($all));
        };
        $meets = static function (array $page, string $handle) use ($near, $plain): bool {
            foreach ($page as $h) {
                if ($near($h, $handle) || $near($plain($h), $handle) || $near($h, $plain($handle)) || $near($plain($h), $plain($handle))) {
                    return true;
                }
            }
            return false;
        };
        if (str_starts_with("{$other}_", 'default_')) {
            return true;
        }
        foreach ($handles as $handle) {
            if (str_starts_with("{$handle}_", 'default_') || $meets($closure($handle), $other) || $meets($closure($other), $handle)) {
                return true;
            }
        }
        // both may be parts of one page
        foreach (array_keys($this->updates[$area] ?? []) as $page) {
            $parts = $closure((string) $page);
            if (count($parts) > 1 && $meets($parts, $other) && array_filter($handles, static fn (string $h): bool => $meets($parts, $h)) !== []) {
                return true;
            }
        }
        return false;
    }

    /** @return list<string> keys of a rule pack's kind that match the pattern */
    public function packKeys(string $kind, string $pattern): array
    {
        $out = [];
        foreach (array_keys($this->packItems) as $id) {
            if (str_starts_with($id, "$kind|") && preg_match($pattern, $key = substr($id, strlen($kind) + 1)) === 1) {
                $out[] = $key;
            }
        }
        return $out;
    }

    /** @return array{known: list<string>, unknown: list<string>} the class and everything it is built on, nearest first; interfaces last */
    private function line(string $class): array
    {
        $seen = [];
        $out = ['known' => [], 'unknown' => []];
        $interfaces = [];
        for ($queue = [ltrim($class, '\\')]; $queue !== [] || $interfaces !== [];) {
            $c = ltrim((string) ($queue !== [] ? array_shift($queue) : array_shift($interfaces)), '\\');
            $lc = strtolower($c);
            if (isset($seen[$lc])) {
                continue;
            }
            $seen[$lc] = true;
            $info = $this->classes[$lc] ?? null;
            if ($info === null) {
                $out['unknown'][] = $c;
                continue;
            }
            $out['known'][] = $lc;
            array_push($queue, ...$info['parents']);
            array_push($interfaces, ...$info['interfaces']);
        }
        return $out;
    }

    private static function memberId(string $type, string $member): string
    {
        [$class, $name] = explode('::', $member, 2) + [1 => ''];
        return strtolower($class) . '::' . self::memberName($type, ltrim($name, '$'));
    }

    /** PHP ignores the case of method names, not that of constants and properties. */
    private static function memberName(string $type, string $name): string
    {
        return $type === 'method' ? strtolower($name) : $name;
    }

    private static function builtin(string $class): bool
    {
        return (class_exists($class, false) || interface_exists($class, false)) && (new \ReflectionClass($class))->isInternal();
    }
}
