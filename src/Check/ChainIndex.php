<?php

declare(strict_types=1);

namespace CodeSurface\Check;

/**
 * What call chains need from snapshots: classes with their parents, method keys and return types.
 * A run merges the snapshots of every checked package into one index, so `Session::getQuote()->getPayment()` can
 * continue from Magento_Checkout into Magento_Quote; each package's check still reports only its own keys.
 */
final class ChainIndex
{
    /** @var array<string, true> kind|key */
    private array $keys = [];
    /** @var array<string, array{extends: list<string>, traits: list<string>, type: string, implements: list<string>}> */
    private array $classes = [];
    /** @var array<string, string> lower FQCN => FQCN */
    private array $names = [];
    /** @var array<string, list<string>> method key => return types (native, else docblock) */
    private array $returns = [];

    /** @var array<string, list<string>> memoized lookups; the index is read many times per run (each package's check) */
    private array $memo = [];

    /** @var list<string> kinds that list members of PHP classes */
    private array $kinds;

    public function __construct()
    {
        $this->kinds = ['php-api', ...array_keys(\CodeSurface\Pack\Packs::merge(static fn (\CodeSurface\Pack\Pack $p): array => $p->classKinds()))];
    }

    public function add(string $snapshotJson): void
    {
        $this->memo = [];
        foreach (json_decode($snapshotJson, true, 512, JSON_THROW_ON_ERROR)['items'] as $i) {
            if (!in_array($i['kind'], $this->kinds, true)) {
                continue;
            }
            $this->keys["{$i['kind']}|{$i['key']}"] = true;
            if ($i['kind'] === 'php-api' && str_starts_with($i['key'], 'class:')) {
                $fq = substr($i['key'], 6);
                $this->names[strtolower($fq)] ??= $fq;
                $this->classes[strtolower($fq)] ??= ['extends' => $i['attributes']['extends'], 'traits' => $i['attributes']['traits'], 'type' => $i['attributes']['type'], 'implements' => $i['attributes']['implements'] ?? []];
            }
            if (str_starts_with($i['key'], 'method:')) {
                // native and docblock return types: the docblock adds element types (`array<string, X>`)
                $doc = $i['attributes']['doc_return_type'] ?? null;
                // a long docblock type is stored as a list of its classes and `array<X>` element types (DocTypes::resolveCapped)
                $native = $i['attributes']['return_type'] ?? null;
                // a long native type is a list of its union members (php-api 5): one union string again
                $native = is_array($native) ? implode('|', array_filter($native, 'is_string')) : $native;
                foreach ([$native, ...(is_array($doc) ? $doc : [$doc])] as $ret) {
                    if (is_string($ret) && !in_array($ret, $this->returns[$i['key']] ?? [], true)) {
                        $this->returns[$i['key']][] = $ret;
                    }
                }
            }
        }
    }

    public function name(string $class): string
    {
        return $this->names[strtolower(ltrim($class, '\\'))] ?? ltrim($class, '\\');
    }

    /** @return list<string> member keys declared by the class or its nearest ancestor that has the member */
    public function member(string $class, string $member, string $prefix): array
    {
        return $this->memo["m|$prefix|" . strtolower(ltrim($class, '\\')) . "|$member"] ??= $this->findMember($class, $member, $prefix);
    }

    /** @return list<string> */
    private function findMember(string $class, string $member, string $prefix): array
    {
        $queue = [$class];
        $seen = [];
        while ($queue !== []) {
            $c = array_shift($queue);
            $lc = strtolower(ltrim($c, '\\'));
            if (isset($seen[$lc])) {
                continue;
            }
            $seen[$lc] = true;
            $c = $this->names[$lc] ?? ltrim($c, '\\');
            foreach ($this->kinds as $kind) {
                $key = $prefix === 'property' ? "property:$c::\$$member" : "$prefix:$c::$member";
                if (isset($this->keys["$kind|$key"])) {
                    return [$key];
                }
            }
            $info = $this->classes[$lc] ?? null;
            if ($info !== null) {
                array_push($queue, ...$info['extends'], ...$info['traits']);
            }
        }
        return [];
    }

