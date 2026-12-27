<?php

declare(strict_types=1);

namespace CodeSurface\Extractor;

use CodeSurface\Pack\Pack;
use CodeSurface\Pack\Packs;
use CodeSurface\Snapshot\Kind;

/**
 * The extractors a build runs. One line per extractor, then those of the rule packs.
 */
final class DefaultExtractors
{
    /** @return list<Extractor> */
    public static function all(): array
    {
        $own = [
            new PhpApi\PhpApiExtractor(),
            new Layout\LayoutExtractor(),
            new Templates\TemplatesExtractor(),
            new JsEvents\JsEventsExtractor(\CodeSurface\Package\PackageConfig::load()),
            new MagentoEvents\MagentoEventsExtractor(),
            new Config\ConfigExtractor(),
            new Di\DiExtractor(),
            new Routes\RoutesExtractor(),
            new DbSchema\DbSchemaExtractor(),
            new Cron\CronExtractor(),
            new WebApi\WebApiExtractor(),
            new GraphQl\GraphQlExtractor(),
            new Acl\AclExtractor(),
            new Queue\QueueExtractor(),
            ...Packs::merge(static fn (Pack $p): array => $p->extractors()),
        ];
        foreach (Packs::missing() as $pack) {
            foreach ($pack['kinds'] as $kind => $k) {
                $own[] = new AbsentPackExtractor(Kind::from($kind), $k['file'], $pack['label']);
            }
        }
        return $own;
    }

    public static function registry(): ExtractorRegistry
    {
        return new ExtractorRegistry(self::all());
    }
}
