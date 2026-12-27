<?php

declare(strict_types=1);

namespace CodeSurface\Pack;

/**
 * What the tool knows about one product: its packages, readers, rules and lists. Built-in packs are part of the tool
 * (Packs::builtin()); others are folders of their own with a `pack.php` that returns a Pack, named in the setting
 * `packs` (or CODE_SURFACE_PACKS). A pack is code, so it is only ever loaded from a folder the instance's owner named:
 * never from a data repo. Every method has an empty default: a pack says only what it adds.
 */
abstract class Pack
{
    /** Short name, e.g. `mage-os` */
    abstract public function id(): string;

    /** The product as people read it, e.g. `Mage-OS` */
    abstract public function label(): string;

    /** @return list<string> ids of the packs this one builds on */
    public function requires(): array
    {
        return [];
    }

    /** @return array<string, array<string, mixed>> package => settings, as `packages` in config/packages.php */
    public function packages(): array
    {
        return [];
    }

    /** @return list<string> starts of package names, e.g. `acme/`: requiring or dropping such a package is a breaking change */
    public function vendors(): array
    {
        return [];
    }

    /** @return list<string> packages `check` compares when an extension requires them */
    public function checkable(): array
    {
        return [];
    }

    /**
     * Packages that others build on, as package => name. A check compares them when the extension requires them, and when
     * another package it compares moves to a new major version of them.
     *
     * @return array<string, string>
     */
    public function followed(): array
    {
        return [];
    }

    /** Whether a diff moves to a new major version of a package others build on: upgrade notes and coverage for it apply. */
    public function crossesMajor(\CodeSurface\Diff\DiffDocument $doc): bool
    {
        return false;
    }

    /** @return list<AddedByUse> packages a check adds when the extension uses them without requiring them */
    public function addedByUse(): array
    {
        return [];
    }

    /**
     * Themes other themes build on: `<area>/<Vendor>/<theme>` => the theme's package, then the packages whose templates it
     * shows. A check of a child theme compares the templates it overrides with them.
     *
     * @return array<string, list<string>>
     */
    public function themes(): array
    {
        return [];
    }

    /** @return array<string, string> package => name: its version decides in which line the range of an AddedByUse starts */
    public function lineDeciders(): array
    {
        return [];
    }

    /** @return array<string, list<array{0: string, 1: string}>> package => version pairs, built by `diff-chain <package> pairs` */
    public function diffPairs(): array
    {
        return [];
    }

    /** @return array<string, list<array<string, mixed>>> package => upgrade note files: `file` or `glob`, `scope` (file-version, changelog, major-change), `shared`, `heading_prefix` */
    public function docs(): array
    {
        return [];
    }

    /** @return array<string, array<string, string>> note file => heading => coverage verdict its entries carry (`covered`, `not-covered`) */
    public function docVerdicts(): array
    {
        return [];
    }

    /** @return array<string, string> package => first word of its headings in a changelog shared with other packages */
    public function noteHeadings(): array
    {
        return [];
    }

    /** @return array<string, list<string>> package => files the surfaces repos keep next to each of its snapshots */
    public function dataFiles(): array
    {
        return [];
    }

    /** @return list<\CodeSurface\Extractor\Extractor> readers, one per kind the pack fills */
    public function extractors(): array
    {
        return [];
    }

    /** @return array<string, list<string>> kind of data the pack fills => ways to use its items (Diff\Usage) */
    public function kinds(): array
    {
        return [];
    }

    /** @return array<string, string> kind that also lists members of PHP classes => its item type for the class */
    public function classKinds(): array
    {
        return [];
    }

    /** @return list<string> global JavaScript objects whose members are an API; a change needs a new js-events version */
    public function apiRoots(): array
    {
        return [];
    }

    /**
     * Events of the product that reach the browser: kind => a function of its items giving [event, mechanism, sources].
     *
     * @return array<string, \Closure(list<\CodeSurface\Snapshot\Item>): iterable<array{0: string, 1: string, 2: list<\CodeSurface\Snapshot\SourceLocation>}>>
     */
    public function browserEvents(): array
    {
        return [];
    }

    /** @return list<string> starts of browser event names that a library sends, e.g. `alpine:` */
    public function libraryEvents(): array
    {
        return [];
    }

