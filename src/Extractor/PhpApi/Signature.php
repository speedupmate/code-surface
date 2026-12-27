<?php

declare(strict_types=1);

namespace CodeSurface\Extractor\PhpApi;

use CodeSurface\Parse\Php\CanonicalPrinter;
use CodeSurface\Snapshot\Obj;
use PhpParser\Node;

/**
 * Parameter lists as `params` (ordered). Shared by php-api and the rule packs' readers.
 */
final class Signature
{
    /** The parts of a php-api method item that decide whether it fits another method. @return array<string, mixed> */
    public static function of(Node\Stmt\ClassMethod $m): array
    {
        $printer = new CanonicalPrinter();
        return [
            'abstract' => $m->isAbstract(), 'final' => $m->isFinal(), 'static' => $m->isStatic(),
            'params' => array_map(static fn (Obj $p): array => (array) json_decode(\CodeSurface\Snapshot\CanonicalJson::encode($p), true), self::params($m->params, $printer, true)),
            'return_type' => $printer->typeCapped($m->returnType),
            'visibility' => $m->isPrivate() ? 'private' : ($m->isProtected() ? 'protected' : 'public'),
        ];
    }

    /** @param list<Node\Param> $params @param bool $capTypes long types as lists of their members (php-api 5) @return list<Obj> */
    public static function params(array $params, CanonicalPrinter $printer, bool $capTypes = false): array
    {
        $out = [];
        foreach ($params as $p) {
            $promoted = null;
            if ($p->isPromoted()) {
                $promoted = $p->isPrivate() ? 'private' : ($p->isProtected() ? 'protected' : 'public');
            }
            $out[] = new Obj([
                'by_ref' => $p->byRef,
                'default' => $printer->expr($p->default),
                'name' => $p->var instanceof Node\Expr\Variable && is_string($p->var->name) ? $p->var->name : '?',
                'promoted' => $promoted,
                'type' => $capTypes ? $printer->typeCapped($p->type) : $printer->type($p->type),
                'variadic' => $p->variadic,
            ]);
        }
        return $out;
    }
}
