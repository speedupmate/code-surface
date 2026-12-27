<?php

declare(strict_types=1);

/*
 * Builder version (store generation var/store/b<N>/) => extractor id => version it was built with.
 * Add a new entry and bump CodeSurface\Build\BuilderVersion::CURRENT whenever any extractor version
 * changes. Never edit an existing entry.
 */
return [
    1 => [
        'config' => 1,
        'di' => 1,
        'hyva-checkout' => 1,
        'js-events' => 1,
        'layout' => 1,
        'magento-events' => 1,
        'magewire' => 1,
        'php-api' => 1,
        'templates' => 1,
    ],
    // 2026-12-16: js-events 2 adds the Magewire API root and alias resolution.
    2 => [
        'config' => 1,
        'di' => 1,
        'hyva-checkout' => 1,
        'js-events' => 2,
        'layout' => 1,
        'magento-events' => 1,
        'magewire' => 1,
        'php-api' => 1,
        'templates' => 1,
    ],
    // 2026-12-17: js-events 3 adds the Hyvä Theme API root `hyva`. Selection change in the
    // same generation: Magewire's Playwright fixture layouts and templates are excluded (config/packages.php).
    3 => [
        'config' => 1,
        'di' => 1,
        'hyva-checkout' => 1,
        'js-events' => 3,
        'layout' => 1,
        'magento-events' => 1,
        'magewire' => 1,
        'php-api' => 1,
        'templates' => 1,
    ],
    // 2026-12-17: magento-events 2 resolves dispatch receivers assigned from ObjectManager create/get(X::class)
    // (the Theme module's hyva_config_generate_before). b3 stays untouched.
    4 => [
        'config' => 1,
        'di' => 1,
        'hyva-checkout' => 1,
        'js-events' => 3,
        'layout' => 1,
        'magento-events' => 2,
        'magewire' => 1,
        'php-api' => 1,
        'templates' => 1,
    ],
    // 2026-12-17: php-api 2 (@method docblock members, magic: true) and magento-events 3 (model events from
    // $_eventPrefix) for Magento core. b4 stays untouched.
    5 => [
        'config' => 1,
        'di' => 1,
        'hyva-checkout' => 1,
        'js-events' => 3,
        'layout' => 1,
        'magento-events' => 3,
        'magewire' => 1,
        'php-api' => 2,
        'templates' => 1,
    ],
    // 2026-12-17: php-api 3 records the docblock @return type of methods without a native one (doc_return_type),
    // so chains through core models continue. b5 stays untouched.
    6 => [
        'config' => 1,
        'di' => 1,
        'hyva-checkout' => 1,
        'js-events' => 3,
        'layout' => 1,
        'magento-events' => 3,
        'magewire' => 1,
        'php-api' => 3,
        'templates' => 1,
    ],
    // 2026-12-17: new kind `routes` (routes.xml). b6 stays untouched.
    7 => [
        'config' => 1,
        'di' => 1,
        'hyva-checkout' => 1,
        'js-events' => 3,
        'layout' => 1,
        'magento-events' => 3,
        'magewire' => 1,
        'php-api' => 3,
        'routes' => 1,
        'templates' => 1,
    ],
    // 2026-12-18: php-api 4 keeps element types in docblock types (`X[]`, `array<K, X>`) and records the docblock
    // return type also when the native one is array/iterable/Traversable. b7 stays untouched.
    8 => [
        'config' => 1,
        'di' => 1,
        'hyva-checkout' => 1,
        'js-events' => 3,
        'layout' => 1,
        'magento-events' => 3,
        'magewire' => 1,
        'php-api' => 4,
        'routes' => 1,
        'templates' => 1,
    ],
    // 2026-12-19: php-api 5 stores native types over 200 characters as the list of their union members instead of
    // failing the snapshot (module-payment-services-paypal 2.4.9); first generation of the shared core store.
    // b8 stays untouched.
    9 => [
        'config' => 1,
        'di' => 1,
        'hyva-checkout' => 1,
        'js-events' => 3,
        'layout' => 1,
        'magento-events' => 3,
        'magewire' => 1,
        'php-api' => 5,
        'routes' => 1,
        'templates' => 1,
    ],
    // 2026-12-20: store format only: snapshot and diff JSON are written compact, so instance stores and the surfaces
    // repo hold the same bytes and every sha256 built on them is the same wherever a file came from.
    // Extractor versions as in b9. b9 stays untouched. Diffs written from 2026-12-20 on carry differ_version 2 (methods of a
    // class or interface that is itself new are additive; a removed docblock @method is possibly breaking).
    10 => [
        'config' => 1,
        'di' => 1,
        'hyva-checkout' => 1,
        'js-events' => 3,
        'layout' => 1,
        'magento-events' => 3,
        'magewire' => 1,
        'php-api' => 5,
        'routes' => 1,
        'templates' => 1,
    ],
    // 2026-12-23: templates 2: content_hash leaves out PHP comments and the amount of whitespace, so a new copyright line is
    // no change (485 of the 517 storefront templates that differ between Magento 2.4.8-p5 and 2.4.9). b10 stays untouched.
    11 => [
        'config' => 1,
        'di' => 1,
        'hyva-checkout' => 1,
        'js-events' => 3,
        'layout' => 1,
        'magento-events' => 3,
        'magewire' => 1,
        'php-api' => 5,
        'routes' => 1,
        'templates' => 2,
    ],
    // 2026-12-27: js-events 4: `deprecated` of JavaScript API paths; php-api 6: @deprecated only as a tag of its own (a note on
    // one parameter marked the whole method), with its continuation lines and @see. b11 stays untouched.
    12 => [
        'config' => 1,
        'di' => 1,
        'hyva-checkout' => 1,
        'js-events' => 4,
        'layout' => 1,
        'magento-events' => 3,
        'magewire' => 1,
        'php-api' => 6,
        'routes' => 1,
        'templates' => 2,
    ],
    // 2026-12-27: new kind `db-schema` (db_schema.xml). b12 stays untouched.
    13 => [
        'config' => 1,
        'db-schema' => 1,
        'di' => 1,
        'hyva-checkout' => 1,
        'js-events' => 4,
        'layout' => 1,
        'magento-events' => 3,
        'magewire' => 1,
        'php-api' => 6,
        'routes' => 1,
        'templates' => 2,
    ],
    // 2026-12-27: new kinds `acl`, `cron`, `graphql`, `queue` and `webapi`. b13 stays untouched.
    14 => [
        'acl' => 1,
        'config' => 1,
        'cron' => 1,
        'db-schema' => 1,
        'di' => 1,
        'graphql' => 1,
        'hyva-checkout' => 1,
        'js-events' => 4,
        'layout' => 1,
        'magento-events' => 3,
        'magewire' => 1,
        'php-api' => 6,
        'queue' => 1,
        'routes' => 1,
        'templates' => 2,
        'webapi' => 1,
    ],
];
