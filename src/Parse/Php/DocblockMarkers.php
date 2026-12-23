<?php

declare(strict_types=1);

namespace CodeSurface\Parse\Php;

use CodeSurface\Snapshot\StringCap;
use PhpParser\Node;

/**
 * `api` and `deprecated` from a docblock and from #[\Deprecated]. Nothing else of a docblock is read.
 */
final class DocblockMarkers
{
    /**
     * @param list<Node\AttributeGroup> $attrGroups
     * @return array{api: bool, deprecated: ?string}
     */
    public static function of(Node $node, array $attrGroups = []): array
    {
        $doc = $node->getDocComment()?->getText() ?? '';
        $api = preg_match('~@api\b~', $doc) === 1;
        $deprecated = null;
        if (preg_match('~@deprecated\b([^\r\n]*)~', $doc, $m) === 1) {
            $deprecated = StringCap::apply(trim((string) preg_replace('~\*/\s*$~', '', $m[1]), " \t*"));
        }
        foreach ($attrGroups as $g) {
            foreach ($g->attrs as $a) {
                if (strcasecmp($a->name->toString(), 'Deprecated') === 0 && $deprecated === null) {
                    $deprecated = '';
                    foreach ($a->args as $arg) {
                        $isMessage = $arg->name === null ? $arg === $a->args[0] : $arg->name->toString() === 'message';
                        if ($isMessage && $arg->value instanceof Node\Scalar\String_) {
                            $deprecated = StringCap::apply(trim($arg->value->value));
                        }
                    }
                }
            }
        }
        return ['api' => $api, 'deprecated' => $deprecated];
    }
}
