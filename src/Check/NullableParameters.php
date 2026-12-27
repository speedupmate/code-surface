<?php

declare(strict_types=1);

namespace CodeSurface\Check;

use CodeSurface\Extractor\ExtractionContext;
use CodeSurface\Parse\Php\PhpParseService;
use CodeSurface\Version\Constraints;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;

/**
 * `X $a = null` without `?X`: PHP 8.4 reports it as deprecated when it loads the file, and Magento turns that report into an
 * exception.
 */
final class NullableParameters
{
    /** @return list<ExtensionFinding> for a target that runs on the PHP versions of this constraint */
    public static function find(ExtractionContext $code, ?string $targetPhp, string $label): array
    {
        $lines = $targetPhp === null || !Constraints::isValid($targetPhp) ? [] : Constraints::phpLines($targetPhp) ?? [];
        $from84 = array_filter($lines, static fn (string $l): bool => version_compare($l, '8.4', '>='));
        if ($from84 === []) {
            return [];
        }
        $php = $code->service(PhpParseService::class);
        $out = [];
        foreach ($php->phpFiles() as $file) {
            $parsed = $php->parse($file);
            foreach ($parsed->ok() ? (new NodeFinder())->findInstanceOf($parsed->stmts, Node\Param::class) : [] as $p) {
                if (!self::implicit($p) || !$p->var instanceof Expr\Variable || !is_string($p->var->name)) {
                    continue;
                }
                $out[] = new ExtensionFinding('extension.php.implicitly-nullable', count($from84) === count($lines) ? 'breaking' : 'possibly-breaking', $file, $p->getStartLine(),
                    "\${$p->var->name} is null by default, but its type does not allow null. PHP 8.4 reports that as deprecated, which Magento turns into an exception ($label runs on PHP " . implode(', ', $lines) . ').',
                    'Add null to the type, e.g. `?Type`; that works in every supported PHP version.', ['parameter' => $p->var->name, 'target_php' => $targetPhp]);
            }
        }
        return $out;
    }

    private static function implicit(Node\Param $p): bool
    {
        if ($p->type === null || $p->type instanceof Node\NullableType || !$p->default instanceof Expr\ConstFetch || $p->default->name->toLowerString() !== 'null') {
            return false;
        }
        foreach ($p->type instanceof Node\UnionType ? $p->type->types : [$p->type] as $t) {
            if (($t instanceof Node\Identifier || $t instanceof Node\Name) && in_array($t->toLowerString(), ['null', 'mixed'], true)) {
                return false;
            }
        }
        return true;
    }
}
