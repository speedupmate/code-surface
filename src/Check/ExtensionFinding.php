<?php

declare(strict_types=1);

namespace CodeSurface\Check;

use CodeSurface\Snapshot\Obj;

/** A problem in the extension itself, without a changed item behind it (`extension_findings` in check.json). */
final class ExtensionFinding
{
    /** @var array{verdict: 'covered'|'not-covered', provider: string, reason: string}|null what a rule pack says about its compat layer; left out of the report when none does */
    public ?array $coverage = null;

    /**
     * @param 'breaking'|'possibly-breaking' $severity
     * @param string $file path inside the extension
     * @param array<string, string|list<string>> $details names and version constraints, never code
     */
    public function __construct(
        public readonly string $rule,
        public readonly string $severity,
        public readonly string $file,
        public readonly int $line,
        public readonly string $message,
        public readonly ?string $fix = null,
        public readonly array $details = [],
    ) {
    }

    public function id(): string
    {
        return "{$this->rule}|{$this->file}|{$this->line}";
    }

    public function toObj(): Obj
    {
        return new Obj([
            'details' => new Obj($this->details), 'file' => $this->file, 'fix' => $this->fix, 'line' => $this->line,
            'message' => $this->message, 'rule' => $this->rule, 'severity' => $this->severity,
        ] + ($this->coverage === null ? [] : ['coverage' => new Obj($this->coverage)]));
    }

    public static function compare(self $a, self $b): int
    {
        return (Finding::SEVERITY_RANK[$a->severity] <=> Finding::SEVERITY_RANK[$b->severity])
            ?: strcmp($a->file, $b->file) ?: ($a->line <=> $b->line) ?: strcmp($a->rule, $b->rule);
    }
}
