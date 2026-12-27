<?php

declare(strict_types=1);

namespace CodeSurface\Check;

use CodeSurface\Diff\Usage as U;

/**
 * Resolves raw usages against a package's from/to snapshots and joins them to a diff.
 */
final class Checker
{
    /** @var array<string, true> kind|key of from ∪ to */
    private array $keys = [];
    /** @var array<string, array{extends: list<string>, traits: list<string>, type: string}> lower FQCN => class info */
    private array $classes = [];
    /** @var array<string, string> lower FQCN => FQCN as in keys */
    private array $names = [];
    /** @var array<string, list<string>> method key => return types seen in from/to */
    private array $returns = [];
    /** @var array<string, array<string, true>> constructor key => parameter names seen in from/to */
    private array $ctorParams = [];

    /** @var array<string, true> kind|key of the items the diff lists as removed */
    private array $removed = [];

    /** @var array<string, string> template key => content hash in the to-version */
    private array $newTemplates = [];
    /** @var array<string, true> overridden templates that are the new original already */
    private array $upToDate = [];

    /** @var array<string, string> kind|key => what the to-version's @deprecated says */
    private array $deprecated = [];
    /** @var array<string, true> kind|key of the items the from-version marks as deprecated already */
    private array $deprecatedBefore = [];

    /** @var array<string, string> kind that lists members of PHP classes besides php-api => its item type for the class */
    private array $classKinds = [];

    /** @var ChainIndex call chains: this package's snapshots, or the run's merged index */
    private ChainIndex $chain;

    /**
     * @param array<int, RawUsage> $raws
     * @param ChainIndex|null $chain merged index of every package of the run; default: this package's snapshots
     * @param NewVersion|null $new to-versions of every package of the run; default: this package's
     * @return array{findings: list<Finding>, usages: int, unmatched: int, notes: list<array<string, mixed>>, resolved: list<Usage>, matched: array<int, true>, deprecated: list<DeprecatedUse>}
     */
    public function check(string $package, array $raws, string $fromSnapshot, string $toSnapshot, string $diffJson, ?ChainIndex $chain = null, ?NewVersion $new = null): array
    {
        if ($new === null) {
            $new = new NewVersion();
            $new->add($toSnapshot, $package);
        }
        if ($chain === null) {
            $chain = new ChainIndex();
            $chain->add($fromSnapshot);
            $chain->add($toSnapshot);
        }
        $this->chain = $chain;
        $this->classKinds = \CodeSurface\Pack\Packs::merge(static fn (\CodeSurface\Pack\Pack $p): array => $p->classKinds());
        $this->keys = [];
        $this->classes = [];
        $this->names = [];
        $this->returns = [];
        $this->ctorParams = [];
        $this->newTemplates = [];
        $this->upToDate = [];
        $this->deprecated = [];
        $this->deprecatedBefore = [];
        foreach ([$fromSnapshot, $toSnapshot] as $end => $json) {
            foreach (json_decode($json, true, 512, JSON_THROW_ON_ERROR)['items'] as $i) {
                $this->keys["{$i['kind']}|{$i['key']}"] = true;
                if (isset($i['attributes']['deprecated'])) {
                    if ($end === 0) {
                        $this->deprecatedBefore["{$i['kind']}|{$i['key']}"] = true;
                    } else {
                        $this->deprecated["{$i['kind']}|{$i['key']}"] = (string) $i['attributes']['deprecated'];
                    }
                }
                if ($end === 1 && $i['kind'] === 'templates') {
                    $this->newTemplates[$i['key']] = (string) ($i['attributes']['content_hash'] ?? '');
                }
                if (str_starts_with($i['key'], 'method:')) {
                    // a native return type, else the docblock @return (php-api 3)
                    $ret = $i['attributes']['return_type'] ?? null;
                    $ret = is_array($ret) ? implode('|', array_filter($ret, 'is_string')) : $ret;
                    $ret = is_string($ret) ? $ret : ($i['attributes']['doc_return_type'] ?? null);
                    if (is_string($ret)) {
                        $this->returns[$i['key']][] = $ret;
                    }
                }
                if (str_ends_with($i['key'], '::__construct')) {
                    foreach ($i['attributes']['params'] ?? [] as $p) {
                        $this->ctorParams[$i['key']][$p['name']] = true;
                    }
                }
                if ($i['kind'] === 'php-api' && str_starts_with($i['key'], 'class:')) {
                    $fq = substr($i['key'], 6);
                    $this->names[strtolower($fq)] ??= $fq; // a class renamed in case only: the name the extension uses
                    $this->classes[strtolower($fq)] ??= ['extends' => $i['attributes']['extends'], 'traits' => $i['attributes']['traits'], 'type' => $i['attributes']['type'], 'implements' => $i['attributes']['implements'] ?? []];
                }
            }
        }
        $diff = json_decode($diffJson, true, 512, JSON_THROW_ON_ERROR);
        $items = [];
        foreach ($diff['items'] as $i) {
            $items["{$i['kind']}|{$i['key']}"] = $i;
        }
        $this->removed = array_map(static fn (array $i): bool => true, array_filter($items, static fn (array $i): bool => $i['change'] === 'removed'));
        $usages = [];
        $unmatched = 0;
        $matched = [];
        foreach ($raws as $n => $raw) {
            $keyed = $this->resolve($package, $raw);
            if ($keyed === []) {
                $unmatched++;
            } else {
                $matched[$n] = true;
            }
            foreach ($keyed as $u) {
                $usages[$u->id()] = $u;
            }
        }
        $findings = [];
        $rating = new UsageRating(new CallerAwareRating(fn (string $class, string $ancestor): ?bool => $this->isA($class, $ancestor)), $new);
        foreach ($usages as $u) {
            $id = "{$u->kind}|{$u->key}";
            if ($u->how === 'template-override' && isset($this->upToDate[$u->key])) {
                continue;
            }
            if (isset($items[$id]) && $items[$id]['rules'] === ['php-api.member.doc-changed']) {
                continue; // a comment: no use of the member can notice
            }
            if (isset($items[$id])) {
                [$severity, $reason] = $rating->rate($items[$id], $u);
                $findings[$id . "\0" . $u->id()] = new Finding($u, $items[$id], 'key', $reason === null ? null : $severity, $reason);
                continue;
            }
            if (preg_match('~^(method|const|case|property):(.+)::~', $u->key, $m) === 1) {
                $cid = 'php-api|class:' . $m[2];
                if (isset($items[$cid]) && $items[$cid]['change'] === 'removed') {
                    $findings[$cid . "\0" . $u->id()] = new Finding($u, $items[$cid], 'class-removed');
                }
            }
        }
        return ['findings' => array_values($findings), 'usages' => count($usages), 'unmatched' => $unmatched, 'notes' => $this->notes($diff, array_values($usages)), 'resolved' => array_values($usages), 'matched' => $matched, 'deprecated' => $this->deprecatedUses($usages)];
    }

