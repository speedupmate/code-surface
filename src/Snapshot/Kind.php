<?php

declare(strict_types=1);

namespace CodeSurface\Snapshot;

use CodeSurface\Pack\Pack;
use CodeSurface\Pack\Packs;

/**
 * A surface kind: the tool's own, those of the rule packs, and those of known packs that are not installed
 * (config/packs.php), so data is the same with and without them. One object per id: compare with ===.
 */
final class Kind
{
    private const OWN = ['acl', 'cron', 'db-schema', 'graphql', 'queue', 'webapi', 'php-api', 'layout', 'templates', 'js-events', 'magento-events', 'config', 'di', 'routes'];

    /** @var array<string, self> */
    private static array $kinds = [];

    private function __construct(public readonly string $value)
    {
    }

    public static function from(string $id): self
    {
        if (!in_array($id, self::ids(), true)) {
            throw new \ValueError("\"$id\" is not a kind of this tool or its rule packs");
        }
        return self::$kinds[$id] ??= new self($id);
    }

    public static function phpApi(): self
    {
        return self::from('php-api');
    }

    public static function layout(): self
    {
        return self::from('layout');
    }

    public static function templates(): self
    {
        return self::from('templates');
    }

    public static function jsEvents(): self
    {
        return self::from('js-events');
    }

    public static function magentoEvents(): self
    {
        return self::from('magento-events');
    }

    public static function config(): self
    {
        return self::from('config');
    }

    public static function di(): self
    {
        return self::from('di');
    }

    public static function routes(): self
    {
        return self::from('routes');
    }

    /** @var list<string>|null */
    private static ?array $ids = null;

    /** Forgets the list (the packs changed). */
    public static function reset(): void
    {
        self::$ids = null;
    }

    /** @return list<string> kind ids in byte order */
    public static function ids(): array
    {
        if (self::$ids === null) {
            $ids = [...self::OWN, ...array_keys(Packs::merge(static fn (Pack $p): array => $p->kinds()))];
            foreach (Packs::missing() as $pack) {
                array_push($ids, ...array_keys($pack['kinds']));
            }
            sort($ids, SORT_STRING);
            self::$ids = $ids;
        }
        return self::$ids;
    }
}
