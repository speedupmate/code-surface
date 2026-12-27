<?php

declare(strict_types=1);

namespace CodeSurface\Check;

use CodeSurface\Pack\AddedByUse;
use CodeSurface\Pack\Pack;
use CodeSurface\Pack\Packs;
use CodeSurface\Version\Constraints;
use CodeSurface\Version\ShortVersion;
use CodeSurface\Version\VersionOrder;

/**
 * Check ranges per package from an extension's composer.json.
 */
final class RangeResolver
{
    /** @return list<string> packages checked when the extension requires them; others are skipped. */
    public static function checkable(): array
    {
        return Packs::merge(static fn (Pack $p): array => $p->checkable());
    }

    /** @return array<string, string> package => name, of the packages others build on */
    private static function followed(): array
    {
        return Packs::merge(static fn (Pack $p): array => $p->followed());
    }

    /** @return list<string> every package a check can compare */
    public static function all(): array
    {
        return [...self::checkable(), ...array_keys(self::followed())];
    }

    /**
     * @param callable(string $package): list<string> $tags
     * @param callable(string $package, string $tag): array<string, string> $requires
     * @param array<string, string> $installed package => installed version
     * @param array<string, array{0: string, 1: string}> $named package => from and to the user named (see parse())
     */
    public function __construct(private $tags, private $requires, private readonly array $installed = [], private readonly array $named = [])
    {
        foreach (array_keys($named) as $package) {
            if (!in_array($package, self::all(), true)) {
                throw new \InvalidArgumentException("No range can be given for $package. The packages a check can compare: " . implode(', ', self::all()) . '. Magento core has --core-from and --core-to.');
            }
        }
    }

    /** @var array<string, string> package => why it has no range though the extension requires it */
    public array $without = [];

    /**
     * `<package>:<from>..<to>`, as often as needed.
     *
     * @param list<string> $ranges
     * @return array<string, array{0: string, 1: string}>
     */
    public static function parse(array $ranges): array
    {
        $out = [];
        foreach ($ranges as $r) {
            if (preg_match('~^([^:\s]+/[^:\s]+):([^\s]+?)\.\.([^\s.][^\s]*)$~', $r, $m) !== 1) {
                throw new \InvalidArgumentException("Not a range: $r. Write <package>:<from>..<to>, e.g. acme/base:1.3.2..2.0.0");
            }
            if (isset($out[$m[1]])) {
                throw new \InvalidArgumentException("Two ranges for {$m[1]}: give one");
            }
            $out[$m[1]] = [$m[2], $m[3]];
        }
        return $out;
    }

    /**
     * The range of a package the extension uses but does not require: what the checked packages need of it at both ends, else
     * from the installed version to the newest one. Null when neither says anything, or both ends are the same version.
     *
     * @param list<Range> $ranges
     */
    public function used(string $package, array $ranges): ?Range
    {
        $tags = array_values(array_filter(($this->tags)($package), VersionOrder::isStable(...)));
        foreach ($ranges as $r) {
            $a = \CodeSurface\Core\CorePackages::isCore($r->package) ? null : ($this->requires)($r->package, $r->from)[$package] ?? null;
            $b = $a === null ? null : ($this->requires)($r->package, $r->to)[$package] ?? null;
            if ($a === null || $b === null || Constraints::lowestLine($a) === null || Constraints::lowestLine($b) === null) {
                continue;
            }
            $f = $this->installedIn($package, $a, $tags) ?? Constraints::newestSatisfying($tags, $a);
            $t = Constraints::newestSatisfying($tags, $b);
            return $f === null || $t === null || VersionOrder::compare($f, $t) >= 0 ? null
                : new Range($package, $f, $t, "used, not required; {$r->package} needs $a ({$r->from}) and $b ({$r->to})");
        }
        $f = $this->installedIn($package, '*', $tags);
        $t = $this->newest($tags);
        return $f === null || $t === null || VersionOrder::compare($f, $t) >= 0 ? null : new Range($package, $f, $t, 'used, not required; from: installed; to: newest');
    }

    /** @param list<string> $tags */
    private function installedIn(string $package, string $constraint, array $tags): ?string
    {
        $v = $this->installed[$package] ?? null;
        $v = $v === null ? null : (in_array($v, $tags, true) ? $v : (in_array(ltrim($v, 'v'), $tags, true) ? ltrim($v, 'v') : null));
        return $v !== null && Constraints::satisfies($v, $constraint) ? $v : null;
    }

