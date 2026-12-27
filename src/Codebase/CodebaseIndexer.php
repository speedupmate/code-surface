<?php

declare(strict_types=1);

namespace CodeSurface\Codebase;

use CodeSurface\Build\BuilderVersion;
use CodeSurface\Build\ExtractorRunner;
use CodeSurface\Check\ExtensionTree;
use CodeSurface\Check\PhpUsages;
use CodeSurface\Check\RawUsage;
use CodeSurface\Check\SignatureFit;
use CodeSurface\Check\TemplateUsages;
use CodeSurface\Check\XmlUsages;
use CodeSurface\Extractor\DefaultExtractors;
use CodeSurface\Parse\Php\PhpParseService;
use CodeSurface\Snapshot\Item;

/**
 * The index of one codebase (an extension, a theme, or a repository with several of them), for questions where its code is
 * not at hand. Text files with one fact per line, four columns separated by tabs: what it is, its name, details, file:line.
 *
 * - `uses.tsv`: what the code uses, with classes resolved
 * - `offers.tsv`: what it declares: classes with parents, method signatures, plugins, events, templates, tables, settings
 * - `check.tsv`: findings of `check` for the version ranges it was made with
 */
final class CodebaseIndexer
{
    /** Longest text of the details column. */
    private const DETAILS = 300;

    /**
     * @param list<array{package: string, from: string, to: string, report: array<string, mixed>}> $checks
     * @return array{files: array<string, string>, facts: array<string, mixed>} file name => content, and the facts for the manifest
     */
    public function index(string $folder, array $checks = []): array
    {
        $ctx = ExtensionTree::context($folder);
        $php = new PhpUsages();
        $uses = [];
        foreach ([...$php->extract($ctx), ...(new XmlUsages())->extract($ctx), ...(new TemplateUsages())->extract($ctx)] as $u) {
            $uses[] = [$u->how, self::target($u), self::details($u), "$u->file:$u->line"];
        }
        foreach ($php->untyped as $u) {
            $uses[] = ['untyped-call', "?::{$u['method']}", 'the class is not known', "{$u['file']}:{$u['line']}"];
        }
        $offers = [];
        $names = [];
        foreach ((new ExtractorRunner())->run($ctx->tree, DefaultExtractors::registry()->ordered(null))->allItems() as $i) {
            $place = "{$i->sources[0]->path}:{$i->sources[0]->line}";
            $offers[] = [$i->kind->value, $i->key, self::describe($i), $place];
            if ($i->kind->value === 'php-api' && str_starts_with($i->key, 'class:')) {
                $names[strtolower(substr($i->key, 6))] = true;
            }
        }
        // PhpUsages leaves out the codebase's own classes; who extends them is asked for, too
        foreach ($offers as [$kind, $key, $details, $place]) {
            if ($kind === 'php-api' && str_starts_with($key, 'class:') && preg_match_all('~ (extends|implements) ([^ ]+(?:, [^ ]+)*)~', $details, $m, PREG_SET_ORDER) > 0) {
                foreach ($m as [, $how, $list]) {
                    foreach (explode(', ', $list) as $c) {
                        if (isset($names[strtolower($c)])) {
                            $uses[] = [$how, $c, 'a class of this codebase', $place];
                        }
                    }
                }
            }
        }
        $packages = [];
        foreach ($ctx->tree->filesMatching('~(?:^|/)composer\.json$~') as $file) {
            $c = json_decode($ctx->tree->read($file), true);
            if (!is_array($c)) {
                continue;
            }
            if (is_string($c['name'] ?? null)) {
                $packages[] = $c['name'];
                $offers[] = ['package', $c['name'], self::text((string) ($c['description'] ?? '')), "$file:1"];
            }
            foreach (is_array($c['require'] ?? null) ? $c['require'] : [] as $p => $v) {
                $uses[] = ['requires', (string) $p, self::text((string) (is_scalar($v) ? $v : '')), "$file:1"];
            }
        }
        foreach ($ctx->tree->metadata->modules as $m) {
            $offers[] = ['module', $m['name'], '', ($m['path'] === '' ? '' : "{$m['path']}/") . 'registration.php:1'];
        }
        $unread = [];
        $parser = $ctx->service(PhpParseService::class);
        foreach ($parser->phpFiles() as $file) {
            if (!$parser->parse($file)->ok()) {
                $unread[] = $file;
            }
        }
        sort($packages, SORT_STRING);
        $files = ['check.tsv' => self::tsv(self::findings($checks)), 'offers.tsv' => self::tsv($offers), 'uses.tsv' => self::tsv($uses)];
        return ['files' => $files, 'facts' => [
            'builder_version' => BuilderVersion::CURRENT,
            'checked' => array_values(array_unique(array_map(static fn (array $c): string => str_starts_with($c['package'], 'magento/') ? "Magento {$c['from']}..{$c['to']}" : "{$c['package']} {$c['from']}..{$c['to']}", $checks))),
            'counts' => array_map(static fn (string $f): int => substr_count($f, "\n"), $files),
            'packages' => array_values(array_unique($packages)),
            'unread' => $unread,
        ]];
    }

