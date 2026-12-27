<?php

declare(strict_types=1);

namespace CodeSurface\Check;

use CodeSurface\Source\CodeSearch;
use CodeSurface\Source\VersionSource;
use CodeSurface\Support\LineDiff;

/**
 * The platform's code before and after, read from the sources when this instance has them:
 *
 * - for each finding, the change of that function or template;
 * - functions the extension overrides, intercepts or calls on its parent whose code changed while the signature did not: no
 *   finding, code to read. For an interface the extension implements: the functions that call its implementation.
 */
final class ChangedCode
{
    /** Longer changes are cut: the report names the files, too. */
    private const MAX_LINES = 60;

    /** @var array<string, ?string> */
    private array $files = [];
    /** @var array<string, true> `package version` without sources */
    private array $without = [];

    /** @param \Closure(string): VersionSource $sources the source of a package */
    public function __construct(private readonly \Closure $sources)
    {
    }

    /** What could not be read since the last call. @return list<string> `package version` */
    public function takeWithout(): array
    {
        $without = array_keys($this->without);
        $this->without = [];
        return $without;
    }

    /**
     * @param list<Finding> $findings
     * @return list<array<string, mixed>> one entry per changed item: key, from, to, diff, cut
     */
    public function ofFindings(Range $range, array $findings, NewVersion $new): array
    {
        $out = [];
        foreach ($findings as $f) {
            $key = $f->item['key'];
            if (isset($out[$key]) || $f->severity() === 'additive' || preg_match('~^(method|template):~', $key) !== 1 || !in_array($f->item['kind'], ['php-api', 'templates'], true)) {
                continue;
            }
            $before = self::place($range->package, $range->from, $f->item['before']['source'][0] ?? null);
            $after = self::place($range->package, $range->to, $f->item['after']['source'][0] ?? null);
            if ($after === null && $f->usage->receiver !== null && str_starts_with($key, 'method:')) {
                $now = $new->member($f->usage->receiver, substr($key, (int) strrpos($key, '::') + 2));
                $after = $now === null ? null : $now['place'];
            }
            $entry = $this->entry($key, $before, $after);
            if ($entry !== null) {
                $out[$key] = $entry;
            }
        }
        ksort($out, SORT_STRING);
        return array_values($out);
    }

    /**
     * @param list<Usage> $usages resolved usages of the package
     * @param list<Finding> $findings
     * @param array<string, array<string, mixed>> $items the from-version's php-api items: key => source
     * @return list<array<string, mixed>> as ofFindings(), with `uses` and, for callers of an implementation, `calls`
     */
    public function toRead(Range $range, array $usages, array $findings, array $items, NewVersion $new): array
    {
        $rated = [];
        foreach ($findings as $f) {
            if ($f->severity() !== 'additive') {
                $rated[$f->item['key']] = true;
            }
        }
        $out = [];
        foreach ($usages as $u) {
            if ($u->receiver === null || $u->kind !== 'php-api' || isset($rated[$u->key]) || !isset($items[$u->key])
                || ($u->own === null && $u->plugin === [] && $u->how !== 'inherited-call') || str_ends_with(strtolower($u->key), '::__construct')) {
                continue;
            }
            $use = "{$u->file}:{$u->line}";
            if (isset($out[$u->key])) {
                $out[$u->key]['uses'][$use] = true;
                continue;
            }
            $name = substr($u->key, (int) strrpos($u->key, '::') + 2);
            $now = $new->member($u->receiver, $name);
            $before = self::place($range->package, $range->from, $items[$u->key]);
            if ($now === null || $before === null) {
                continue;
            }
            if ($new->isInterface(substr($u->key, 7, -strlen($name) - 2))) {
                foreach ($u->own === null ? [] : $this->callers($range, substr($u->key, 7, -strlen($name) - 2), $name) as $key => $entry) {
                    $out[$key] ??= $entry + ['calls' => $name, 'uses' => []];
                    $out[$key]['uses'][$use] = true;
                }
                continue;
            }
            if (!$this->sameCode($this->lines($before), $this->lines($now['place'])) && ($entry = $this->entry($u->key, $before, $now['place'])) !== null) {
                $out[$u->key] = $entry + ['uses' => [$use => true]];
            }
        }
        ksort($out, SORT_STRING);
        return array_values(array_map(static function (array $e): array {
            $e['uses'] = array_map(strval(...), array_keys($e['uses']));
            sort($e['uses'], SORT_STRING);
            return $e;
        }, $out));
    }

