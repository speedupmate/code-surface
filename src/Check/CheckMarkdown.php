<?php

declare(strict_types=1);

namespace CodeSurface\Check;

/** check.md, derived from check.json only. */
final class CheckMarkdown
{
    public function render(array $r): string
    {
        $o = [];
        $o[] = "# " . self::text($r['extension']['name']) . " against {$r['package']} {$r['from']} → {$r['to']}";
        $o[] = '';
        $c = $r['counts'];
        if (isset($r['core'])) {
            $installed = null;
            foreach ([$r['core']['verified_from'], $r['core']['verified_to']] as $v) {
                if (str_starts_with((string) $v, 'vendor@')) {
                    $installed = substr((string) $v, 7);
                }
            }
            $o[] = "Magento core: {$r['core']['range_reason']}; package {$r['core']['package_from']} -> {$r['core']['package_to']}. " . \CodeSurface\Mcp\Tools::verificationText($installed);
            $o[] = '';
        }
        $o[] = "Extension " . self::code($r['extension']['path']) . ($r['extension']['commit'] ? ' at `' . substr($r['extension']['commit'], 0, 12) . '`' : '') . '.'
            . (isset($r['source']) ? " Versions from the {$r['source']['kind']} source, newest tag `" . ($r['source']['newest_tag'] ?? 'none') . '`; '
                . implode(', ', array_map(static fn (string $line, array $x): string => "line $line: newest `" . ($x['local'] ?? 'none') . '`'
                    . (($x['remote'] ?? null) !== null && $x['remote'] !== $x['local'] ? " (remote `{$x['remote']}`: run `clones fetch-tags`)" : ''), array_keys($r['source']['lines'] ?? []), $r['source']['lines'] ?? []))
                . (($r['source']['behind_remote'] ?? null) === null && ($r['source']['kind'] ?? '') === 'clone' ? ' (remote tags unknown: run `doctor` or `clones list`)' : '') . '.' : '');
        $o[] = '';
        if (isset($r['coverage_unresolved'])) {
            $o[] = "Compat coverage unknown: {$r['coverage_unresolved']}. " . ($r['coverage_unresolved_hint'] ?? 'Fetching the missing tags (`clones fetch-tags`, with the instance owner\'s OK) and checking again resolves it.');
            $o[] = '';
        }
        $o[] = "Findings {$c['findings']} (breaking {$c['by_severity']['breaking']}, possibly-breaking {$c['by_severity']['possibly-breaking']}, additive {$c['by_severity']['additive']}); coverage: covered {$c['by_verdict']['covered']}, not-covered {$c['by_verdict']['not-covered']}, unknown {$c['by_verdict']['unknown']}, no verdict {$c['by_verdict']['none']}. Usages resolved {$c['usages']}, raw usages without a match in this package {$c['unmatched_usages']}.";
        if (($r['extension_findings'] ?? []) !== []) {
            $o[] = '';
            $o[] = '## In the extension itself (' . count($r['extension_findings']) . ')';
            $o[] = '';
            foreach ($r['extension_findings'] as $f) {
                $o[] = "- **{$f['severity']}** " . self::code("{$f['file']}:{$f['line']}") . ' ' . self::text($f['message']) . ($f['fix'] === null ? '' : ' Fix: ' . self::text($f['fix'])) . (isset($f['coverage']) ? ($f['coverage']['verdict'] === 'covered' ? ' Covered by ' : ' Not covered by ') . self::code($f['coverage']['provider']) . '.' : '') . " [{$f['rule']}]";
            }
        }
        foreach (['breaking', 'possibly-breaking', 'additive'] as $sev) {
            $rows = array_values(array_filter($r['findings'], static fn ($f) => $f['severity'] === $sev));
            if ($rows === []) {
                continue;
            }
            $o[] = '';
            $o[] = "## $sev (" . count($rows) . ')';
            $o[] = '';
            foreach ($rows as $f) {
                $u = $f['usage'];
                $cov = $f['coverage'] === null ? '' : " — **{$f['coverage']['verdict']}**" . ($f['coverage']['provider'] ? " by {$f['coverage']['provider']}" : '');
                $docs = $f['docs'] === [] ? '' : ' — docs: ' . implode(', ', array_map(static fn ($d) => "{$d['file']}#{$d['anchor']}:{$d['line']}", $f['docs']));
                $o[] = "- " . self::code("{$u['file']}:{$u['line']}") . " ({$u['how']}, {$u['usage']}) → " . self::code($f['item']['key']) . " {$f['change']}" . ($f['via'] === 'class-removed' ? ' (class removed)' : '') . ' [' . implode(', ', $f['rules']) . "]$cov$docs"
                    . (($f['severity_reason'] ?? null) !== null ? " — {$f['severity_reason']}" : '');
            }
        }
        foreach (['code' => 'The code behind the findings', 'code_to_read' => 'Changed code to read'] as $part => $title) {
            if (($r[$part] ?? []) === []) {
                continue;
            }
            $o[] = '';
            $o[] = "## $title (" . count($r[$part]) . ')';
            $o[] = '';
            $o[] = $part === 'code' ? 'Each function or template once, before and after.'
                : 'Not findings: the signature is the same, the code is not. The extension overrides these functions, intercepts them, calls them on its parent class, or implements the interface they call.';
            foreach ($r[$part] as $c) {
                $o[] = '';
                $o[] = '### ' . self::code($c['key']);
                $o[] = '';
                $place = static fn (?array $p): string => $p === null ? 'none' : self::code("{$p['package']} {$p['version']} {$p['path']}:{$p['line']}");
                $o[] = $place($c['from']) . ' → ' . $place($c['to']) . (isset($c['calls']) ? ', calls ' . self::code("{$c['calls']}()") : '') . (isset($c['uses']) ? ' — used in ' . implode(', ', array_map(self::code(...), $c['uses'])) : '');
                $o[] = '';
                preg_match_all('~`+~', $c['diff'], $ticks);
                $fence = str_repeat('`', max(3, 1 + max([0, ...array_map('strlen', $ticks[0])])));
                array_push($o, "{$fence}diff", $c['diff'], $fence);
                if ($c['cut']) {
                    $o[] = 'Cut: read the rest in the files.';
                }
            }
        }
        if (isset($r['code_missing'])) {
            $o[] = '';
            $o[] = 'Code: ' . self::text($r['code_missing']) . '.';
        }
        if (($r['deprecated_uses'] ?? []) !== []) {
            $o[] = '';
            $o[] = '## Deprecated code the extension uses (' . count($r['deprecated_uses']) . ')';
            $o[] = '';
            $o[] = 'It still works in ' . $r['to'] . '. Not counted as findings, except where the range deprecates it.';
            $o[] = '';
            foreach ($r['deprecated_uses'] as $d) {
                $places = array_map(static fn (array $p): string => self::code("{$p['file']}:{$p['line']}"), array_slice($d['places'], 0, 5));
                $o[] = '- ' . self::code($d['key']) . ($d['new'] ? ' (**new in this range**)' : '') . ($d['note'] === '' ? '' : ': ' . self::text($d['note'])) . ' — ' . implode(', ', $places) . (count($d['places']) > 5 ? ' and ' . (count($d['places']) - 5) . ' more' : '');
            }
        }
        if ($r['notes'] !== []) {
            $o[] = '';
            $o[] = '## Documented changes naming something the extension uses';
            $o[] = '';
            foreach ($r['notes'] as $n) {
                $o[] = "- {$n['file']}#{$n['anchor']} line {$n['line']} — " . implode(', ', array_map(self::code(...), $n['spans'])) . ($n['section_verdict'] ? " — section: {$n['section_verdict']}" : '');
            }
        }
        if (isset($r['chain_expansion'])) {
            $x = $r['chain_expansion'];
            $o[] = '';
            $o[] = '## Core packages added for chains and inherited members';
            $o[] = '';
            foreach ($r['added_for_chains'] ?? [] as $a) {
                $o[] = "- `{$a['package']}` (round {$a['round']}, {$a['usages']} usages): " . implode(', ', array_map(self::code(...), $a['classes']));
            }
            if (($r['added_for_chains'] ?? []) === []) {
                $o[] = '- none';
            }
            $o[] = "- rounds {$x['rounds']} of at most {$x['max_rounds']}, packages at most {$x['max_packages']}"
                . ($x['cap_hit'] !== null ? "; **{$x['cap_hit']} cap hit**, left unresolved: " . implode(', ', array_map(self::code(...), $x['unresolved'])) . ' (raise `chain_rounds` / `chain_packages`)' : '');
        }
        if (isset($r['unmatched'])) {
            $u = $r['unmatched'];
            $o[] = '';
            $o[] = "## Unmatched usages ({$u['total']}, checked: " . implode(', ', $u['checked_packages']) . ')';
            $o[] = '';
            $o[] = 'Usages no checked package resolved, by target. `hyva-unchecked:*` and `structural` are listed: they can hide changes.';
            $o[] = '';
            $groups = $u['groups'];
            arsort($groups);
            foreach ($groups as $g => $n) {
                $o[] = "- " . self::code($g) . ": $n";
            }
            $o[] = "- method calls with an untyped receiver (not counted above): {$u['untyped_calls']}";
            if (($u['reasons'] ?? []) !== []) {
                // why `structural` and `mixed-return` usages did not resolve
                $o[] = '';
                $o[] = 'Why they did not resolve: ' . implode(', ', array_map(static fn (string $k, int $n): string => "`$k` $n", array_keys($u['reasons']), $u['reasons'])) . '.';
            }
            if ($u['actionable'] !== []) {
                $o[] = '';
                foreach ($u['actionable'] as $a) {
                    $o[] = "- " . self::code($a['group']) . " {$a['how']} " . self::code($a['target']) . ' — ' . self::text($a['file']) . ":{$a['line']}"
                        . (isset($a['reason']) ? " — {$a['reason']}" . ($a['stopped_at'] !== null ? " at " . self::code("{$a['stopped_at']}()") : '') . ($a['needs'] !== [] ? ' (needs ' . implode(', ', array_map(self::code(...), $a['needs'])) . ')' : '') : '');
                }
            }
        }
        return implode("\n", $o) . "\n";
    }

    /** A code span that the value cannot end: values come from the checked extension. */
    private static function code(string $value): string
    {
        $value = (string) preg_replace('~[\r\n]+~', ' ', $value);
        if (!str_contains($value, '`')) {
            return "`$value`";
        }
        preg_match_all('~`+~', $value, $m);
        $fence = str_repeat('`', 1 + max(array_map('strlen', $m[0])));
        return "$fence $value $fence";
    }

    private static function text(string $value): string
    {
        return addcslashes(str_replace(['&', '<', "\r", "\n"], ['&amp;', '&lt;', ' ', ' '], $value), '`[]*\\');
    }
}
