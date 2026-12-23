<?php

declare(strict_types=1);

namespace CodeSurface\Core;

/**
 * A distribution of Magento (a rule pack provides it). Its releases are labelled `<id>-<version>` everywhere in the
 * tool; its packages stand for magento/* packages and are stored under those names, so the two can be compared.
 */
interface Distribution
{
    /** Short id: the prefix of its release labels, its set name and its `distribution` value in snapshots and answers */
    public function id(): string;

    /** The name as people read it */
    public function label(): string;

    /** The composer package whose version is the installed release */
    public function product(): string;

    /** Vendor part of its package names, with the slash */
    public function vendor(): string;

    /** Whether $version is the version of a release (its branch in the sources repo is `<id>-<version>`). */
    public function isRelease(string $version): bool;

    /** The release line of a version, e.g. `2.0` for `2.0.1`. */
    public function line(string $version): string;

    /** Prefix of its branches in the surfaces repo: `surface/<prefix>-<version>` */
    public function branchPrefix(): string;

    /** @param array<string, mixed> $lock composer.lock of a release */
    public function map(string $release, array $lock): DistributionMap;

    /** Added to a map's description when it follows the name rule (DistributionMap::$nameRule). */
    public function nameRuleNote(): string;
}
