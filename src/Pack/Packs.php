<?php

declare(strict_types=1);

namespace CodeSurface\Pack;

use CodeSurface\Runtime\RuntimeConfig;

/** The packs of this process: the ones the setting `packs` names, then the built-in ones. */
final class Packs
{
    /** @var list<Pack>|null */
    private static ?array $active = null;
    /** @var list<\CodeSurface\Core\Distribution>|null */
    private static ?array $distributions = null;
    /** @var array<string, string> pack id => folder (packs from the setting only) */
    private static array $folders = [];

    /** @return list<Pack> */
    public static function builtin(): array
    {
        return [new MageOs\MageOsPack(), new HyvaTheme\HyvaThemePack(), new Magewire\MagewirePack()];
    }

    /** @return list<Pack> */
    public static function active(): array
    {
        if (self::$active === null) {
            $rc = RuntimeConfig::resolve();
            self::load($rc->packs, $rc->trustedOwners);
        }
        return self::$active ?? [];
    }

    /** @param list<string> $folders @param list<int> $owners see Support\TrustedCode */
    public static function load(array $folders, array $owners = []): void
    {
        $packs = $from = [];
        foreach ($folders as $folder) {
            $file = $folder . '/pack.php';
            if (!is_file($file)) {
                throw new \InvalidArgumentException("No rule pack in $folder (setting packs): it has no pack.php");
            }
            $pack = require \CodeSurface\Support\TrustedCode::copyOf($folder, $owners) . '/pack.php';
            if (!$pack instanceof Pack) {
                throw new \InvalidArgumentException("$file must return a " . Pack::class);
            }
            $packs[] = $pack;
            $from[$pack->id()] = $folder;
        }
        array_push($packs, ...self::builtin());
        $ids = array_map(static fn (Pack $p): string => $p->id(), $packs);
        if (count(array_unique($ids)) !== count($ids)) {
            throw new \InvalidArgumentException('A rule pack is named twice: ' . implode(', ', $ids));
        }
        foreach ($packs as $p) {
            $lacks = array_diff($p->requires(), $ids);
            if ($lacks !== []) {
                throw new \InvalidArgumentException("The rule pack {$p->id()} needs " . implode(', ', $lacks) . ' (setting packs)');
            }
        }
        self::$active = $packs;
        self::$folders = $from;
        self::$distributions = null;
        \CodeSurface\Snapshot\KeyGrammar::reset();
        \CodeSurface\Snapshot\Kind::reset();
    }

    /** @return list<\CodeSurface\Core\Distribution> */
    public static function distributions(): array
    {
        return self::$distributions ??= self::merge(static fn (Pack $p): array => $p->distributions());
    }

    /** Whether a diff moves to a new major version of a package others build on. */
    public static function crossesMajor(\CodeSurface\Diff\DiffDocument $doc): bool
    {
        foreach (self::active() as $p) {
            if ($p->crossesMajor($doc)) {
                return true;
            }
        }
        return false;
    }

    public static function has(string $id): bool
    {
        foreach (self::active() as $p) {
            if ($p->id() === $id) {
                return true;
            }
        }
        return false;
    }

    /** @return (\Closure(PackServices): \CodeSurface\Diff\DiffEnricher)|null of the first pack that knows a compat layer */
    public static function coverage(): ?\Closure
    {
        foreach (self::active() as $p) {
            $c = $p->coverage();
            if ($c !== null) {
                return $c;
            }
        }
        return null;
    }

    /** @return array<string, string> pack id => folder, of the packs the setting names */
    public static function folders(): array
    {
        self::active();
        return self::$folders;
    }

    /**
     * Known packs that are not part of the tool (config/packs.php) and not loaded.
     *
     * @return array<string, array{label: string, packages: list<string>, kinds: array<string, array{file: string, usages: list<string>}>, api_roots: list<string>, coverage_providers: list<string>}>
     */
    public static function missing(): array
    {
        return array_filter(self::separate(), static fn (string $id): bool => !self::has($id), ARRAY_FILTER_USE_KEY);
    }

    /** The missing pack that knows a package, as a sentence; null when none is needed. */
    public static function neededFor(string $package): ?string
    {
        foreach (self::missing() as $id => $p) {
            if (in_array($package, $p['packages'], true)) {
                return "the {$p['label']} rule pack ($id) is not installed (setting packs)";
            }
        }
        return null;
    }

    /** @return array<string, array{label: string, packages: list<string>, kinds: array<string, array{file: string, usages: list<string>}>, api_roots: list<string>, coverage_providers: list<string>}> */
    public static function separate(): array
    {
        return require \CodeSurface\Support\Paths::toolRoot() . '/config/packs.php';
    }

    /**
     * The results of one method of every pack, joined: lists one after the other, maps by key (the first pack wins).
     *
     * @template T
     * @param \Closure(Pack): array<T> $of
     * @return array<T>
     */
    public static function merge(\Closure $of): array
    {
        $out = [];
        foreach (self::active() as $p) {
            $v = $of($p);
            $out = array_is_list($v) && array_is_list($out) ? [...$out, ...$v] : $out + $v;
        }
        return $out;
    }
}