    /** As range(); when a constraint has no lower bound (`*`), the range starts at the installed version, never at the oldest release. */
    public function bounded(string $package, string $constraint, ?string $from = null, ?string $to = null): ?Range
    {
        if ($from === null && Constraints::isValid($constraint) && Constraints::lowestLine($constraint) === null) {
            $tags = ($this->tags)($package);
            $from = $this->installedIn($package, $constraint, $tags);
            if ($from === null) {
                if ($tags !== []) {
                    $this->without[$package] = "not checked: composer.json allows every version ($constraint) and none is installed here; name the versions with --range=$package:<from>..<to>";
                }
                return null;
            }
            if ($to === null && $from === $this->newest(array_values(array_filter($tags, static fn (string $v): bool => Constraints::satisfies($v, $constraint))))) {
                return null; // the newest one is installed
            }
        }
        return $this->range($package, $constraint, $from, $to);
    }

    /**
     * @param array<string, string> $extensionRequires
     * @return list<Range>
     */
    public function resolve(array $extensionRequires, ?string $onlyPackage = null, ?string $from = null, ?string $to = null): array
    {
        $out = [];
        // --from/--to belong to the main package: the one asked for, else the first checkable one required
        $main = $onlyPackage ?? (array_values(array_filter(self::checkable(), static fn (string $p): bool => isset($extensionRequires[$p])))[0] ?? null);
        foreach (self::checkable() as $package) {
            if (($onlyPackage !== null && $onlyPackage !== $package) || (!isset($extensionRequires[$package]) && !isset($this->named[$package]))) {
                continue;
            }
            $constraint = $extensionRequires[$package] ?? '*';
            [$f, $t] = $this->named[$package] ?? ($package === $main ? [$from, $to] : [null, null]);
            $range = $this->bounded($package, $constraint, $f, $t);
            if ($range === null) {
                continue;
            }
            $out[] = $range;
            foreach (self::followed() as $p => $name) {
                $follow = $this->follow($range, $p, $name);
                if ($follow !== null && !isset($this->named[$p]) && ($onlyPackage === null || $onlyPackage === $p)) {
                    $out[] = $follow;
                }
            }
        }
        foreach (array_keys(self::followed()) as $p) {
            if ((isset($extensionRequires[$p]) || isset($this->named[$p])) && ($onlyPackage === null || $onlyPackage === $p)
                && !in_array($p, array_map(static fn (Range $r): string => $r->package, $out), true)) {
                [$f, $t] = $this->named[$p] ?? (isset($this->named[$main ?? '']) || $out !== [] ? [null, null] : [$from, $to]);
                $r = $this->bounded($p, $extensionRequires[$p] ?? '*', $f, $t);
                if ($r !== null) {
                    $out[] = $r;
                }
            }
        }
        return $out;
    }

    /**
     * Required packages whose newest stable release the constraint does not allow: a default range ends before it, or there
     * is none at all.
     *
     * @param array<string, string> $extensionRequires
     * @return array<string, string> package => sentence
     */
    public function notAllowed(array $extensionRequires, ?string $onlyPackage = null): array
    {
        $out = [];
        foreach (self::all() as $package) {
            $constraint = $extensionRequires[$package] ?? null;
            if ($constraint === null || ($onlyPackage !== null && $onlyPackage !== $package) || !Constraints::isValid($constraint) || str_contains($constraint, 'dev')) {
                continue;
            }
            $newest = $this->newest(($this->tags)($package));
            if ($newest !== null && !Constraints::satisfies($newest, $constraint)) {
                $out[$package] = "composer.json allows $package $constraint, not the newest release $newest: name it as the to-version to check against it";
            }
        }
        return $out;
    }

