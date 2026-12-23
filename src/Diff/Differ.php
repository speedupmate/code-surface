<?php

declare(strict_types=1);

namespace CodeSurface\Diff;

use CodeSurface\Snapshot\CanonicalJson;
use CodeSurface\Snapshot\Kind;
use CodeSurface\Snapshot\KeyGrammar;

/**
 * Matches the items of two snapshots and lists their attribute changes. Severity comes from the Classifier.
 */
final class Differ
{
    /** 2 (b10, 2026-12-20): methods of a class or interface that is itself new are additive (were breaking for interfaces);
     * a removed docblock @method (magic, no runtime effect) is possibly breaking (was breaking); framework-part diffs
     * carry their store name (were ""), so they are core and never take this instance's notes commit.
     * 3 (b11, 2026-12-23): a changed docblock @method is possibly breaking (was rated like declared code); a constructor's new
     * optional parameter, new default or property promotion is additive (was breaking for subclasses) */
    public const VERSION = 3;
    private const MEMBER_PREFIXES = ['method:', 'property:', 'const:'];

    /** @param (callable(string $package): array<string, list<string>>)|null $apiBundles global object => globs of a package's plain JS API bundles */
    public function __construct(private readonly Classifier $classifier, private $apiBundles = null)
    {
    }

    /**
     * A distribution's packages replace the magento/* package of the same name (`mage-os/module-quote` replaces
     * `magento/module-quote` in every Mage-OS release lock), so a Magento and a Mage-OS snapshot of one store package
     * can be compared; the diff carries the magento/* name.
     */
    public static function storeName(string $name): string
    {
        return \CodeSurface\Core\Distributions::storeName($name);
    }

    /**
     * @param string $fromJson surface.json contents @param string $toJson
     * @param string|null $package the store package; names the diff when the snapshots carry no name (framework parts
     *                             such as magento/framework.app have no composer.json of their own)
     */
    public function diff(string $fromJson, string $toJson, ?string $package = null): DiffDocument
    {
        $from = json_decode($fromJson, false, 512, JSON_THROW_ON_ERROR);
        $to = json_decode($toJson, false, 512, JSON_THROW_ON_ERROR);
        if (self::storeName($from->package->name) !== self::storeName($to->package->name)) {
            throw new \InvalidArgumentException("Snapshots of different packages: {$from->package->name} and {$to->package->name}");
        }
        if ($from->builder_version !== $to->builder_version) {
            throw new \InvalidArgumentException("Snapshots of different generations: b{$from->builder_version} and b{$to->builder_version}");
        }
        $name = self::storeName($from->package->name);
        $doc = new DiffDocument(
            $name === '' && $package !== null ? $package : $name,
            $from->builder_version,
            self::VERSION,
            ['snapshot_sha256' => hash('sha256', $fromJson), 'version' => $from->package->version],
            ['snapshot_sha256' => hash('sha256', $toJson), 'version' => $to->package->version],
        );
        $F = self::index($from);
        $T = self::index($to);
        $ctx = new DiffContext(self::assoc($F), self::assoc($T));
        $unscannedTo = $this->unscannedRoots($to);
        $unscannedFrom = $this->unscannedRoots($from);

        $keys = array_unique([...array_keys($F), ...array_keys($T)]);
        sort($keys, SORT_STRING);
        foreach ($keys as $id) {
            [$kindValue, $key] = explode('|', $id, 2);
            $kind = Kind::from($kindValue);
            $type = (string) KeyGrammar::typeOf($kind, $key);
            $b = $F[$id] ?? null;
            $a = $T[$id] ?? null;
            $bInh = null;
            $aInh = null;
            if ($kind === Kind::phpApi() && ($b === null || $a === null) && self::isMember($key)) {
                if ($b === null) {
                    [$b, $bInh] = self::inherited($F, $key);
                } else {
                    [$a, $aInh] = self::inherited($T, $key);
                }
            }
            if ($a === null && $b !== null && self::isUnscanned($kind, $key, $unscannedTo)
                || $b === null && $a !== null && self::isUnscanned($kind, $key, $unscannedFrom)) {
                $doc->unscanned[] = "{$kind->value} $key";
                continue;
            }
            if ($a !== null && $b !== null && $bInh === null && $aInh === null
                && CanonicalJson::encodeCompact($a->attributes) === CanonicalJson::encodeCompact($b->attributes)) {
                continue;
            }
            $change = $b === null ? ChangeType::Added : ($a === null ? ChangeType::Removed : ChangeType::Changed);
            $deltas = $change === ChangeType::Changed ? self::deltas($b->attributes, $a->attributes) : [];
            if ($change === ChangeType::Changed && ($bInh !== null || $aInh !== null)) {
                $deltas[] = new Delta('inherited', 'inherited_from', $bInh, $aInh);
            }
            $class = $this->classifier->classify(
                $kind, $type, $change,
                $b === null ? null : self::toAssoc($b->attributes),
                $a === null ? null : self::toAssoc($a->attributes),
                $deltas, $ctx, $key,
            );
            $doc->items[] = new DiffItem(
                $kind, $key, $change,
                $b === null ? null : ['attributes' => $b->attributes, 'source' => $b->source, 'inherited_from' => $bInh],
                $a === null ? null : ['attributes' => $a->attributes, 'source' => $a->source, 'inherited_from' => $aInh],
                $class->changes, $class->impacts,
                $change === ChangeType::Changed ? [] : self::related($kind, $type, $key, $change === ChangeType::Removed ? $T : $F),
                $class->rules,
            );
        }

        $reqB = (array) $from->package->requires;
        $reqA = (array) $to->package->requires;
        $doc->requiresContext = ['from' => $reqB, 'to' => $reqA];
        $pkgs = array_unique([...array_keys($reqB), ...array_keys($reqA)]);
        sort($pkgs, SORT_STRING);
        foreach ($pkgs as $pkg) {
            if (($reqB[$pkg] ?? null) !== ($reqA[$pkg] ?? null)) {
                $doc->requires[] = $this->classifier->packageRequire($pkg, $reqB[$pkg] ?? null, $reqA[$pkg] ?? null);
            }
        }
        (new DiffValidator($this->classifier))->validate($doc);
        return $doc;
    }

