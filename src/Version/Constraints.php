<?php

declare(strict_types=1);

namespace CodeSurface\Version;

use Composer\Semver\Semver;
use Composer\Semver\VersionParser;

final class Constraints
{
    private static ?VersionParser $parser = null;

    public static function satisfies(string $version, string $constraint): bool
    {
        try {
            return Semver::satisfies($version, $constraint);
        } catch (\UnexpectedValueException) {
            return false;
        }
    }

    public static function isValid(string $constraint): bool
    {
        $p = self::$parser ??= new VersionParser();
        try {
            $p->parseConstraints($constraint);
            return true;
        } catch (\UnexpectedValueException) {
            return false;
        }
    }

    /**
     * The PHP lines a constraint allows (`~8.3.0||~8.4.0` gives 8.3 and 8.4), or null when it has no upper end.
     *
     * @return list<string>|null
     */
    public static function phpLines(string $constraint): ?array
    {
        if (self::intersects($constraint, '>=99')) {
            return null;
        }
        $out = [];
        for ($major = 7; $major < 12; $major++) {
            for ($minor = 0; $minor < 10; $minor++) {
                if (self::intersects($constraint, "~$major.$minor.0")) {
                    $out[] = "$major.$minor";
                }
            }
        }
        return $out;
    }

    public static function intersects(string $a, string $b): bool
    {
        $p = self::$parser ??= new VersionParser();
        return $p->parseConstraints($a)->matches($p->parseConstraints($b));
    }

    /** Major of the lowest version a constraint allows, or null for unbounded constraints. */
    public static function lowestMajor(string $constraint): ?int
    {
        $p = self::$parser ??= new VersionParser();
        try {
            $bound = $p->parseConstraints($constraint)->getLowerBound();
        } catch (\UnexpectedValueException) {
            return null;
        }
        if ($bound->isZero()) {
            return null;
        }
        return (int) explode('.', $bound->getVersion())[0];
    }

    /** major.minor line of the lowest version a constraint allows (`^1.3.16` → `1.3`), or null for unbounded constraints. */
    public static function lowestLine(string $constraint): ?string
    {
        $p = self::$parser ??= new VersionParser();
        try {
            $bound = $p->parseConstraints($constraint)->getLowerBound();
        } catch (\UnexpectedValueException) {
            return null;
        }
        return $bound->isZero() ? null : implode('.', array_slice(explode('.', $bound->getVersion()), 0, 2));
    }

    /** @param list<string> $versions @return ?string newest version satisfying every constraint */
    public static function newestSatisfying(array $versions, string ...$constraints): ?string
    {
        $ok = array_values(array_filter($versions, static function (string $v) use ($constraints): bool {
            foreach ($constraints as $c) {
                if (!self::satisfies($v, $c)) {
                    return false;
                }
            }
            return true;
        }));
        $sorted = VersionOrder::sort($ok);
        return $sorted === [] ? null : $sorted[count($sorted) - 1];
    }
}
