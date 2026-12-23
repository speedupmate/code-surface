<?php

declare(strict_types=1);

namespace CodeSurface\Core;

/**
 * How a release of a distribution relates to Magento: its base release, which of its packages stands for which magento/*
 * package, and its additions (packages without a magento/* counterpart: listed, never compared). Each Distribution
 * makes it from the release's composer.lock.
 */
final class DistributionMap
{
    /**
     * @param array<string, string> $map magento/* => the distribution's package (sorted)
     * @param list<string> $additions packages without a magento/* counterpart (sorted)
     */
    public function __construct(
        public readonly string $release,
        public readonly ?string $baseRelease,
        public readonly string $baseFrom,
        public readonly ?string $baseCheck,
        public readonly array $map,
        public readonly array $additions,
        public readonly bool $nameRule,
    ) {
    }

    /** @param array<string, mixed> $d toArray(), as a surfaces manifest holds it */
    public static function fromArray(array $d): self
    {
        return new self((string) $d['release'], $d['base_release'] ?? null, (string) $d['base_from'], $d['base_check'] ?? null, (array) $d['map'], (array) $d['additions'], (bool) $d['name_rule']);
    }

    /** The distribution's package serving a magento/* name, or null. */
    public function provider(string $magentoName): ?string
    {
        return $this->map[$magentoName] ?? null;
    }

    /** @return array<string, mixed> for manifests and `compare --map` */
    public function toArray(): array
    {
        return [
            'additions' => $this->additions,
            'base_check' => $this->baseCheck,
            'base_from' => $this->baseFrom,
            'base_release' => $this->baseRelease,
            'map' => $this->map,
            'name_rule' => $this->nameRule,
            'release' => $this->release,
        ];
    }

    /** One line: "mageos-4.2.0 is based on Magento 2.4.9 (extra.magento_version …; matches …)". */
    public function describe(): string
    {
        return sprintf('%s is based on Magento %s (from %s%s)%s', $this->release, $this->baseRelease ?? 'unknown', $this->baseFrom,
            $this->baseCheck === null ? '' : '; ' . $this->baseCheck,
$this->nameRule ? '; ' . (Distributions::of($this->release)?->nameRuleNote() ?? '') : '');
    }
}
