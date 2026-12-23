<?php

declare(strict_types=1);

namespace CodeSurface\Parse\Php;

use CodeSurface\Snapshot\StringCap;
use PhpParser\Node;
use PhpParser\PrettyPrinter\Standard;

/**
 * The only place that turns AST into attribute strings:
 * resolved names without a leading backslash, short arrays, one line, no comments, capped.
 */
final class CanonicalPrinter extends Standard
{
    public function __construct()
    {
        parent::__construct(['shortArraySyntax' => true]);
    }

    public function type(?Node $type): ?string
    {
        return $type === null ? null : $this->node($type);
    }

    /**
     * A native type for a snapshot attribute: the type string within the attribute cap; a longer union
     * (`getConfigItem(): A|B|C|…` in Payment Services) as the list of its members, each one short, nothing lost.
     *
     * @return string|list<string>|null
     */
    public function typeCapped(?Node $type): string|array|null
    {
        $s = $this->type($type);
        if ($s === null || strlen($s) <= StringCap::LIMIT) {
            return $s;
        }
        $parts = [];
        $depth = 0;
        $cur = '';
        foreach (str_split($s) as $ch) {
            $depth += $ch === '(' ? 1 : ($ch === ')' ? -1 : 0);
            if ($ch === '|' && $depth === 0) {
                $parts[] = trim($cur);
                $cur = '';
                continue;
            }
            $cur .= $ch;
        }
        $parts[] = trim($cur);
        return array_values(array_map(static fn (string $p): string => StringCap::apply($p), array_filter($parts, static fn (string $p): bool => $p !== '')));
    }

    public function expr(?Node\Expr $expr): ?string
    {
        return $expr === null ? null : StringCap::apply($this->node($expr));
    }

    /** Attribute as "FQCN" or "FQCN(args)", capped. */
    public function attribute(Node\Attribute $attribute): string
    {
        $name = $attribute->name->toString();
        if ($attribute->args === []) {
            return StringCap::apply($name);
        }
        $args = array_map(fn (Node\Arg $a): string => $this->node($a), $attribute->args);
        return StringCap::apply($name . '(' . implode(', ', $args) . ')');
    }

    /** @param list<Node\AttributeGroup> $groups @return list<string> */
    public function attributes(array $groups): array
    {
        $out = [];
        foreach ($groups as $g) {
            foreach ($g->attrs as $a) {
                $out[] = $this->attribute($a);
            }
        }
        sort($out, SORT_STRING);
        return $out;
    }

    private function node(Node $node): string
    {
        $this->resetState();
        $out = $this->p($node);
        return trim((string) preg_replace('~\s*\R\s*~', ' ', $out));
    }

    protected function pName_FullyQualified(Node\Name\FullyQualified $node): string
    {
        return $node->toString();
    }

    protected function pComments(array $comments): string
    {
        return '';
    }

    protected function pMaybeMultiline(array $nodes, bool $trailingComma = false): string
    {
        return $this->pCommaSeparated($nodes);
    }
}