    /** @return list<string> layout arguments that name a component class */
    public function componentArguments(): array
    {
        return [];
    }

    /** @return array<string, string> class => its method that returns an object of the class it is given, as `$registry->require(X::class)` */
    public function locators(): array
    {
        return [];
    }

    /** @return list<string> PHP namespaces with one product per second part, e.g. `Acme` for Acme\Shop and Acme\Blog */
    public function vendorNamespaces(): array
    {
        return [];
    }

    /** @return list<string> names of the compat layer's parts in coverage evidence */
    public function coverageProviders(): array
    {
        return [];
    }

    /** @return array<string, array<string, array{0: string, 1: list<string>}>> kind => item type => [key pattern, attributes] */
    public function keyGrammar(): array
    {
        return [];
    }

    /** @return array<string, \CodeSurface\Diff\Rules\KindRules> kind => severity rules */
    public function rules(): array
    {
        return [];
    }

    /**
     * Names of the usages the pack finds (RawUsage::$how). For events: the channel they are sent on, and whether the
     * usage sends or listens, to tell the extension's own events.
     *
     * @return array<string, array{}|array{channel: string, sends: bool}>
     */
    public function hows(): array
    {
        return [];
    }

    /** What a class of an extension uses of the product, besides its calls. */
    public function phpUsages(PhpClass $class): void
    {
    }

    /** What a call `$this->$method(…)` in a class of an extension uses of the product. */
    public function ownCall(PhpClass $class, string $method, \PhpParser\Node\Expr\MethodCall|\PhpParser\Node\Expr\NullsafeMethodCall $call): void
    {
    }

    /**
     * What an extension's XML files use of the product.
     *
     * @param \Closure(string $how, string $target, \CodeSurface\Diff\Usage $usage, string $file, \DOMNode $node): void $add
     */
    public function xmlUsages(\CodeSurface\Parse\Xml\XmlService $xml, \Closure $add): void
    {
    }

    /**
     * The items a usage may stand for, besides the tool's own.
     *
     * @param array<string, true> $items `kind|key` of the package it is checked against
     * @return list<array{0: string, 1: string}> [kind, key]
     */
    public function targets(\CodeSurface\Check\RawUsage $usage, array $items): array
    {
        return [];
    }

    /**
     * What a changed item of the pack's kinds means for one usage, when that is not what the diff says, e.g. because the
     * new version does the same in another way; null leaves it to the tool.
     *
     * @param array<string, mixed> $item item of diff.json
     * @return array{0: 'breaking'|'possibly-breaking'|'additive', 1: string}|null severity and reason
     */
    public function usageRating(array $item, \CodeSurface\Check\Usage $usage, \CodeSurface\Check\NewVersion $new): ?array
    {
        return null;
    }

    /**
     * Problems in the extension itself that a range brings and no changed item shows, e.g. code that relies on behaviour the
     * to-version dropped. The same place is reported once per check, in the first report that has it.
     *
     * @return list<\CodeSurface\Check\ExtensionFinding>
     */
    public function extensionFindings(CheckedExtension $extension): array
    {
        return [];
    }

    /**
     * Whether this pack's compat layer covers a problem in the extension itself, also one another pack found; null when the
     * pack cannot say.
     *
     * @return array{verdict: 'covered'|'not-covered', provider: string, reason: string}|null
     */
    public function extensionFindingCoverage(\CodeSurface\Check\ExtensionFinding $finding, CheckedExtension $extension): ?array
    {
        return null;
    }

    /** @return list<string> packages of the compat layer that coverage() judges with */
    public function layerPackages(): array
    {
        return [];
    }

    /**
     * The compat modules that belong to a diff, whose own code may do what the platform no longer does.
     *
     * @param array<string, array{version: string}> $layer the compat layer of the diff, as coverage() recorded it
     * @return array<string, string> package => version
     */
    public function compatModules(array $layer): array
    {
        return [];
    }

    /**
     * Makes the step that judges what a compat layer covers of a diff that crossesMajor(); null when the pack
     * knows no compat layer.
     *
     * @return (\Closure(PackServices): \CodeSurface\Diff\DiffEnricher)|null
     */
    public function coverage(): ?\Closure
    {
        return null;
    }

    /** @return list<\CodeSurface\Core\Distribution> distributions of Magento */
    public function distributions(): array
    {
        return [];
    }
}