    /** @param array<string, Usage> $usages @return list<DeprecatedUse> sorted by kind and key */
    private function deprecatedUses(array $usages): array
    {
        $out = [];
        foreach ($usages as $u) {
            $id = "{$u->kind}|{$u->key}";
            if (isset($this->deprecated[$id])) {
                $out[$id] ??= new DeprecatedUse($u->kind, $u->key, $this->deprecated[$id], !isset($this->deprecatedBefore[$id]));
                $out[$id]->usages[$u->id()] = $u;
            }
        }
        ksort($out, SORT_STRING);
        return array_values($out);
    }

    /** @return list<Usage> */
    private function resolve(string $package, RawUsage $r): array
    {
        $out = [];
        $emit = function (string $kind, string $key, ?U $usage = null, ?string $how = null, ?string $receiver = null, ?string $method = null) use (&$out, $package, $r): void {
            if (isset($this->keys["$kind|$key"])) {
                $out[] = new Usage($package, $kind, $key, $usage ?? $r->usage, $r->file, $r->line, $how ?? $r->how, $receiver,
                    $method === null ? null : ($r->extra['signatures'][strtolower($method)] ?? null), $method === null ? [] : ($r->extra['listeners'][$method] ?? []),
                    array_key_exists('args', $r->extra) ? ['args' => $r->extra['args'], 'result' => $r->extra['result']] : (isset($r->extra['written']) ? ['written' => $r->extra['written']] : null),
                    isset($r->extra['handles']) ? ['area' => $r->extra['area'], 'handles' => $r->extra['handles']] : null);
            }
        };
        $class = fn (string $c): string => $this->names[strtolower(ltrim($c, '\\'))] ?? ltrim($c, '\\');
        // Magento-generated XFactory / X\Proxy / X\Interceptor of a package class X stand for X
        $generated = function (string $c): ?string {
            $c = ltrim($c, '\\');
            if (isset($this->names[strtolower($c)])) {
                return null;
            }
            // extension attributes (extension_attributes.xml): CartExtensionInterface / CartExtension → CartInterface
            if (preg_match('~^(.+?)Extension(Interface)?$~', $c, $x) === 1 && isset($this->names[strtolower($x[1] . 'Interface')])) {
                return $this->names[strtolower($x[1] . 'Interface')];
            }
            if (preg_match('~^(.+?)(Factory|\\\\Proxy|\\\\Interceptor)$~', $c, $g) !== 1) {
                return null;
            }
            return $this->names[strtolower($g[1])] ?? null;
        };
        switch ($r->how) {
            case 'extends':
            case 'implements':
            case 'plugin':
                $c = $class($r->target);
                $emit('php-api', "class:$c");
                foreach ($this->classKinds as $kind => $type) {
                    $emit($kind, "$type:$c");
                }
                foreach ($r->extra['methods'] ?? [] as $m) {
                    foreach ($this->member($c, $m, 'method') as $k) {
                        $emit('php-api', $k, U::Override, 'overrides-method', $c, $m);
                        foreach ($this->classKinds as $kind => $_) {
                            $emit($kind, $k, U::Override, 'overrides-method');
                        }
                    }
                }
                if ($r->how === 'implements') {
                    foreach (array_keys($this->keys) as $id) {
                        if (str_starts_with($id, "php-api|method:$c::")) {
                            $emit('php-api', substr($id, 8), U::Override, 'implements', $c, substr($id, (int) strrpos($id, '::') + 2));
                        }
                    }
                }
                break;
            case 'inherited-call':
            case 'static-call':
            case 'instance-call':
            case 'const':
            case 'config-method':
                [$c, $m] = explode('::', $r->target, 2) + [1 => ''];
                if (($base = $generated($c)) !== null && $r->how !== 'const') {
                    // $xFactory->create() builds an X: its constructor is what the call depends on
                    $emit('php-api', "class:$base");
                    if (strtolower($m) === 'create') {
                        foreach ($this->member($base, '__construct', 'method') as $k) {
                            $emit('php-api', $k);
                        }
                    }
                    break;
                }
                $c = $class($c);
                $prefixes = $r->how === 'const' ? ['const', 'case'] : ['method'];
                $found = false;
                foreach ($prefixes as $p) {
                    foreach ($this->member($c, $m, $p) ?: ($p === 'method' ? $this->implementorMember($c, $m) : []) as $k) {
                        $emit('php-api', $k, receiver: $c);
                        foreach ($this->classKinds as $kind => $_) {
                            $emit($kind, $k);
                        }
                        $found = true;
                    }
                }
                if (!$found && isset($this->keys["php-api|class:$c"])) {
                    $out[] = new Usage($package, 'php-api', "{$prefixes[0]}:$c::$m", $r->usage, $r->file, $r->line, $r->how);
                }
                break;
            case 'inherited-property':
                [$c, $m] = explode('::', $r->target, 2) + [1 => ''];
                $c = $class($c);
                foreach ($this->member($c, $m, 'property') as $k) {
                    $emit('php-api', $k, receiver: $c);
                }
                break;
            case 'chained-call':
                // $root->a()->b()->c(): a() is reported by its own receiver; b() and c() through return types, across
                // every package of the run, reported here only when they are this package's keys
                [$c, $m] = explode('::', $r->target, 2) + [1 => ''];
                foreach ($this->chain->chain($c, $m, $r->extra['then'] ?? []) as $k) {
                    $emit('php-api', $k, U::Call, 'chained-call');
                    foreach ($this->classKinds as $kind => $_) {
                        $emit($kind, $k, U::Call, 'chained-call');
                    }
                }
                break;
            case 'di-type':
            case 'di-object':
            case 'virtual-type':
                // in di.xml a type name is a class or a virtual type
                foreach ($this->virtualTypes($r->target, $r->extra['area'] ?? 'global') as $k) {
                    $emit('di', $k);
                }
                if (($r->extra['name'] ?? '') !== '') {
                    // the extension declares a virtual type of the package again: it changes that one
                    foreach ($this->virtualTypes($r->extra['name'], $r->extra['area'] ?? 'global') as $k) {
                        $emit('di', $k, U::Override);
                    }
                }
                $emit('php-api', 'class:' . ($generated($r->target) ?? $class($r->target)));
                break;
            case 'new':
            case 'type-hint':
            case 'class-ref':
            case 'preference':
            case 'layout-class':
                $emit('php-api', 'class:' . ($generated($r->target) ?? $class($r->target)));
                break;
            case 'layout-argument':
                $c = $class($r->target);
                $emit('php-api', "class:$c", U::Reference);
                foreach ($this->classKinds as $kind => $type) {
                    $emit($kind, "$type:$c", U::Render);
                }
                break;
            case 'di-argument':
                [$c, $arg] = explode('/', $r->target, 2);
                $emit('di', 'argument:' . ($r->extra['area'] ?? 'global') . '/' . $class($c) . '/' . $arg);
                $emit('di', 'argument:global/' . $class($c) . '/' . $arg);
                if ($out === []) {
                    // the package does not configure this argument in its di.xml: the extension sets a constructor
                    // parameter, so the constructor (declared or inherited) is what it depends on
                    foreach ($this->member($class($c), '__construct', 'method') as $k) {
                        if (isset($this->ctorParams[$k][$arg])) {
                            $emit('php-api', $k, U::Call);
                        }
                    }
                }
                break;
            case 'observer':
                $emit('magento-events', 'dispatch:' . $r->target);
                break;
            case 'layout-handle':
            case 'layout-update':
                $emit('layout', 'handle:' . $r->target);
                break;
            case 'layout-reference':
                $re = '#^layout\|element:[^/]+/[^/]+/[A-Za-z]+:' . preg_quote($r->target, '#') . '(~\d+)?$#';
                foreach (array_keys($this->keys) as $id) {
                    if (preg_match($re, $id) === 1) {
                        $emit('layout', substr($id, 7));
                    }
                }
                break;
            case 'layout-template':
            case 'template-id':
                foreach (array_keys($this->keys) as $id) {
                    if (str_starts_with($id, 'templates|template:') && str_ends_with($id, '/' . $r->target)) {
                        $emit('templates', substr($id, 10));
                    }
                }
                break;
            case 'template-override':
                // the area's template, else the one for every area
                foreach (array_unique([$r->extra['area'] ?? 'frontend', 'base']) as $area) {
                    [$module, $path] = explode('::', $r->target, 2);
                    $key = "template:$area/$module::" . \CodeSurface\Snapshot\Key::name($path);
                    if (isset($this->keys["templates|$key"])) {
                        $emit('templates', $key);
                        if (($this->newTemplates[$key] ?? null) === ($r->extra['hash'] ?? '')) {
                            $this->upToDate[$key] = true;
                        }
                        break;
                    }
                }
                break;
            case 'browser-listen':
                $emit('js-events', 'dispatch:' . $r->target);
                break;
            case 'browser-dispatch':
                $emit('js-events', 'listen:' . $r->target);
                break;
            case 'js-api':
                $emit('js-events', 'api:' . $r->target);
                break;
            case 'config-path':
                $emit('config', 'field:' . $r->target);
                $emit('config', 'default:default/' . $r->target);
                if (!empty($r->extra['url'])) {
                    // a URL route: its first segment is the frontName
                    $emit('routes', 'route:frontend/' . explode('/', $r->target)[0], U::Reference, 'url-route');
                }
                break;
            case 'routes-xml':
                $emit('routes', 'route:' . $r->target);
                break;
            case 'acl-resource':
                $emit('acl', 'resource:' . \CodeSurface\Snapshot\Key::segment($r->target));
                break;
            case 'cron-job':
                $emit('cron', 'job:' . $r->target);
                break;
            case 'webapi-route':
                $emit('webapi', 'rest:' . $r->target);
                break;
            case 'graphql-type':
                $emit('graphql', 'type:' . $r->target);
                break;
            case 'graphql-field':
                $emit('graphql', 'field:' . $r->target);
                break;
            case 'queue-topic':
                foreach (['topic', 'publisher', 'broker'] as $type) {
                    $emit('queue', "$type:" . \CodeSurface\Snapshot\Key::name($r->target));
                }
                break;
            case 'db-table':
                $emit('db-schema', 'table:' . $r->target);
                break;
            case 'db-column':
                $emit('db-schema', 'column:' . $r->target);
                break;
            case 'system-xml':
                $emit('config', $r->target);
                break;
        }
        foreach (\CodeSurface\Pack\Packs::active() as $pack) {
            foreach ($pack->targets($r, $this->keys) as [$kind, $key]) {
                $emit($kind, $key);
            }
        }
        return $out;
    }