    public function range(string $package, string $constraint, ?string $from = null, ?string $to = null): ?Range
    {
        $tags = ($this->tags)($package);
        $given = ['from' => $from, 'to' => $to];
        $notes = [];
        foreach (['from' => &$from, 'to' => &$to] as $side => &$v) {
            if ($v !== null && ShortVersion::isShort($v)) {
                try {
                    [$v, $note] = ShortVersion::resolve($v, $tags);
                } catch (\InvalidArgumentException) {
                    throw $this->invalid($package, $constraint, $given, "no stable tag of the clone matches $side={$given[$side]}");
                }
                if ($note !== null) {
                    $notes[$side] = $note;
                }
            }
        }
        unset($v);
        foreach (['from' => $from, 'to' => $to] as $side => $v) {
            if ($v !== null && !in_array($v, $tags, true)) {
                throw $this->invalid($package, $constraint, $given, "$side=$v is not a tag of the clone (newest tag: " . ($this->newest($tags) ?? 'none') . ')');
            }
        }
        $allowed = array_values(array_filter($tags, static fn (string $t): bool => VersionOrder::isStable($t) && Constraints::satisfies($t, $constraint)));
        $allowed = VersionOrder::sort($allowed);
        if ($allowed === [] && ($from === null || $to === null)) {
            if ($from !== null || $to !== null) {
                throw $this->invalid($package, $constraint, $given, "no tag of the clone satisfies $constraint");
            }
            return null;
        }
        // from: newest version of the lowest allowed major.minor line: Theme ^1.3.11 gives 1.3.24,
        // ^1.3 || ^3.0 gives the newest 1.3.x (a single-major package would otherwise collapse to newest..newest)
        $lineOf = static fn (string $t): string => implode('.', array_slice(explode('.', $t), 0, 2));
        $lowestLine = $allowed === [] ? null : $lineOf($allowed[0]);
        $inLowest = array_values(array_filter($allowed, static fn (string $t): bool => $lineOf($t) === $lowestLine));
        $f = $from ?? $inLowest[count($inLowest) - 1];
        $t = $to ?? $allowed[count($allowed) - 1];
        if (($from !== null || $to !== null) && VersionOrder::compare($f, $t) >= 0) {
            throw $this->invalid($package, $constraint, $given, "resolved range $f..$t is empty: from must be older than to");
        }
        $reason = ($from === null ? "from: newest $lowestLine.x allowed by $constraint" : 'from: --from' . (isset($notes['from']) ? " ({$notes['from']})" : ''))
            . '; ' . ($to === null ? "to: newest allowed by $constraint" : 'to: --to' . (isset($notes['to']) ? " ({$notes['to']})" : ''));
        return $f === $t ? null : new Range($package, $f, $t, $reason);
    }

    /**
     * The line of a check's era for a package added by use: the line of its sibling that the from-version of a
     * deciding package requires (Pack::lineDeciders()); without a range of such a package, the lowest line of the
     * extension's own constraint on the sibling; null when neither bounds it.
     *
     * @param list<Range> $ranges
     * @return array{0: string, 1: string}|null line, why
     */
    public function era(AddedByUse $added, array $ranges, string $constraint): ?array
    {
        $deciding = Packs::merge(static fn (Pack $p): array => $p->lineDeciders());
        foreach ($ranges as $r) {
            if (isset($deciding[$r->package])) {
                $c = ($this->requires)($r->package, $r->from)[$added->lineOf] ?? null;
                $line = $c === null ? null : Constraints::lowestLine($c);
                if ($line !== null) {
                    return [$line, "the {$added->lineName} {$deciding[$r->package]} {$r->from} requires ($c)"];
                }
            }
        }
        $line = Constraints::lowestLine($constraint);
        return $line === null ? null : [$line, "the lowest line of the extension's {$added->lineOfName} constraint ($constraint)"];
    }

    /** @param array{from: ?string, to: ?string} $given */
    private function invalid(string $package, string $constraint, array $given, string $problem): \InvalidArgumentException
    {
        $default = null;
        try {
            $default = $this->range($package, $constraint);
        } catch (\InvalidArgumentException) {
        }
        $asked = implode(', ', array_filter([$given['from'] !== null ? "from={$given['from']}" : null, $given['to'] !== null ? "to={$given['to']}" : null]));
        return new \InvalidArgumentException("Invalid range for $package ($asked): $problem. "
            . ($default !== null ? "Default range from composer.json ($constraint): {$default->from}..{$default->to}; omit from/to to use it." : "No default range: the clone has fewer than two tags satisfying $constraint."));
    }

    /** @param list<string> $tags */
    private function newest(array $tags): ?string
    {
        $stable = VersionOrder::sort(array_values(array_filter($tags, VersionOrder::isStable(...))));
        return $stable === [] ? null : $stable[count($stable) - 1];
    }

    /** Range of $package when the requirement of $r's package on it changes major between from and to. */
    private function follow(Range $r, string $package, string $name): ?Range
    {
        $a = ($this->requires)($r->package, $r->from)[$package] ?? null;
        $b = ($this->requires)($r->package, $r->to)[$package] ?? null;
        if ($a === null || $b === null || Constraints::lowestMajor($a) === Constraints::lowestMajor($b)) {
            return null;
        }
        $tags = array_values(array_filter(($this->tags)($package), VersionOrder::isStable(...)));
        $f = Constraints::newestSatisfying($tags, $a);
        $t = Constraints::newestSatisfying($tags, $b);
        return $f === null || $t === null ? null : new Range($package, $f, $t, "$name requirement of {$r->package} changes from $a ({$r->from}) to $b ({$r->to})");
    }
}
