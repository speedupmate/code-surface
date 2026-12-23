<?php

declare(strict_types=1);

namespace CodeSurface\Runtime;

use PhpParser\ConstExprEvaluationException;
use PhpParser\ConstExprEvaluator;
use PhpParser\Node\Expr;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PhpParser\ParserFactory;

/**
 * config.php: PHP in form, but read as data and never run. It holds `return [...]` of plain values, and before that
 * variables with plain values (`$t = '/opt/toolsets';`), which strings can use ("$t/x").
 */
final class ConfigFile
{
    /** @return array<string, mixed> */
    public static function parse(string $file, string $code): array
    {
        /** @var \ArrayObject<string, mixed> $vars */
        $vars = new \ArrayObject();
        $evaluator = null;
        $evaluator = new ConstExprEvaluator(static function (Expr $e) use ($vars, &$evaluator, $file): mixed {
            if ($e instanceof Expr\Variable && is_string($e->name) && $vars->offsetExists($e->name)) {
                return $vars[$e->name];
            }
            if ($e instanceof Scalar\InterpolatedString) {
                $s = '';
                foreach ($e->parts as $p) {
                    $s .= $p instanceof InterpolatedStringPart ? $p->value : $evaluator?->evaluateDirectly($p);
                }
                return $s;
            }
            if ($e instanceof Scalar\MagicConst\Dir) {
                return dirname((string) realpath($file));
            }
            throw new ConstExprEvaluationException('not a plain value');
        });
        try {
            foreach ((new ParserFactory())->createForNewestSupportedVersion()->parse($code) ?? [] as $s) {
                if ($s instanceof Stmt\Return_ && $s->expr !== null) {
                    $c = $evaluator->evaluateDirectly($s->expr);
                    return is_array($c) ? $c : throw new \InvalidArgumentException("$file must return an array");
                }
                if ($s instanceof Stmt\Expression && $s->expr instanceof Expr\Assign && $s->expr->var instanceof Expr\Variable && is_string($s->expr->var->name)) {
                    $vars[$s->expr->var->name] = $evaluator->evaluateDirectly($s->expr->expr);
                } elseif (!$s instanceof Stmt\Declare_ && !$s instanceof Stmt\Nop) {
                    throw new \InvalidArgumentException("$file line {$s->getStartLine()}: only variables with plain values and `return [...]` are read, nothing is run");
                }
            }
        } catch (ConstExprEvaluationException | \PhpParser\Error $e) {
            throw new \InvalidArgumentException("$file: only plain values are read, nothing is run ({$e->getMessage()})", 0, $e);
        }
        throw new \InvalidArgumentException("$file must return an array");
    }
}