    /**
     * The package's virtual types a name in a di.xml of this area can mean: the one of the area or the global one; in the
     * global di.xml the global one, else those of every area. One that moved between the two is not gone, so only those
     * that stay are given while any does.
     *
     * @return list<string> item keys
     */
    private function virtualTypes(string $name, string $area): array
    {
        $name = \CodeSurface\Snapshot\Key::segment(ltrim($name, '\\'));
        $has = fn (string $a): bool => isset($this->keys["di|virtual-type:$a/$name"]);
        $areas = array_values(array_filter($area === 'global' ? ['global'] : [$area, 'global'], $has));
        if ($areas === [] && $area === 'global') {
            $areas = array_values(array_filter(['frontend', 'adminhtml', 'webapi_rest', 'webapi_soap', 'graphql', 'crontab'], $has));
        }
        $keys = array_map(static fn (string $a): string => "virtual-type:$a/$name", $areas);
        return array_values(array_filter($keys, fn (string $k): bool => !isset($this->removed["di|$k"]))) ?: $keys;
    }

    /**
     * A method called on an interface that does not declare it (duck typing, e.g. `EntityFieldInterface::setAttribute`
     * from a trait of its implementations): the member keys of the run's classes implementing the interface.
     *
     * @return list<string>
     */
    private function implementorMember(string $interface, string $member): array
    {
        return $this->chain->implementorMember($interface, $member);
    }

