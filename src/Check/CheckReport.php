<?php

declare(strict_types=1);

namespace CodeSurface\Check;

use CodeSurface\Snapshot\CanonicalJson;
use CodeSurface\Snapshot\Obj;

/** check.json. */
final class CheckReport
{
    public const FORMAT_VERSION = 1;

    /** @var list<Finding> */
    public array $findings = [];
    /** @var list<ExtensionFinding> problems in the extension itself; left out of the report when there are none */
    public array $extensionFindings = [];
    /** @var list<DeprecatedUse> deprecated items the extension uses; left out of the report when there are none */
    public array $deprecatedUses = [];
    public int $usages = 0;
    public int $unmatchedUsages = 0;
    /** @var list<array<string, mixed>> documented-only entries naming something the extension uses */
    public array $notes = [];
    /** @var array<string, mixed>|null usages no checked package resolved, for the whole run */
    public ?array $unmatched = null;
    /** @var array<string, mixed>|null where the package's versions came from (newest tag, per-line local vs remote tags) */
    public ?array $source = null;
    /** @var array<string, mixed>|null Magento core report: product range, package versions, vendor/ verification */
    public ?array $core = null;
    /** Why the diff has no compat layer: coverage verdicts are `unknown` (`coverage.compat-unresolved`); null otherwise */
    public ?string $coverageUnresolved = null;
    /** What would resolve it: fetching tags, or, when the clone has every tag of its own remote, its upstream */
    public ?string $coverageHint = null;
    /** @var list<array<string, mixed>>|null core packages added for chains and inherited members; null without core checks */
    public ?array $addedForChains = null;
    /** @var array<string, mixed>|null rounds, caps, and the classes left unresolved when a cap was hit */
    public ?array $chainExpansion = null;

    /** @var list<array<string, mixed>> the change of each function and template a finding is about, when the sources are here */
    public array $code = [];
    /** @var list<array<string, mixed>> functions the extension builds on whose code changed while their signature did not */
    public array $codeToRead = [];
    /** Why the code was not compared, or not all of it */
    public ?string $codeMissing = null;

    public function __construct(
        public readonly string $extension,
        public readonly string $extensionPath,
        public readonly ?string $extensionCommit,
        public readonly string $package,
        public readonly string $from,
        public readonly string $to,
        public readonly string $diffSha256,
    ) {
    }

    public function encode(): string
    {
        $f = $this->findings;
        usort($f, Finding::compare(...));
        $bySev = ['additive' => 0, 'breaking' => 0, 'possibly-breaking' => 0];
        $byVerdict = ['covered' => 0, 'none' => 0, 'not-covered' => 0, 'unknown' => 0];
        foreach ($f as $x) {
            $bySev[$x->severity()]++;
            $byVerdict[$x->handledBy === null ? $x->item['coverage']['verdict'] ?? 'none' : 'unknown']++;
        }
        $notes = $this->notes;
        usort($notes, static fn (array $a, array $b): int => strcmp($a['file'] . sprintf('%08d', $a['line']), $b['file'] . sprintf('%08d', $b['line'])));
        $own = $this->extensionFindings;
        usort($own, ExtensionFinding::compare(...));
        return CanonicalJson::encode(new Obj([
            'counts' => new Obj(['by_severity' => new Obj($bySev), 'by_verdict' => new Obj($byVerdict), 'findings' => count($f), 'unmatched_usages' => $this->unmatchedUsages, 'usages' => $this->usages] + ($this->codeToRead === [] ? [] : ['code_to_read' => count($this->codeToRead)]) + ($own === [] ? [] : ['extension_findings' => count($own)]) + ($this->deprecatedUses === [] ? [] : ['deprecated_uses' => count($this->deprecatedUses)])),
            'diff_sha256' => $this->diffSha256,
            'extension' => new Obj(['commit' => $this->extensionCommit, 'name' => $this->extension, 'path' => $this->extensionPath]),
            'findings' => array_map(static fn (Finding $x): Obj => $x->toObj(), $f),
            'format_version' => self::FORMAT_VERSION,
            'from' => $this->from,
            'notes' => array_map(static fn (array $n): Obj => new Obj($n), $notes),
            'package' => $this->package,
            'to' => $this->to,
        ] + ($own === [] ? [] : ['extension_findings' => array_map(static fn (ExtensionFinding $x): Obj => $x->toObj(), $own)])
          + ($this->deprecatedUses === [] ? [] : ['deprecated_uses' => array_map(static fn (DeprecatedUse $x): Obj => $x->toObj(), $this->deprecatedUses)])
          + ($this->code === [] ? [] : ['code' => self::code($this->code)])
          + ($this->codeToRead === [] ? [] : ['code_to_read' => self::code($this->codeToRead)])
          + ($this->codeMissing === null ? [] : ['code_missing' => $this->codeMissing])
          + ($this->addedForChains === null ? [] : ['added_for_chains' => array_map(static fn (array $a): Obj => new Obj($a), $this->addedForChains)])
          + ($this->chainExpansion === null ? [] : ['chain_expansion' => new Obj($this->chainExpansion)])
          + ($this->core === null ? [] : ['core' => new Obj($this->core)])
          + ($this->coverageUnresolved === null ? [] : ['coverage_unresolved' => $this->coverageUnresolved])
          + ($this->coverageHint === null ? [] : ['coverage_unresolved_hint' => $this->coverageHint]) + ($this->source === null ? [] : ['source' => new Obj(array_map(static fn ($v) => is_array($v) ? new Obj(array_map(static fn ($x) => is_array($x) ? new Obj($x) : $x, $v)) : $v, $this->source))]) + ($this->unmatched === null ? [] : ['unmatched' => new Obj([
            'actionable' => array_map(static fn (array $a): Obj => new Obj($a), $this->unmatched['actionable']),
            'checked_packages' => $this->unmatched['checked_packages'],
            'groups' => new Obj($this->unmatched['groups']),
            'reasons' => new Obj($this->unmatched['reasons'] ?? []),
            'total' => $this->unmatched['total'],
            'untyped_calls' => $this->unmatched['untyped_calls'],
            'untyped_list' => array_map(static fn (array $u): Obj => new Obj($u), $this->unmatched['untyped_list'] ?? []),
        ])])));
    }

    /** @param list<array<string, mixed>> $entries @return list<Obj> */
    private static function code(array $entries): array
    {
        return array_map(static fn (array $e): Obj => new Obj(array_map(static fn (mixed $v): mixed => is_array($v) && !array_is_list($v) ? new Obj($v) : $v, $e)), $entries);
    }
}
