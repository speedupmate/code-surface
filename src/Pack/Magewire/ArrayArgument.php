<?php

declare(strict_types=1);

namespace CodeSurface\Pack\Magewire;

use CodeSurface\Check\ExtensionFinding;
use CodeSurface\Extractor\ExtractionContext;
use CodeSurface\Parse\Xml\XmlService;

/**
 * The array form of the `magewire` block argument, `type` and values for properties. Magewire 1 creates the component from
 * it; the resolvers of Magewire 3 only accept a component object.
 */
final class ArrayArgument
{
    public const RULE = 'magewire.layout.array-argument';
    private const XSI = 'http://www.w3.org/2001/XMLSchema-instance';

    /** @return list<ExtensionFinding> */
    public static function find(ExtractionContext $code): array
    {
        $xml = $code->service(XmlService::class);
        $out = [];
        foreach ($code->tree->filesMatching('~(^|/)(layout|page_layout)/([^/]+/)*[^/]+\.xml$~') as $file) {
            $doc = $xml->load($file);
            if (!$doc->ok()) {
                continue;
            }
            foreach ($doc->dom->getElementsByTagName('argument') as $argument) {
                if ($argument->getAttribute('name') !== 'magewire' || $argument->getAttributeNS(self::XSI, 'type') !== 'array') {
                    continue;
                }
                $component = '';
                $values = [];
                foreach (XmlService::children($argument) as $item) {
                    if ($item->getAttribute('name') === 'type') {
                        $component = ltrim(trim($item->textContent), '\\');
                    } else {
                        $values[] = $item->getAttribute('name');
                    }
                }
                $out[] = new ExtensionFinding(self::RULE, 'breaking', $file, max(1, $argument->getLineNo()),
                    'The magewire argument is an array. Magewire 1 creates the component from its type; Magewire 3 only accepts a component object, so the block does not render.',
                    'Give the component itself, with xsi:type="object"; that works in both versions.' . ($values === [] ? '' : ' Pass the other values (' . implode(', ', $values) . ') in another way: as arguments of the block itself, which the component reads from its block.'),
                    ['component' => $component, 'values' => $values]);
            }
        }
        return $out;
    }
}
