<?php

declare(strict_types=1);

namespace CodeSurface\Check;

use CodeSurface\Version\Constraints;

/**
 * Whether an extension's composer.json allows the version a check goes to: the checked package itself, the packages both
 * require, and PHP. Development requirements are not looked at.
 */
final class ConstraintCheck
{
    /** @var array<string, string> */
    private readonly array $requires;

    /** @param array<string, mixed> $composer decoded composer.json, $text the file as it is (for line numbers) */
    public function __construct(array $composer, private readonly string $text)
    {
        $this->requires = array_filter((array) ($composer['require'] ?? []), is_string(...));
    }

    /**
     * @param string $label the version as people read it: `acme/base 3.0.0`, `Magento 2.4.9`
     * @param array<string, string> $targetRequires what the version requires
     * @return list<ExtensionFinding>
     */
    public function package(string $package, string $version, string $label, array $targetRequires): array
    {
        $out = $this->allows($package, $version, $label);
        foreach ($this->requires as $name => $constraint) {
            $other = $targetRequires[$name] ?? null;
            if ($other === null || $name === 'php' || $name === $package || self::isBranch($constraint) || self::isBranch($other)) {
                continue;
            }
            if (Constraints::isValid($constraint) && Constraints::isValid($other) && !Constraints::intersects($constraint, $other)) {
                $out[] = $this->finding('extension.require.conflicts-with-target', 'breaking', $name,
                    "composer.json requires $name $constraint, but $label requires $name $other: no version fits both.",
                    "Allow a version of $name that $label accepts, and test with it.", ['target_requires' => $other]);
            }
        }
        return [...$out, ...$this->php($targetRequires['php'] ?? null, $label)];
    }

    /** @return list<ExtensionFinding> whether the constraint on $package allows $version */
    public function allows(string $package, string $version, string $label): array
    {
        $constraint = $this->requires[$package] ?? null;
        if ($constraint === null || self::isBranch($constraint)) {
            return [];
        }
        if (!Constraints::isValid($constraint)) {
            return [$this->finding('extension.require.unreadable', 'possibly-breaking', $package,
                "The version constraint of $package in composer.json cannot be read, so it is not known whether it allows $label.", 'Write a valid Composer constraint.')];
        }
        return Constraints::satisfies($version, $constraint) ? [] : [$this->finding('extension.require.excludes-target', 'breaking', $package,
            "composer.json requires $package $constraint, which does not allow " . ($label === "$package $version" ? $version : "$version ($label)") . '.',
            "Allow $version in the constraint once the extension works with it.", ['target' => $version])];
    }

    /** @return list<ExtensionFinding> */
    public function php(?string $target, string $label): array
    {
        $own = $this->requires['php'] ?? null;
        if ($own === null || $target === null || !Constraints::isValid($target)) {
            return [];
        }
        if (!Constraints::isValid($own)) {
            return [$this->finding('extension.require.unreadable', 'possibly-breaking', 'php', "The PHP constraint in composer.json cannot be read, so it is not compared with $label.", 'Write a valid Composer constraint.')];
        }
        if (!Constraints::intersects($own, $target)) {
            return [$this->finding('extension.require.php-excluded', 'breaking', 'php', "composer.json requires PHP $own, but $label requires PHP $target: no version fits both.",
                "Allow a PHP version of $label, and test with it.", ['target_requires' => $target])];
        }
        $missing = array_values(array_filter(Constraints::phpLines($target) ?? [], static fn (string $line): bool => !Constraints::intersects($own, "~$line.0")));
        return $missing === [] ? [] : [$this->finding('extension.require.php-partly', 'possibly-breaking', 'php',
            "composer.json requires PHP $own, but $label also runs on PHP " . implode(', ', $missing) . ': the extension cannot be installed there.',
            'Allow these PHP versions once the extension is tested with them.', ['excluded_php' => $missing, 'target_requires' => $target])];
    }

    /** @return array<string, string> */
    public function requires(): array
    {
        return $this->requires;
    }

    /** A constraint that names a branch cannot be compared with releases. */
    private static function isBranch(string $constraint): bool
    {
        return preg_match('~(^|[\s|,])dev-|-dev\b|\.x-dev~i', $constraint) === 1;
    }

    /** @param array<string, string|list<string>> $details */
    private function finding(string $rule, string $severity, string $package, string $message, string $fix, array $details = []): ExtensionFinding
    {
        return new ExtensionFinding($rule, $severity, 'composer.json', $this->line($package), $message, $fix, ['constraint' => $this->requires[$package], 'package' => $package] + $details);
    }

    /** The line of a package inside `require`. */
    private function line(string $package): int
    {
        if (preg_match('~"require"\s*:\s*\{[^{}]*?("' . preg_quote(str_replace('/', '\\/', $package), '~') . '"|"' . preg_quote($package, '~') . '")\s*:~', $this->text, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return 1;
        }
        return 1 + substr_count($this->text, "\n", 0, $m[1][1]);
    }
}