    /** Method keys of classes implementing an interface that does not declare the method (duck typing). @return list<string> */
    public function implementorMember(string $interface, string $member): array
    {
        return $this->memo['i|' . strtolower(ltrim($interface, '\\')) . "|$member"] ??= $this->findImplementorMember($interface, $member);
    }

    /** @return list<string> */
    private function findImplementorMember(string $interface, string $member): array
    {
        $li = strtolower(ltrim($interface, '\\'));
        if (($this->classes[$li]['type'] ?? null) !== 'interface') {
            return [];
        }
        $ifaces = [$li => true];
        do {
            $before = count($ifaces);
            foreach ($this->classes as $lc => $info) {
                if ($info['type'] === 'interface' && !isset($ifaces[$lc]) && array_intersect_key(array_flip(array_map('strtolower', $info['extends'])), $ifaces) !== []) {
                    $ifaces[$lc] = true;
                }
            }
        } while (count($ifaces) > $before);
        $out = [];
        foreach ($this->classes as $lc => $info) {
            if ($info['type'] === 'interface') {
                continue;
            }
            for ($c = $lc, $guard = 0; $c !== null && $guard < 20; $guard++) {
                if (array_intersect_key(array_flip(array_map('strtolower', $this->classes[$c]['implements'] ?? [])), $ifaces) !== []) {
                    array_push($out, ...$this->member($this->names[$lc] ?? $lc, $member, 'method'));
                    break;
                }
                $c = isset($this->classes[$c]['extends'][0]) ? strtolower($this->classes[$c]['extends'][0]) : null;
            }
        }
        $out = array_values(array_unique($out));
        sort($out, SORT_STRING);
        return $out;
    }

