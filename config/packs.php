<?php

declare(strict_types=1);

/*
 * Rule packs that are not part of this tool. Without one, the tool leaves its packages out of checks and says so;
 * everything else works. kinds: item kinds only that pack can read, with the module file that holds them: they keep their
 * name in every snapshot (with no items), so data is the same with and without the pack.
 * api_roots: its global JavaScript objects, read from every package's scripts for the same reason.
 * coverage_providers: names its coverage evidence uses in diffs built with it.
 */
return [
    'hyva-checkout' => [
        'label' => 'Hyvä Checkout',
        'packages' => ['hyva-themes/magento2-hyva-checkout', 'hyva-themes/magento2-hyva-checkout-v1bc'],
        'kinds' => ['hyva-checkout' => ['file' => 'etc/hyva_checkout.xml', 'usages' => ['reference', 'render']]],
        'api_roots' => ['hyvaCheckout'],
        'coverage_providers' => ['v1bc', 'magewire-bc'],
    ],
];