    /** Whether $class is $ancestor or extends/implements it, per the snapshots; null when $class is unknown there. */
    private function isA(string $class, string $ancestor): ?bool
    {
        $target = strtolower(ltrim($ancestor, '\\'));
        $queue = [strtolower(ltrim($class, '\\'))];
        if (!isset($this->classes[$queue[0]])) {
            return $queue[0] === $target ? true : null;
        }
        $seen = [];
        while ($queue !== []) {
            $c = array_shift($queue);
            if ($c === $target) {
                return true;
            }
            if (isset($seen[$c]) || !isset($this->classes[$c])) {
                continue;
            }
            $seen[$c] = true;
            foreach ([...$this->classes[$c]['extends'], ...($this->classes[$c]['implements'] ?? [])] as $p) {
                $queue[] = strtolower(ltrim($p, '\\'));
            }
        }
        return false;
    }

    /** Classes a method returns (from/to), `self`/`static` as the declaring class; scalars and arrays end a chain. @return list<string> */
    private function returnClasses(string $methodKey): array
    {
        $declaring = substr($methodKey, 7, (int) strrpos($methodKey, '::') - 7);
        $out = [];
        foreach ($this->returns[$methodKey] ?? [] as $type) {
            foreach (preg_split('~[|&]~', str_replace(['?', '(', ')'], '', $type)) ?: [] as $t) {
                $lt = strtolower($t);
                if (in_array($lt, ['self', 'static', '$this'], true)) {
                    $out[] = $declaring;
                } elseif ($t !== '' && str_contains($t, '\\') || isset($this->names[$lt])) {
                    $out[] = $this->names[strtolower(ltrim($t, '\\'))] ?? ltrim($t, '\\');
                }
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * Member keys declared by the class or its nearest ancestor that has the member, walked over the run's merged
     * index: an inherited member resolves in the package that declares it, and each package's check emits
     * only its own keys.
     *
     * @return list<string>
     */
    private function member(string $class, string $member, string $prefix): array
    {
        return $this->chain->member($class, $member, $prefix);
    }

    /**
     * Documented-only entries whose identifier spans name something the extension uses.
     *
     * @param list<Usage> $usages
     * @return list<array<string, mixed>>
     */
    private function notes(array $diff, array $usages): array
    {
        $names = [];
        foreach ($usages as $u) {
            $rest = substr($u->key, strpos($u->key, ':') + 1);
            $names[$rest] = true;
            if (preg_match('~([A-Za-z_]\w*)(?:::|$)~', basename(str_replace('\\', '/', explode('::', $rest)[0])), $m) === 1) {
                $names[$m[1]] = true;
            }
            $names[basename(str_replace(['::', '\\'], '/', $rest))] = true;
        }
        $out = [];
        foreach ($diff['docs']['documented_only'] ?? [] as $o) {
            $hits = array_values(array_filter($o['spans'], static function (string $s) use ($names): bool {
                foreach (array_keys($names) as $n) {
                    if ($s === $n || (str_contains($s, '*') && fnmatch($s, (string) $n))) {
                        return true;
                    }
                }
                return false;
            }));
            if ($hits !== []) {
                $out[] = ['anchor' => $o['anchor'], 'file' => $o['file'], 'line' => $o['line'], 'section_verdict' => $o['section_verdict'], 'spans' => $hits];
            }
        }
        return $out;
    }
}