    /** Classes a method returns, `self`/`static` as the declaring class; scalars and arrays end a chain. @return list<string> */
    public function returnClasses(string $methodKey): array
    {
        $declaring = substr($methodKey, 7, (int) strrpos($methodKey, '::') - 7);
        $out = [];
        foreach ($this->returns[$methodKey] ?? [] as $type) {
            foreach (\CodeSurface\Parse\Php\DocTypes::classes($type) as $t) {
                $out[] = in_array(strtolower($t), ['self', 'static', '$this'], true) ? $declaring : $this->name($t);
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * Element classes of what a method returns: `X[]`, `array<K, X>`, `list<X>`, `iterable<X>`,
     * `Traversable<X>`, or a returned class whose getIterator() declares them. @return list<string>
     */
    public function elementClasses(string $methodKey, int $depth = 0): array
    {
        $out = [];
        foreach ($this->returns[$methodKey] ?? [] as $type) {
            foreach (\CodeSurface\Parse\Php\DocTypes::elements($type) as $t) {
                $out[] = $this->name($t);
            }
        }
        if ($out === [] && $depth < 3) {
            foreach ($this->returnClasses($methodKey) as $class) {
                foreach ($this->member($class, 'getIterator', 'method') as $k) {
                    array_push($out, ...$this->elementClasses($k, $depth + 1));
                }
            }
        }
        return array_values(array_unique($out));
    }

    /** Method keys a chain $root::$first()->…->$last() reaches after its first step. @param list<string> $then @return list<string> */
    public function chain(string $root, string $first, array $then): array
    {
        return $this->walk($root, $first, $then)['keys'];
    }

    public function known(string $class): bool
    {
        return isset($this->classes[strtolower(ltrim($class, '\\'))]);
    }

    /**
     * Walks a chain: the method keys it reaches after its first step, and where and why
     * it stopped (null when it reached its last step). Reasons: `package-not-in-run` (a class the step needs, the
     * receiver or an ancestor, is in no snapshot of the run; `needs` names them), `mixed-return` (the previous step
     * returns no class: mixed, a scalar, or an array without element type), `generated-class` (a Magento-generated
     * class other than a factory's create() or a proxy), `member-not-found` (every class is known, the method is not).
     *
     * @param list<string> $then
     * @return array{keys: list<string>, stop: array{step: int, method: string, reason: string, classes: list<string>, needs: list<string>, after: list<string>}|null}
     */
    public function walk(string $root, string $first, array $then): array
    {
        $types = [$this->name($root)];
        $out = [];
        $lastKeys = [];
        $steps = [$first, ...$then];
        $stop = static fn (int $n, string $reason, array $classes, array $needs = [], array $after = []): array => ['step' => $n, 'method' => $steps[$n], 'reason' => $reason,
            'classes' => array_values(array_unique($classes)), 'needs' => array_values(array_unique($needs)), 'after' => array_values(array_unique($after))];
        foreach ($steps as $n => $step) {
            if ($step === '[]') {
                // foreach over the previous call's result: continue with its element type
                $next = [];
                foreach ($lastKeys as $k) {
                    array_push($next, ...$this->elementClasses($k));
                }
                $types = array_values(array_unique($next));
                $prev = $lastKeys;
                $lastKeys = [];
                if ($types === []) {
                    return ['keys' => array_values(array_unique($out)), 'stop' => $n + 1 < count($steps) ? $stop($n + 1, 'mixed-return', [], [], $prev) : null];
                }
                continue;
            }
            $next = [];
            $lastKeys = [];
            $needs = [];
            $generated = [];
            foreach ($types as $t) {
                $keys = $this->member($t, $step, 'method') ?: $this->implementorMember($t, $step);
                if ($keys === [] && !$this->known($t) && ($base = self::generatedBase($t)) !== null) {
                    // Magento-generated classes absent from the snapshots: XFactory::create() builds an X
                    // (XInterfaceFactory an XInterface: DI preferences are not followed); X\Proxy behaves as X
                    if ($base[1] === 'Factory' && strtolower($step) === 'create') {
                        $next[] = $this->name($base[0]);
                        $lastKeys[] = "generated:$t::create";
                        continue;
                    }
                    if ($base[1] === 'Proxy') {
                        $keys = $this->member($base[0], $step, 'method') ?: $this->implementorMember($base[0], $step);
                        $t = $base[0];
                    } else {
                        $generated[] = $t;
                    }
                }
                if ($keys === []) {
                    array_push($needs, ...$this->missing($t));
                }
                foreach ($keys as $k) {
                    if ($n > 0) {
                        $out[] = $k;
                    }
                    $lastKeys[] = $k;
                    array_push($next, ...$this->returnClasses($k));
                }
            }
            if ($lastKeys === []) {
                $reason = $needs !== [] ? 'package-not-in-run' : ($generated !== [] ? 'generated-class' : 'member-not-found');
                return ['keys' => array_values(array_unique($out)), 'stop' => $stop($n, $reason, $types, $needs)];
            }
            $types = array_values(array_unique($next));
            // an array result has no class, but the next step may iterate it
            if ($types === [] && ($steps[$n + 1] ?? null) !== '[]') {
                return ['keys' => array_values(array_unique($out)), 'stop' => $n + 1 < count($steps) ? $stop($n + 1, 'mixed-return', [], [], $lastKeys) : null];
            }
        }
        return ['keys' => array_values(array_unique($out)), 'stop' => null];
    }

    /**
     * Where a member lookup on $class may continue but cannot: the class itself when no snapshot of the run has it,
     * else its ancestors (extends, traits) that none has. @return list<string>
     */
    public function missing(string $class): array
    {
        $out = [];
        $queue = [ltrim($class, '\\')];
        $seen = [];
        while ($queue !== []) {
            $c = ltrim((string) array_shift($queue), '\\');
            $lc = strtolower($c);
            if (isset($seen[$lc])) {
                continue;
            }
            $seen[$lc] = true;
            $info = $this->classes[$lc] ?? null;
            if ($info === null) {
                if (self::generatedBase($c) === null) {
                    $out[] = $c;
                }
                continue;
            }
            array_push($queue, ...$info['extends'], ...$info['traits']);
        }
        return $out;
    }

    /** [X, Factory|Proxy|Interceptor] for a Magento-generated class name, else null. @return array{0: string, 1: string}|null */
    public static function generatedBase(string $class): ?array
    {
        $class = ltrim($class, '\\');
        if (preg_match('~^(.+\\\\[A-Za-z0-9_]+)\\\\(Proxy|Interceptor)$~', $class, $m) === 1) {
            return [$m[1], $m[2]];
        }
        if (preg_match('~^(.+\\\\[A-Za-z0-9_]+?)Factory$~', $class, $m) === 1) {
            return [$m[1], 'Factory'];
        }
        return null;
    }
}
