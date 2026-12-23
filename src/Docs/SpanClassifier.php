<?php

declare(strict_types=1);

namespace CodeSurface\Docs;

/**
 * Identifier forms that upgrade notes use. Returns null for spans that must never link (directives, versions,
 * types, plain words).
 */
final class SpanClassifier
{
    private const KEYWORDS = ['array', 'null', 'string', 'int', 'bool', 'true', 'false', 'void', 'mixed', 'self', 'static', 'callable', 'object', 'float', 'iterable', 'never', 'parent'];
    private const CLASS_RE = '[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*';

    public static function classify(string $raw): ?Span
    {
        $s = trim($raw, " \t\"'");
        if ($s === '' || str_contains($s, ' ') && !str_starts_with($s, '<') && !preg_match('~^' . self::CLASS_RE . '::~', $s)) {
            return null;
        }
        if (preg_match('~^(wire:|x-|@|\$wire|\d)~', $s) === 1 || in_array(strtolower($s), self::KEYWORDS, true)) {
            return null;
        }
        if (str_starts_with($s, '<')) {
            return preg_match('~\bhandle="([a-z0-9_]+)"~', $s, $m) === 1 ? new Span('snake', $m[1], $raw) : null;
        }
        if (preg_match('~^\\\\?(' . self::CLASS_RE . ')::(\$?[A-Za-z_][A-Za-z0-9_]*)(\(.*\))?(:\s*\S+)?$~s', $s, $m) === 1) {
            return new Span('member', ltrim($m[1], '\\'), $raw, $m[2]);
        }
        if (str_ends_with($s, '.phtml')) {
            return new Span('template', $s, $raw);
        }
        if (preg_match('~^\\\\?[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)+$~', $s) === 1) {
            return new Span('fqcn', ltrim($s, '\\'), $raw);
        }
        if (preg_match('~^(window\.)?([A-Za-z_][\w$]*(\.[A-Za-z_][\w$]*)+)(\(\))?$~', $s, $m) === 1 && preg_match('~^[A-Za-z]~', $m[2]) === 1
            && !preg_match('~\.(php|phtml|xml|md|js|json|css)$~', $m[2])) {
            return new Span('js-api', $m[2], $raw);
        }
        if (preg_match('~^[a-z][\w-]*(:[\w*<>-]+)+$~', $s) === 1) {
            return new Span('js-event', (string) preg_replace('~<[^>]+>~', '*', $s), $raw);
        }
        if (preg_match('~^[a-z0-9_]+(/[a-z0-9_*]+){2,}$~', $s) === 1) {
            return new Span('config', $s, $raw);
        }
        if (preg_match('~^[a-z0-9][a-z0-9_.-]*/[a-z0-9][a-z0-9_.-]*$~', $s) === 1) {
            return new Span('package', $s, $raw);
        }
        if (preg_match('~^[a-z][a-z0-9]*(_[a-z0-9<>*]+)+$~', $s) === 1) {
            return new Span('snake', (string) preg_replace('~<[^>]+>~', '*', $s), $raw);
        }
        if (preg_match('~^[A-Z][a-z0-9]+([A-Z][a-z0-9]*)+$~', $s) === 1) {
            return new Span('short-class', $s, $raw);
        }
        return null;
    }
}
