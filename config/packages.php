<?php

declare(strict_types=1);

/*
 * Tool configuration for file selection.
 * The effective exclude list is written into every snapshot header ("selection.excludes").
 */
return [
    'default_excludes' => [
        '.gitlab/**',
        '.github/**',
        'Test/**',
        'src/Test/**',
        'tests/**',
        'dev/**',
        '**/tailwind/**',
        '**/node_modules/**',
    ],
    // Magento core packages: tests anywhere in the tree, and Luma's browser assets (knockout/requirejs JS,
    // irrelevant for Hyvä shops). Applied to magento/* before framework parts are split off.
    'core_extra_excludes' => [
        '**/Test/**',
        'view/*/web/**',
    ],
    // Packages outside the rule packs (src/Pack/): 'excludes' replaces the default list, 'extra_excludes' adds to it,
    // 'public_url' is the public git repository for packages without a local clone, 'api_bundles' names, per
    // global JavaScript object, the plain JS bundles that must be present for its API to count as scanned.
    // `sharing`: which shared repos may hold the package. public: magento-sources / magento-surfaces
    // (exportable later); private: magento-sources-private / hyva-surfaces-private (internal). Magento and Mage-OS
    // packages take their class from the release lock's licence (Package\Sharing); unknown packages are local-only.
    // `sources_branch`: branch prefix in the sources repo of its class (`<prefix>-<version>`).
    'packages' => [],
];
