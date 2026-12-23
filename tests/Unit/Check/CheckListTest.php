<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Check;

use CodeSurface\Check\CheckList;
use CodeSurface\Check\CheckReport;
use CodeSurface\Check\Finding;
use CodeSurface\Check\Usage;
use CodeSurface\Diff\Usage as U;
use CodeSurface\Store\StoreCatalog;
use CodeSurface\Store\StoreLayout;
use CodeSurface\Support\Paths;
use PHPUnit\Framework\TestCase;

/** list_checks entries, staleness, order, and the panel's check.json contract. */
final class CheckListTest extends TestCase
{
    /** Every check.json field the handover names for the panel (docs/check-report-format.md). */
    private const CONTRACT = [
        'format_version', 'extension.name', 'extension.path', 'extension.commit', 'package', 'from', 'to', 'diff_sha256',
        'counts.findings', 'counts.usages', 'counts.unmatched_usages',
        'counts.by_severity.breaking', 'counts.by_severity.possibly-breaking', 'counts.by_severity.additive',
        'counts.by_verdict.covered', 'counts.by_verdict.not-covered', 'counts.by_verdict.unknown', 'counts.by_verdict.none',
        'findings.0.usage.file', 'findings.0.usage.line', 'findings.0.usage.how', 'findings.0.usage.usage', 'findings.0.usage.kind',
        'findings.0.usage.key', 'findings.0.usage.package', 'findings.0.item.kind', 'findings.0.item.key', 'findings.0.change',
        'findings.0.severity', 'findings.0.rules', 'findings.0.coverage.verdict', 'findings.0.coverage.provider', 'findings.0.coverage.reason',
        'findings.0.docs.0.file', 'findings.0.docs.0.anchor', 'findings.0.docs.0.line', 'findings.0.via',
        'notes.0.file', 'notes.0.anchor', 'notes.0.line', 'notes.0.spans', 'notes.0.section_verdict',
        'unmatched.total', 'unmatched.groups', 'unmatched.untyped_calls', 'unmatched.checked_packages',
        'unmatched.actionable.0.group', 'unmatched.actionable.0.how', 'unmatched.actionable.0.target', 'unmatched.actionable.0.file', 'unmatched.actionable.0.line',
    ];

    private string $base;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/code-surface-checklist-' . bin2hex(random_bytes(4));
        mkdir($this->base, 0777, true);
    }

    protected function tearDown(): void
    {
        Paths::removeDir($this->base);
    }

    private function report(string $ext, string $package, string $from, string $to, string $diffSha): string
    {
        $r = new CheckReport($ext, "local-packages/$ext", 'c0ffee', $package, $from, $to, $diffSha);
        $item = ['kind' => 'php-api', 'key' => 'method:A::b', 'change' => 'changed', 'severity' => 'breaking', 'impacts' => ['override' => 'breaking'], 'rules' => ['php.method.param.added'],
            'docs' => [['file' => 'docs/x.md', 'anchor' => 'a', 'line' => 3, 'heading' => ['X']]], 'coverage' => ['verdict' => 'not-covered', 'reason' => 'coverage.no-evidence', 'provider' => null]];
        $r->findings = [new Finding(new Usage($package, 'php-api', 'method:A::b', U::Override, 'src/A.php', 9, 'overrides-method'), $item, 'key')];
        $r->notes = [['anchor' => 'a', 'file' => 'docs/x.md', 'line' => 3, 'section_verdict' => null, 'spans' => ['A']]];
        $r->unmatched = ['actionable' => [['file' => 'src/B.php', 'group' => 'structural', 'how' => 'di-argument', 'line' => 4, 'target' => 'A/list']],
            'checked_packages' => [$package], 'groups' => ['magento-core' => 3, 'structural' => 1], 'total' => 4, 'untyped_calls' => 2];
        $dir = "{$this->base}/checks/$ext/$package/$from..$to";
        mkdir($dir, 0777, true);
        file_put_contents("$dir/check.json", $r->encode());
        return "$dir/check.json";
    }

    private function diff(string $package, string $range, string $content): string
    {
        $dir = "{$this->base}/store/b3/$package/diffs/$range";
        mkdir($dir, 0777, true);
        file_put_contents("$dir/diff.json", $content);
        return hash('sha256', $content);
    }

    public function testEntriesStalenessAndOrder(): void
    {
        $fresh = $this->diff('acme/pkg', '1.0.0..2.0.0', '{"a":1}');
        $this->diff('acme/pkg', '1.0.0..10.0.0', '{"b":1}');
        $this->report('acme/zed', 'acme/pkg', '1.0.0', '2.0.0', $fresh);
        $this->report('acme/ext', 'acme/pkg', '1.0.0', '10.0.0', str_repeat('0', 64));
        $this->report('acme/ext', 'acme/pkg', '1.0.0', '2.0.0', $fresh);
        $this->report('acme/ext', 'acme/other', '1.0.0', '2.0.0', $fresh);
        touch("{$this->base}/checks/acme/zed/acme/pkg/1.0.0..2.0.0/check.json", 1797500000);

        $list = (new CheckList($this->base . '/checks', new StoreCatalog(new StoreLayout($this->base . '/store'), 3)))->list();
        self::assertSame([
            ['local-packages/acme/ext', 'acme/other', '1.0.0..2.0.0', true, 'diff-missing'],
            ['local-packages/acme/ext', 'acme/pkg', '1.0.0..2.0.0', false, null],
            ['local-packages/acme/ext', 'acme/pkg', '1.0.0..10.0.0', true, 'diff-changed'],
            ['local-packages/acme/zed', 'acme/pkg', '1.0.0..2.0.0', false, null],
        ], array_map(static fn (array $c): array => [$c['extension']['path'], $c['package'], "{$c['from']}..{$c['to']}", $c['stale'], $c['stale_reason']], $list));
        self::assertSame('2026-12-17T09:33:20Z', $list[3]['checked_at']);
        self::assertSame(1, $list[0]['counts']['findings']);
        self::assertCount(1, (new CheckList($this->base . '/checks', new StoreCatalog(new StoreLayout($this->base . '/store'), 3)))->list('local-packages/acme/zed'));
        self::assertSame([], (new CheckList($this->base . '/nothing', new StoreCatalog(new StoreLayout($this->base . '/store'), 3)))->list());
    }

    public function testPanelContractFieldsExist(): void
    {
        $report = json_decode((string) file_get_contents($this->report('acme/ext', 'acme/pkg', '1.0.0', '2.0.0', str_repeat('a', 64))), true);
        self::assertArrayHasKey('severity_reason', $report['findings'][0], 'caller-aware rating explanation, null when the diff impact applies');
        foreach (self::CONTRACT as $path) {
            $node = $report;
            foreach (explode('.', $path) as $seg) {
                self::assertIsArray($node, $path);
                self::assertArrayHasKey(ctype_digit($seg) ? (int) $seg : $seg, $node, "check.json lost the panel field $path (bump format_version and update the handover)");
                $node = $node[ctype_digit($seg) ? (int) $seg : $seg];
            }
        }
        $handover = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/check-report-format.md');
        foreach (['format_version', 'extension.name', 'diff_sha256', 'counts.findings', 'findings[]', 'notes[]', 'usage.file', 'item.key', 'coverage', 'docs[]', 'via', 'list_checks', 'unmatched.total', 'unmatched.groups', 'unmatched.actionable[]', 'severity_reason'] as $named) {
            self::assertStringContainsString("`$named", $handover, "the handover names $named");
        }
    }
}