    private static function target(RawUsage $u): string
    {
        return $u->how === 'chained-call' ? implode('->', [$u->target, ...$u->extra['then'] ?? []]) : $u->target;
    }

    private static function details(RawUsage $u): string
    {
        $e = $u->extra;
        return self::text(match ($u->how) {
            'extends', 'implements' => ($e['methods'] ?? []) === [] ? '' : 'methods: ' . implode(', ', $e['methods']),
            'plugin' => trim(($e['plugin'] ?? '') . ' ' . implode(', ', array_merge([], ...array_map(array_keys(...), array_values($e['listeners'] ?? []))))),
            'observer' => trim(implode(', ', $e['observers'] ?? []) . ' ' . ($e['area'] ?? '')),
            default => (string) ($e['area'] ?? ''),
        });
    }

    /** The attributes of an item that answer questions without the code. */
    private static function describe(Item $i): string
    {
        /** @var array<string, mixed> $a */
        $a = (array) json_decode(\CodeSurface\Snapshot\CanonicalJson::encode($i->toArray()['attributes']), true);
        $type = $i->kind->value === 'php-api' ? explode(':', $i->key, 2)[0] : '';
        $flags = implode(' ', array_keys(array_filter(array_intersect_key($a, array_flip(['abstract', 'final', 'static', 'readonly', 'magic'])))));
        $list = static fn (string $word, string $key): string => ($a[$key] ?? []) === [] ? '' : " $word " . implode(', ', $a[$key]);
        if ($type === 'class') {
            return self::text(trim("$flags {$a['type']}") . $list('extends', 'extends') . $list('implements', 'implements') . $list('uses', 'traits'), 1000);
        }
        if ($type === 'method' || $type === 'function') {
            $params = array_map(static fn (array $p): string => trim(($p['type'] === null ? '' : SignatureFit::show($p['type']) . ' ') . ($p['by_ref'] ? '&' : '') . ($p['variadic'] ? '...' : '') . '$' . $p['name']
                . ($p['default'] === null ? '' : " = {$p['default']}")), $a['params'] ?? []);
            $returns = $a['return_type'] ?? $a['doc_return_type'] ?? null;
            return self::text(trim(($a['visibility'] ?? '') . " $flags") . ' (' . implode(', ', $params) . ')' . ($returns === null ? '' : ': ' . SignatureFit::show($returns)));
        }
        $out = [];
        foreach ($a as $name => $v) {
            // what a template contains is in its own lines (calls, events); its fingerprint says nothing here
            if ($v !== null && $v !== [] && $v !== false && !in_array($name, ['content_hash', 'calls', 'context_variables'], true)) {
                $out[] = "$name=" . (is_string($v) ? $v : json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            }
        }
        return self::text(implode(' ', $out));
    }

    /**
     * @param list<array{package: string, from: string, to: string, report: array<string, mixed>}> $checks
     * @return list<list<string>>
     */
    private static function findings(array $checks): array
    {
        $out = [];
        foreach ($checks as $c) {
            $range = "{$c['package']} {$c['from']}..{$c['to']}";
            foreach ($c['report']['extension_findings'] ?? [] as $f) {
                $covered = $f['coverage']['verdict'] ?? null;
                $out[] = [$f['severity'], $f['rule'], self::text("$range: {$f['message']}" . (is_string($covered) ? " Compatibility module: $covered." : ''), 1000), "{$f['file']}:{$f['line']}"];
            }
            foreach ($c['report']['findings'] ?? [] as $f) {
                if ($f['severity'] === 'additive') {
                    continue;
                }
                $covered = $f['coverage']['verdict'] ?? null;
                $out[] = [$f['severity'], $f['item']['key'], self::text("$range: {$f['change']}, " . implode(', ', $f['rules']) . (($f['severity_reason'] ?? null) === null ? '' : " ({$f['severity_reason']})")
                    . (is_string($covered) ? " Compatibility module: $covered." : ''), 1000), "{$f['usage']['file']}:{$f['usage']['line']}"];
            }
        }
        return $out;
    }

    private static function text(string $s, int $max = self::DETAILS): string
    {
        $s = trim((string) preg_replace('~\s+~u', ' ', $s));
        return mb_strlen($s) > $max ? mb_substr($s, 0, $max - 1) . '…' : $s;
    }

    /** @param list<list<string>> $rows sorted, each once */
    private static function tsv(array $rows): string
    {
        $lines = array_values(array_unique(array_map(static fn (array $r): string => implode("\t", array_map(static fn (string $c): string => strtr($c, "\t\r\n", '   '), $r)), $rows)));
        sort($lines, SORT_STRING);
        return $lines === [] ? '' : implode("\n", $lines) . "\n";
    }
}