    /** Changed functions of the package that call an implementation of its interface. @return array<string, array<string, mixed>> */
    private function callers(Range $range, string $interface, string $method): array
    {
        $source = $this->search($range->package);
        if ($source === null) {
            return [];
        }
        $short = substr($interface, (int) strrpos("\\$interface", '\\'));
        $out = [];
        foreach ($source->filesWith($range->package, $range->from, $short) as $path) {
            $old = self::functions((string) $this->file($range->package, $range->from, $path));
            $new = self::functions((string) $this->file($range->package, $range->to, $path));
            foreach ($old as $key => [$first, $last, $calls]) {
                if (!isset($calls[strtolower($method)]) || !isset($new[$key])) {
                    continue;
                }
                $before = ['package' => $range->package, 'version' => $range->from, 'path' => $path, 'line' => $first, 'end' => $last];
                $after = ['version' => $range->to, 'line' => $new[$key][0], 'end' => $new[$key][1]] + $before;
                if (!$this->sameCode($this->lines($before), $this->lines($after)) && ($entry = $this->entry($key, $before, $after)) !== null) {
                    $out[$key] = $entry;
                }
            }
        }
        return $out;
    }

    /** @return array<string, array{0: int, 1: int, 2: array<string, true>}> `method:Class::name` => first and last line, names of the methods it calls */
    private static function functions(string $code): array
    {
        try {
            $stmts = (new \PhpParser\ParserFactory())->createForNewestSupportedVersion()->parse($code) ?? [];
        } catch (\PhpParser\Error) {
            return [];
        }
        $stmts = (new \PhpParser\NodeTraverser(new \PhpParser\NodeVisitor\NameResolver()))->traverse($stmts);
        $finder = new \PhpParser\NodeFinder();
        $out = [];
        foreach ($finder->findInstanceOf($stmts, \PhpParser\Node\Stmt\ClassLike::class) as $class) {
            foreach ($class->namespacedName === null ? [] : $class->getMethods() as $m) {
                $calls = [];
                foreach ($finder->findInstanceOf($m->stmts ?? [], \PhpParser\Node\Expr\MethodCall::class) as $c) {
                    if ($c->name instanceof \PhpParser\Node\Identifier) {
                        $calls[$c->name->toLowerString()] = true;
                    }
                }
                $out["method:{$class->namespacedName}::{$m->name}"] = [$m->name->getStartLine(), $m->getEndLine(), $calls];
            }
        }
        return $out;
    }

    /** @return array<string, mixed>|null */
    private function entry(string $key, ?array $before, ?array $after): ?array
    {
        [$x, $y] = [$this->lines($before), $this->lines($after)];
        if (($before !== null && $x === null) || ($after !== null && $y === null)) {
            return null;
        }
        // code that is gone is shown whole; so is code that is new
        $diff = LineDiff::unified($x ?? [], $y ?? [], $before['line'] ?? 1, $after['line'] ?? 1);
        if ($diff === []) {
            return null;
        }
        $show = static fn (?array $p): ?array => $p === null ? null : ['line' => $p['line'], 'package' => $p['package'], 'path' => $p['path'], 'version' => $p['version']];
        return ['cut' => count($diff) > self::MAX_LINES, 'diff' => implode("\n", array_slice($diff, 0, self::MAX_LINES)), 'from' => $show($before), 'key' => $key, 'to' => $show($after)];
    }

    /** The same apart from comments, white space, and a type that names the null its default already allowed. */
    private function sameCode(?array $x, ?array $y): bool
    {
        if ($x === null || $y === null) {
            return true; // nothing to compare
        }
        $code = static fn (array $lines): string => (string) preg_replace(['~\? (?=[\w\\\\]+ (?:& )?\$\w+ = null\b)~i', '~(?<=[\w\\\\]) \| null(?= (?:& )?\$\w+ = null\b)~i'], '', implode(' ', array_map(static fn (\PhpToken $t): string => $t->text,
            array_filter(\PhpToken::tokenize("<?php\n" . implode("\n", $lines)), static fn (\PhpToken $t): bool => !$t->isIgnorable()))));
        return $code($x) === $code($y);
    }

    /** @return list<string>|null */
    private function lines(?array $place): ?array
    {
        $text = $place === null ? null : $this->file($place['package'], $place['version'], $place['path']);
        return $text === null ? null : array_slice(preg_split('~\r?\n~', $text) ?: [], $place['line'] - 1, $place['end'] === null ? null : $place['end'] - $place['line'] + 1);
    }

    private function file(string $package, string $version, string $path): ?string
    {
        $id = "$package $version $path";
        if (!array_key_exists($id, $this->files)) {
            $this->files[$id] = $this->search($package)?->code($package, $version, $path);
            if ($this->files[$id] === null) {
                $this->without["$package $version"] = true;
            }
        }
        return $this->files[$id];
    }

    private function search(string $package): ?CodeSearch
    {
        try {
            $source = ($this->sources)($package);
        } catch (\RuntimeException) {
            return null;
        }
        return $source instanceof CodeSearch ? $source : null;
    }

    /** @return array{package: string, version: string, path: string, line: int, end: ?int}|null */
    public static function place(string $package, string $version, ?array $source): ?array
    {
        return $source === null ? null : ['package' => $package, 'version' => $version, 'path' => (string) $source['path'], 'line' => max(1, (int) $source['line']), 'end' => isset($source['end_line']) ? (int) $source['end_line'] : null];
    }
}
