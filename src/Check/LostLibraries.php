<?php

declare(strict_types=1);

namespace CodeSurface\Check;

use CodeSurface\Extractor\ExtractionContext;
use CodeSurface\Parse\Php\PhpParseService;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * PHP libraries a release installed and the next one does not, although the extension uses their classes without requiring
 * them. Reported is code that loads the class: a type, a catch or an instanceof works without it.
 */
final class LostLibraries
{
    /**
     * @param array<string, list<string>> $before package => its namespaces, in the from-release
     * @param array<string, list<string>> $after
     * @param array<string, string> $requires what the extension requires itself
     * @return list<ExtensionFinding>
     */
    public static function find(ExtractionContext $code, array $before, array $after, array $requires, string $label): array
    {
        $kept = array_filter(array_merge(...array_values($after)), static fn (string $ns): bool => $ns !== '');
        $lost = [];
        foreach (array_diff_key($before, $after, $requires) as $package => $namespaces) {
            foreach ($namespaces as $ns) {
                if ($ns !== '') {
                    $lost[$ns] = $package;
                }
            }
        }
        if ($lost === []) {
            return [];
        }
        uksort($lost, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $php = $code->service(PhpParseService::class);
        $out = [];
        foreach ($php->phpFiles() as $file) {
            $parsed = $php->parse($file);
            if (!$parsed->ok()) {
                continue;
            }
            [$loaded, $tested] = self::classes($parsed->stmts ?? []);
            foreach ($loaded as $class => $line) {
                if (isset($tested[strtolower($class)]) || self::under($class, $kept) !== null) {
                    continue;
                }
                $ns = self::under($class, array_keys($lost));
                if ($ns !== null) {
                    $out[] = new ExtensionFinding('extension.library.not-installed', 'possibly-breaking', $file, $line,
                        "$class belongs to {$lost[$ns]}, which $label no longer installs, and composer.json does not require it. Unless another package brings it, the class is not found.",
                        "Use what $label uses instead, or require {$lost[$ns]} in composer.json.", ['class' => $class, 'package' => $lost[$ns]]);
                }
            }
        }
        return $out;
    }

    /**
     * @param array<Node> $stmts
     * @return array{0: array<string, int>, 1: array<string, true>} classes the code loads => first line; classes it tests for first, in lower case
     */
    private static function classes(array $stmts): array
    {
        $names = [];
        $tested = [];
        foreach ((new NodeFinder())->find($stmts, static fn (Node $n): bool => true) as $n) {
            if ($n instanceof Expr\FuncCall && $n->name instanceof Node\Name && in_array($n->name->getLast(), ['class_exists', 'interface_exists'], true)) {
                $arg = $n->args[0] ?? null;
                $value = $arg instanceof Node\Arg ? $arg->value : null;
                $class = $value instanceof Node\Scalar\String_ ? $value->value : ($value instanceof Expr\ClassConstFetch && $value->class instanceof Node\Name ? $value->class->toString() : '');
                $tested[strtolower(ltrim($class, '\\'))] = true;
            }
            $found = match (true) {
                $n instanceof Expr\New_, $n instanceof Expr\StaticCall, $n instanceof Expr\StaticPropertyFetch => [$n->class],
                $n instanceof Expr\ClassConstFetch => $n->name instanceof Node\Identifier && $n->name->toLowerString() === 'class' ? [] : [$n->class],
                $n instanceof Stmt\Class_ => [$n->extends, ...$n->implements],
                $n instanceof Stmt\Interface_ => $n->extends,
                $n instanceof Stmt\Enum_ => $n->implements,
                $n instanceof Stmt\TraitUse => $n->traits,
                // the object manager creates what a constructor asks for
                $n instanceof Stmt\ClassMethod && $n->name->toLowerString() === '__construct' => array_map(static fn (Node\Param $p): ?Node => $p->default === null ? $p->type : null, $n->params),
                default => [],
            };
            foreach ($found as $name) {
                if ($name instanceof Node\Name && !$name->isSpecialClassName()) {
                    $names[$name->toString()] = min($names[$name->toString()] ?? PHP_INT_MAX, max(1, $name->getStartLine()));
                }
            }
        }
        return [$names, $tested];
    }

    /** The first of these namespaces the class is in. @param array<string> $namespaces */
    private static function under(string $class, array $namespaces): ?string
    {
        foreach ($namespaces as $ns) {
            if (str_starts_with(strtolower($class), strtolower($ns))) {
                return $ns;
            }
        }
        return null;
    }
}
