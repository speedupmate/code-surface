<?php

declare(strict_types=1);

namespace CodeSurface\Diff\Rules;

use CodeSurface\Diff\ChangeType;
use CodeSurface\Diff\Classification;
use CodeSurface\Diff\Classifier;
use CodeSurface\Diff\DiffContext;
use CodeSurface\Diff\PackageRequireChange;
use CodeSurface\Diff\Severity;
use CodeSurface\Pack\Pack;
use CodeSurface\Pack\Packs;
use CodeSurface\Snapshot\Kind;

/**
 * The severity rule table (docs/diff-rules.md): one KindRules per kind plus package rules.
 */
final class RuleBook implements Classifier
{
    /** Usages per kind of the tool; packs name those of theirs. */
    public const KIND_USAGES = [
        'php-api' => ['call', 'override', 'reference'],
        'layout' => ['reference', 'render'],
        'templates' => ['reference', 'render'],
        'js-events' => ['call', 'listen', 'render'],
        'magento-events' => ['listen', 'reference'],
        'config' => ['call', 'reference'],
        'di' => ['override', 'reference'],
        'routes' => ['override', 'reference'],
        'db-schema' => ['override', 'reference'],
        'acl' => ['override', 'reference'],
        'cron' => ['override', 'reference'],
        'graphql' => ['override', 'reference'],
        'queue' => ['override', 'reference'],
        'webapi' => ['override', 'reference'],
    ];

    /** @var array<string, KindRules> */
    private array $kinds = [];

    /** @param array<string, KindRules> $kinds kind value => rules; missing kinds use GenericRules */
    public function __construct(array $kinds = [], private readonly ?PackageRules $package = null)
    {
        $all = self::KIND_USAGES + Packs::merge(static fn (Pack $p): array => $p->kinds());
        foreach (Packs::missing() as $pack) {
            $all += array_map(static fn (array $k): array => $k['usages'], $pack['kinds']);
        }
        foreach ($all as $kind => $usages) {
            $this->kinds[$kind] = $kinds[$kind] ?? new GenericRules($kind, $usages);
        }
    }

    public static function default(): self
    {
        return new self([
            'php-api' => new PhpApiRules(),
            'layout' => new LayoutRules(),
            'templates' => new TemplatesRules(),
            'js-events' => new JsEventsRules(),
            'magento-events' => new MagentoEventsRules(),
            'config' => new ConfigRules(),
            'di' => new DiRules(),
            'routes' => new RoutesRules(),
            'db-schema' => new DbSchemaRules(),
            'acl' => new AclRules(),
            'cron' => new CronRules(),
            'graphql' => new GraphQlRules(),
            'queue' => new QueueRules(),
            'webapi' => new WebApiRules(),
        ] + Packs::merge(static fn (Pack $p): array => $p->rules()), new PackageRules());
    }

    public function has(string $ruleId): bool
    {
        return in_array($ruleId, $this->allRuleIds(), true);
    }

    /** @return list<string> */
    public function allRuleIds(): array
    {
        $ids = [];
        foreach ($this->kinds as $k) {
            array_push($ids, ...$k->ruleIds());
        }
        array_push($ids, ...($this->package ?? new PackageRules())->ruleIds());
        sort($ids, SORT_STRING);
        return array_values(array_unique($ids));
    }

    public function usages(Kind $kind, string $itemType): array
    {
        return $this->kinds[$kind->value]->usages($itemType);
    }

    public function classify(Kind $kind, string $type, ChangeType $change, ?array $before, ?array $after, array $deltas, DiffContext $ctx, string $key): Classification
    {
        return $this->kinds[$kind->value]->classify($type, $change, $before, $after, $deltas, $ctx, $key);
    }

    public function packageRequire(string $package, ?string $before, ?string $after): PackageRequireChange
    {
        return ($this->package ?? new PackageRules())->classify($package, $before, $after);
    }
}
