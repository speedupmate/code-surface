<?php

declare(strict_types=1);

namespace CodeSurface\Extractor\JsEvents;

use CodeSurface\Parse\Template\TemplateView;
use CodeSurface\Support\Regex;

/**
 * Lexical scanner over the non-PHP text of a template or a .js file. Returns findings with offsets;
 * never returns code.
 *
 * @phpstan-type Finding array{type: 'dispatch'|'listen'|'api', name: string, mechanism?: string, target?: string, role?: string, offset: int}
 */
final class JsScanner
{
    private const NAME = '(?<q>[\'"`])(?<name>(?:\\\\.|(?!\k<q>)[^\\\\])*+)\k<q>';

    /** @return list<array<string, mixed>> */
    public function scan(string $text): array
    {
        $out = [];
        $claimed = [];
        // receiver.dispatchEvent(new CustomEvent('name' | new Event('name'
        if (Regex::matchAll('~(?<recv>[\w$\]\)]+(?:\.[\w$]+)*)?\s*\.\s*dispatchEvent\(\s*new\s+(?:CustomEvent|Event)\(\s*' . self::NAME . '~s', $text, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) > 0) {
            foreach ($m as $x) {
                $claimed[$x['q'][1]] = true;
                $out[] = ['type' => 'dispatch', 'name' => $x['name'][0], 'q' => $x['q'][0], 'mechanism' => 'dispatchEvent', 'target' => self::target($x['recv'][0] ?? ''), 'offset' => $x[0][1]];
            }
        }
        if (Regex::matchAll('~new\s+CustomEvent\(\s*' . self::NAME . '~s', $text, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) > 0) {
            foreach ($m as $x) {
                if (!isset($claimed[$x['q'][1]])) {
                    $out[] = ['type' => 'dispatch', 'name' => $x['name'][0], 'q' => $x['q'][0], 'mechanism' => 'custom-event', 'target' => 'unknown', 'offset' => $x[0][1]];
                }
            }
        }
        if (Regex::matchAll('~\$dispatch\(\s*' . self::NAME . '~s', $text, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) > 0) {
            foreach ($m as $x) {
                $out[] = ['type' => 'dispatch', 'name' => $x['name'][0], 'q' => $x['q'][0], 'mechanism' => 'alpine-dispatch', 'target' => 'element', 'offset' => $x[0][1]];
            }
        }
        if (Regex::matchAll('~(?<recv>[\w$\]\)]+(?:\.[\w$]+)*)?\s*\.\s*addEventListener\(\s*' . self::NAME . '~s', $text, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) > 0) {
            foreach ($m as $x) {
                $out[] = ['type' => 'listen', 'name' => $x['name'][0], 'q' => $x['q'][0], 'mechanism' => 'addEventListener', 'target' => self::target($x['recv'][0] ?? ''), 'offset' => $x[0][1]];
            }
        }
        if (Regex::matchAll('~(?<=[\s"\'\[])(?:@|x-on:)(?<name>[A-Za-z][\w:\-]*)(?<mods>(?:\.[\w-]+)*)(?=\s*=|[\'"]\s*[:(\]])~', $text, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) > 0) {
            foreach ($m as $x) {
                $mods = explode('.', ltrim($x['mods'][0], '.'));
                $target = in_array('window', $mods, true) ? 'window' : (in_array('document', $mods, true) ? 'document' : 'element');
                $out[] = ['type' => 'listen', 'name' => $x['name'][0], 'q' => "'", 'mechanism' => 'alpine-on', 'target' => $target, 'offset' => $x[0][1]];
            }
        }
        // event names that are not literals at all (variables, expressions)
        if (Regex::matchAll('~(?:dispatchEvent\(\s*new\s+(?:CustomEvent|Event)|new\s+CustomEvent|addEventListener|\$dispatch)\(\s*(?![\'"`\s])~', $text, $m, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($m[0] as [$match, $offset]) {
                if (!str_starts_with($match, 'new') || !isset($claimed[$offset + strlen($match)])) {
                    $out[] = ['type' => 'dynamic', 'name' => '', 'offset' => $offset];
                }
            }
        }
        foreach ($this->api($text) as $f) {
            $out[] = $f;
        }
        return $out;
    }

    /** Normalises a captured literal: template substitutions and PHP output become *. Null when no literal prefix. */
    public static function eventName(string $raw, string $quote): ?string
    {
        $name = $raw;
        if ($quote === '`') {
            $name = Regex::replace('~\$\{[^}]*\}~', '*', $name);
        }
        $name = str_replace(TemplateView::PLACEHOLDER, '*', $name);
        $name = Regex::replace('~\*{2,}~', '*', stripcslashes($name));
        if ($name === '' || $name[0] === '*' || preg_match('~\s~', $name) === 1) {
            return null;
        }
        return $name;
    }

    private static function target(string $receiver): string
    {
        $last = strtolower(Regex::replace('~^.*\.~', '', $receiver));
        return match (true) {
            $last === 'window' => 'window',
            $last === 'document' => 'document',
            $receiver === '' => 'unknown',
            default => 'element',
        };
    }

    /** @return list<array<string, mixed>> */
    private function api(string $text): array
    {
        $out = [];
        foreach (Patterns::apiRoots() as $root) {
            $r = preg_quote($root, '~');
            // used / assigned member paths
            if (Regex::matchAll('~(?<![\w$.])(?:window\??\.)?' . $r . '((?:\??\.[A-Za-z_$][\w$]*)+)(?<assign>\s*=(?![=>]))?~', $text, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) > 0) {
                foreach ($m as $x) {
                    $segments = array_slice(explode('.', str_replace('?.', '.', ltrim($x[1][0], '?.'))), 0, Patterns::API_MAX_SEGMENTS - 1);
                    $path = $root . '.' . implode('.', $segments);
                    $assign = isset($x['assign']) && $x['assign'][1] >= 0 && $x['assign'][0] !== '';
                    $out[] = ['type' => 'api', 'name' => $path, 'role' => $assign && count(explode('.', ltrim($x[1][0], '?.'))) <= Patterns::API_MAX_SEGMENTS - 1 ? 'defined' : 'used', 'offset' => $x[0][1]];
                    if ($assign && ($brace = self::objectStart($text, $x[0][1] + strlen($x[0][0])))) {
                        array_push($out, ...self::objectKeys($text, $brace, $path));
                    }
                }
            }
            // const/let/var root = { ... } and window.root = { ... }
            if (Regex::matchAll('~(?:(?:const|let|var)\s+|window\.)' . $r . '\s*=\s*(?=\{)~', $text, $m, PREG_OFFSET_CAPTURE) > 0) {
                foreach ($m[0] as [$match, $offset]) {
                    array_push($out, ...self::objectKeys($text, $offset + strlen($match), $root));
                }
            }
        }
        return $out;
    }

    /**
     * Plain alias assignments `[window.]A = [window.]B;` (A, B identifiers), used to follow an API root to
     * the object that defines it (`window.A = window.B`, `window.B = C`).
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function aliasEdges(string $text): array
    {
        $out = [];
        if (Regex::matchAll('~(?<![\w$.])(?:window\.)?([A-Za-z_$][\w$]*)\s*=\s*(?:window\.)?([A-Za-z_$][\w$]*)\s*(?:;|\R)~', $text, $m, PREG_SET_ORDER) > 0) {
            foreach ($m as $x) {
                $out[] = [$x[1], $x[2]];
            }
        }
        return $out;
    }

    /**
     * Keys of an object literal assigned to `name` (`var|let|const name = {` or `window.name = {`), recorded
     * under `rootPath` as defined API paths.
     *
     * @return list<array<string, mixed>>
     */
    public function objectDefinitions(string $text, string $name, string $rootPath): array
    {
        $out = [];
        if (Regex::matchAll('~(?:(?:var|let|const)\s+|window\.)' . preg_quote($name, '~') . '\s*=\s*(?=\{)~', $text, $m, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($m[0] as [$match, $offset]) {
                array_push($out, ...self::objectKeys($text, $offset + strlen($match), $rootPath));
            }
        }
        return $out;
    }

    private static function objectStart(string $text, int $pos): ?int
    {
        while ($pos < strlen($text) && ctype_space($text[$pos])) {
            $pos++;
        }
        return ($text[$pos] ?? '') === '{' ? $pos : null;
    }

    /**
     * Keys of an object literal and of object literals nested as property values, up to API_MAX_SEGMENTS.
     *
     * @return list<array<string, mixed>>
     */
    private static function objectKeys(string $text, int $start, string $rootPath): array
    {
        $out = [];
        $len = strlen($text);
        $frames = [];
        $paren = 0;
        $pending = $rootPath;
        $expectKey = false;
        for ($i = $start; $i < $len; $i++) {
            $c = $text[$i];
            if ($c === '/' && ($text[$i + 1] ?? '') === '/') {
                $nl = strpos($text, "\n", $i);
                $i = $nl === false ? $len : $nl;
                continue;
            }
            if ($c === '/' && ($text[$i + 1] ?? '') === '*') {
                $end = strpos($text, '*/', $i + 2);
                $i = $end === false ? $len : $end + 1;
                continue;
            }
            if ($expectKey && ($c === '"' || $c === "'")
                && preg_match('~\G([\'"])([A-Za-z_$][\w$]*)\1\s*:~A', $text, $q, 0, $i) === 1) {
                $expectKey = false;
                $path = ($frames[count($frames) - 1]['path'] ?? $rootPath) . '.' . $q[2];
                if (count(explode('.', $path)) <= Patterns::API_MAX_SEGMENTS) {
                    $out[] = ['type' => 'api', 'name' => $path, 'role' => 'defined', 'offset' => $i];
                    if ($brace = self::objectStart($text, $i + strlen($q[0]))) {
                        $pending = $path;
                        $i = $brace - 1;
                        continue;
                    }
                }
                $i += strlen($q[0]) - 1;
                continue;
            }
            if ($c === '"' || $c === "'" || $c === '`') {
                for ($i++; $i < $len && $text[$i] !== $c; $i++) {
                    if ($text[$i] === '\\') {
                        $i++;
                    }
                }
                $expectKey = false;
                continue;
            }
            if ($c === '(' || $c === '[') {
                $paren++;
                continue;
            }
            if ($c === ')' || $c === ']') {
                $paren--;
                continue;
            }
            if ($c === '{') {
                $frames[] = ['path' => $pending, 'paren' => $paren];
                $expectKey = $pending !== null;
                $pending = null;
                continue;
            }
            if ($c === '}') {
                array_pop($frames);
                if ($frames === []) {
                    break;
                }
                $expectKey = false;
                continue;
            }
            $top = $frames[count($frames) - 1] ?? null;
            if ($c === ',' && $top !== null && $top['path'] !== null && $paren === $top['paren']) {
                $expectKey = true;
                continue;
            }
            if ($expectKey && substr_compare($text, TemplateView::PLACEHOLDER, $i, strlen(TemplateView::PLACEHOLDER)) === 0) {
                $i += strlen(TemplateView::PLACEHOLDER) - 1;
                continue;
            }
            if ($expectKey && !ctype_space($c)) {
                $expectKey = false;
                if (preg_match('~\G(?:(?:async|get|set|static)\s+)?\*?\s*([A-Za-z_$][\w$]*)\s*([:(,}])~A', $text, $k, 0, $i) === 1) {
                    if ($k[2] === ',' || $k[2] === '}') {
                        // shorthand property `name,` / `name }`
                        $path = $top['path'] . '.' . $k[1];
                        if (count(explode('.', $path)) <= Patterns::API_MAX_SEGMENTS) {
                            $out[] = ['type' => 'api', 'name' => $path, 'role' => 'defined', 'offset' => $i];
                        }
                        $i += strlen($k[0]) - 2;
                        continue;
                    }
                    $path = $top['path'] . '.' . $k[1];
                    if (count(explode('.', $path)) <= Patterns::API_MAX_SEGMENTS) {
                        $out[] = ['type' => 'api', 'name' => $path, 'role' => 'defined', 'offset' => $i];
                        if ($k[2] === ':' && ($brace = self::objectStart($text, $i + strlen($k[0])))) {
                            $pending = $path;
                            $i = $brace - 1;
                            continue;
                        }
                    }
                    $i += strlen($k[0]) - 1;
                    if ($k[2] === '(') {
                        $paren++;
                    }
                }
            }
        }
        return $out;
    }
}
