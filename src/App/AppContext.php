<?php

declare(strict_types=1);

namespace CodeSurface\App;

use CodeSurface\Source\CloneLocator;
use CodeSurface\Support\Paths;

/** Clone locators from the runtime configuration; shared by the CLI, the MCP tools and the check service. */
final class AppContext
{
    /** Clone locator from the runtime configuration (clone folders and clone_paths); null when there are none. */
    public static function locatorOrNull(\CodeSurface\Runtime\RuntimeConfig $rc, ?string $appRoot): ?CloneLocator
    {
        // The configured folders belong to the resolved application; a caller naming another one gets its local-packages.
        $folders = $appRoot === null || $appRoot === $rc->appRoot ? $rc->clones : [$appRoot . '/local-packages'];
        if ($folders === [] && $rc->clonePaths === []) {
            return null;
        }
        return new CloneLocator($folders, Paths::toolRoot(), $rc->clonePaths);
    }

    /** @return array<string, string> sharing class => sources repo */
    public static function sourcesRepos(\CodeSurface\Runtime\RuntimeConfig $rc): array
    {
        return [\CodeSurface\Package\Sharing::PUBLIC => $rc->coreRepo, \CodeSurface\Package\Sharing::PRIVATE => $rc->coreRepoPrivate];
    }

    public static function locator(\CodeSurface\Runtime\RuntimeConfig $rc, ?string $appRoot): CloneLocator
    {
        return self::locatorOrNull($rc, $appRoot)
            ?? throw new \RuntimeException('No Magento application root and no clone folders found; pass --app-root or --clone, or set CODE_SURFACE_CLONES');
    }
}