    /** @return array<string, \stdClass> */
    private static function index(\stdClass $snapshot): array
    {
        $out = [];
        foreach ($snapshot->items as $i) {
            $out[$i->kind . '|' . $i->key] = $i;
        }
        return $out;
    }

    /** @param array<string, \stdClass> $index @return array<string, array<string, mixed>> */
    private static function assoc(array $index): array
    {
        return array_map(static fn (\stdClass $i): array => ['key' => $i->key, 'kind' => $i->kind, 'attributes' => self::toAssoc($i->attributes)], $index);
    }

    /** @return array<string, mixed> */
    public static function toAssoc(mixed $v): array
    {
        return json_decode(json_encode($v, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR) ?? [];
    }

    private static function isMember(string $key): bool
    {
        foreach (self::MEMBER_PREFIXES as $p) {
            if (str_starts_with($key, $p)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The declaration of Class::member inherited from an in-package ancestor on one side.
     *
     * @param array<string, \stdClass> $side
     * @return array{0: ?\stdClass, 1: ?string}
     */
    private static function inherited(array $side, string $key): array
    {
        [$prefix, $rest] = explode(':', $key, 2);
        [$class, $member] = explode('::', $rest, 2);
        if (!isset($side["php-api|class:$class"])) {
            return [null, null];
        }
        $queue = [$class];
        $seen = [strtolower($class) => true];
        while ($queue !== []) {
            $c = array_shift($queue);
            $info = $side["php-api|class:$c"] ?? null;
            if ($info === null) {
                continue;
            }
            foreach ([...$info->attributes->extends, ...$info->attributes->traits] as $anc) {
                if (isset($seen[strtolower($anc)])) {
                    continue;
                }
                $seen[strtolower($anc)] = true;
                if (isset($side["php-api|$prefix:$anc::$member"])) {
                    return [$side["php-api|$prefix:$anc::$member"], $anc];
                }
                $queue[] = $anc;
            }
        }
        return [null, null];
    }

    /**
     * Unscanned API roots of a snapshot: the js-events diagnostic `api_root_unscanned:<root>`, or a package
     * with configured API bundles none of which defines a path under the root (a bundle that cannot be read
     * statically, e.g. transpiled code, counts as no plain bundle).
     *
     * @return array<string, true>
     */
    private function unscannedRoots(\stdClass $snapshot): array
    {
        $out = [];
        foreach ((array) ($snapshot->diagnostics->{'js-events'} ?? []) as $name => $n) {
            if (str_starts_with((string) $name, 'api_root_unscanned:') && $n > 0) {
                $out[substr((string) $name, strlen('api_root_unscanned:'))] = true;
            }
        }
        foreach ($this->apiBundles === null ? [] : ($this->apiBundles)($snapshot->package->name) as $root => $bundles) {
            $selector = new \CodeSurface\Package\FileSelector($bundles);
            $defined = false;
            foreach ($snapshot->items as $i) {
                if ($i->kind === 'js-events' && str_starts_with($i->key, "api:$root.") && in_array('defined', $i->attributes->roles, true)) {
                    foreach ($i->source as $src) {
                        $defined = $defined || $selector->isExcluded($src->path);
                    }
                }
            }
            if (!$defined) {
                $out[$root] = true;
            }
        }
        return $out;
    }

    /** @param array<string, true> $roots */
    private static function isUnscanned(Kind $kind, string $key, array $roots): bool
    {
        if ($kind !== Kind::jsEvents() || !str_starts_with($key, 'api:')) {
            return false;
        }
        return isset($roots[explode('.', substr($key, 4))[0]]);
    }

    /** @return list<Delta> */
    public static function deltas(mixed $before, mixed $after): array
    {
        $b = self::toAssoc($before);
        $a = self::toAssoc($after);
        $out = [];
        $names = array_unique([...array_keys($b), ...array_keys($a)]);
        sort($names, SORT_STRING);
        foreach ($names as $name) {
            $x = $b[$name] ?? null;
            $y = $a[$name] ?? null;
            if (self::same($x, $y, (string) $name)) {
                continue;
            }
            if ($name === 'params') {
                array_push($out, ...self::params($x ?? [], $y ?? []));
            } elseif (self::isSet($x) && self::isSet($y) && $name !== 'steps') {
                $xs = array_map(self::enc(...), $x);
                $ys = array_map(self::enc(...), $y);
                $removed = array_values(array_map(self::dec(...), array_diff($xs, $ys)));
                $added = array_values(array_map(self::dec(...), array_diff($ys, $xs)));
                $out[] = new Delta('set', $name, $removed, $added);
            } elseif ((is_array($x) && !array_is_list($x)) || (is_array($y) && !array_is_list($y))) {
                array_push($out, ...self::object($name, is_array($x) ? $x : [], is_array($y) ? $y : []));
            } else {
                $out[] = new Delta('scalar', $name, $x, $y);
            }
        }
        return $out;
    }

    /** @return list<Delta> */
    private static function params(array $b, array $a): array
    {
        $out = [];
        $n = max(count($b), count($a));
        for ($i = 0; $i < $n; $i++) {
            $x = $b[$i] ?? null;
            $y = $a[$i] ?? null;
            if ($x === null) {
                $out[] = new Delta('param-added', "params[$i]", null, $y);
                continue;
            }
            if ($y === null) {
                $out[] = new Delta('param-removed', "params[$i]", $x, null);
                continue;
            }
            if (self::same($x, $y)) {
                continue;
            }
            $diffAttrs = array_keys(array_filter($x, static fn ($v, $k) => !self::same($v, $y[$k] ?? null), ARRAY_FILTER_USE_BOTH));
            if ($diffAttrs === ['name']) {
                $out[] = new Delta('param-renamed', "params[$i].name", $x['name'], $y['name']);
                continue;
            }
            foreach ($diffAttrs as $attr) {
                $out[] = new Delta('param-changed', "params[$i].$attr", $x[$attr], $y[$attr] ?? null);
            }
        }
        return $out;
    }

    /** @return list<Delta> */
    private static function object(string $path, array $b, array $a): array
    {
        $out = [];
        $keys = array_unique([...array_keys($b), ...array_keys($a)]);
        sort($keys, SORT_STRING);
        foreach ($keys as $k) {
            $x = $b[$k] ?? null;
            $y = $a[$k] ?? null;
            if (self::same($x, $y)) {
                continue;
            }
            $p = "$path.$k";
            if (is_array($x) && is_array($y) && !array_is_list($x) && !array_is_list($y)) {
                array_push($out, ...self::object($p, $x, $y));
            } else {
                $out[] = new Delta('object', $p, $x, $y);
            }
        }
        return $out;
    }

    /** @param array<string, \stdClass> $other @return list<string> */
    private static function related(Kind $kind, string $type, string $key, array $other): array
    {
        $short = self::shortName($key);
        if ($short === '') {
            return [];
        }
        $out = [];
        foreach ($other as $id => $item) {
            if ($item->kind === $kind->value && $item->key !== $key && KeyGrammar::typeOf($kind, $item->key) === $type && self::shortName($item->key) === $short) {
                $out[] = $item->key;
                if (count($out) >= 10) {
                    break;
                }
            }
        }
        sort($out, SORT_STRING);
        return $out;
    }

    private static function shortName(string $key): string
    {
        $rest = substr($key, strpos($key, ':') + 1);
        if (str_contains($rest, '::')) {
            return substr($rest, strrpos($rest, '::') + 2);
        }
        if (str_contains($rest, '@')) {
            return substr($rest, strrpos($rest, '@') + 1);
        }
        $last = (string) preg_replace('~^.*[/\\\\:]~', '', $rest);
        return (string) preg_replace('/~\d+$/', '', $last);
    }

    /** Equality under canonical encoding; the attribute name decides whether a list is ordered. */
    private static function same(mixed $x, mixed $y, ?string $name = null): bool
    {
        if ($name !== null) {
            return json_encode(CanonicalJson::normalize($x, $name)) === json_encode(CanonicalJson::normalize($y, $name));
        }
        return self::enc($x) === self::enc($y);
    }

    private static function enc(mixed $v): string
    {
        return CanonicalJson::encodeCompact($v);
    }

    private static function dec(string $v): mixed
    {
        return json_decode($v, true);
    }

    private static function isSet(mixed $v): bool
    {
        return is_array($v) && array_is_list($v);
    }
}
