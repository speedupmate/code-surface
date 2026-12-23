<?php

declare(strict_types=1);

namespace CodeSurface\Parse\Php;

use CodeSurface\Extractor\ExtractionContext;
use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Every named class-like of the package, with ancestor chains inside the package.
 */
final class ClassIndex
{
    /** @var array<string, ClassInfo> lower-cased FQCN => info */
    private ?array $byName = null;

    public function __construct(private readonly ExtractionContext $context)
    {
    }

    /** @return array<string, ClassInfo> FQCN => info, sorted by FQCN */
    public function all(): array
    {
        $out = [];
        foreach ($this->index() as $info) {
            $out[$info->fqcn] = $info;
        }
        ksort($out, SORT_STRING);
        return $out;
    }

    public function get(string $fqcn): ?ClassInfo
    {
        return $this->index()[strtolower(ltrim($fqcn, '\\'))] ?? null;
    }

    /**
     * Parent chain inside the package, nearest first, and the first ancestor outside the package.
     *
     * @return array{chain: list<ClassInfo>, external: ?string}
     */
    public function ancestors(string $fqcn): array
    {
        $chain = [];
        $seen = [strtolower($fqcn) => true];
        $current = $this->get($fqcn);
        while ($current !== null && $current->parent !== null) {
            $key = strtolower($current->parent);
            if (isset($seen[$key])) {
                break;
            }
            $seen[$key] = true;
            $next = $this->get($current->parent);
            if ($next === null) {
                return ['chain' => $chain, 'external' => $current->parent];
            }
            $chain[] = $next;
            $current = $next;
        }
        return ['chain' => $chain, 'external' => null];
    }

    /** @return array<string, ClassInfo> */
    private function index(): array
    {
        if ($this->byName !== null) {
            return $this->byName;
        }
        $this->byName = [];
        $php = $this->context->service(PhpParseService::class);
        $finder = new NodeFinder();
        foreach ($php->phpFiles() as $file) {
            $parsed = $php->parse($file);
            if (!$parsed->ok()) {
                continue;
            }
            /** @var list<Stmt\ClassLike> $classes */
            $classes = $finder->findInstanceOf($parsed->stmts, Stmt\ClassLike::class);
            foreach ($classes as $node) {
                if ($node->namespacedName === null) {
                    continue;
                }
                $fqcn = $node->namespacedName->toString();
                $key = strtolower($fqcn);
                if (isset($this->byName[$key])) {
                    continue;
                }
                $this->byName[$key] = new ClassInfo(
                    $fqcn,
                    self::typeOf($node),
                    $file,
                    $node,
                    $node instanceof Stmt\Class_ && $node->extends !== null ? $node->extends->toString() : null,
                    self::names($node instanceof Stmt\Interface_ ? $node->extends : ($node instanceof Stmt\Class_ || $node instanceof Stmt\Enum_ ? $node->implements : [])),
                    self::traitsOf($node),
                );
            }
        }
        return $this->byName;
    }

    /** @return 'class'|'interface'|'trait'|'enum' */
    public static function typeOf(Stmt\ClassLike $node): string
    {
        return match (true) {
            $node instanceof Stmt\Interface_ => 'interface',
            $node instanceof Stmt\Trait_ => 'trait',
            $node instanceof Stmt\Enum_ => 'enum',
            default => 'class',
        };
    }

    /** @param list<Node\Name> $names @return list<string> */
    private static function names(array $names): array
    {
        return array_map(static fn (Node\Name $n): string => $n->toString(), $names);
    }

    /** @return list<string> */
    private static function traitsOf(Stmt\ClassLike $node): array
    {
        $out = [];
        foreach ($node->stmts as $s) {
            if ($s instanceof Stmt\TraitUse) {
                foreach ($s->traits as $t) {
                    $out[] = $t->toString();
                }
            }
        }
        return $out;
    }
}
