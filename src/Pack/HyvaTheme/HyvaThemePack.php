<?php

declare(strict_types=1);

namespace CodeSurface\Pack\HyvaTheme;

use CodeSurface\Pack\AddedByUse;
use CodeSurface\Pack\Pack;

/** Hyvä Theme: the theme module, the default theme, the packages these two install, and the compat module fallback. */
final class HyvaThemePack extends Pack
{
    public const THEME_MODULE = 'hyva-themes/magento2-theme-module';
    public const DEFAULT_THEME = 'hyva-themes/magento2-default-theme';
    public const COMPAT_FALLBACK = 'hyva-themes/magento2-compat-module-fallback';
    public const BASE_LAYOUT_RESET = 'hyva-themes/magento2-base-layout-reset';
    public const EMAIL = 'hyva-themes/magento2-email-module';
    public const ORDER_CANCELLATION = 'hyva-themes/magento2-order-cancellation-webapi';
    public const MOLLIE_BUNDLE = 'hyva-themes/magento2-mollie-theme-bundle';

    public function id(): string
    {
        return 'hyva-theme';
    }

    public function label(): string
    {
        return 'Hyvä Theme';
    }

    public function packages(): array
    {
        return [
            self::THEME_MODULE => ['sharing' => 'public', 'sources_branch' => 'hyva-theme-module'],               // OSL-3.0
            self::DEFAULT_THEME => ['sharing' => 'public', 'sources_branch' => 'hyva-default-theme'],             // OSL-3.0 / AFL-3.0
            self::COMPAT_FALLBACK => ['sharing' => 'public', 'sources_branch' => 'hyva-compat-module-fallback'],  // OSL-3.0
            self::BASE_LAYOUT_RESET => ['sharing' => 'public', 'sources_branch' => 'hyva-base-layout-reset'],     // OSL-3.0
            self::EMAIL => ['sharing' => 'public', 'sources_branch' => 'hyva-email-module'],                      // OSL-3.0
            self::ORDER_CANCELLATION => ['sharing' => 'public', 'sources_branch' => 'hyva-order-cancellation-webapi'], // OSL-3.0
            self::MOLLIE_BUNDLE => ['sharing' => 'public', 'sources_branch' => 'hyva-mollie-theme-bundle'],       // OSL-3.0
        ];
    }

    public function vendors(): array
    {
        return ['hyva-themes/'];
    }

    public function vendorNamespaces(): array
    {
        return ['Hyva'];
    }

    /** `window.hyva`, since js-events version 3 (generation b3) */
    public function apiRoots(): array
    {
        return ['hyva'];
    }

    public function checkable(): array
    {
        return [self::THEME_MODULE, self::DEFAULT_THEME, self::COMPAT_FALLBACK, self::BASE_LAYOUT_RESET, self::EMAIL, self::ORDER_CANCELLATION, self::MOLLIE_BUNDLE];
    }

    /** The default theme is rarely required, but extensions use its templates, layout and JS. Both packages share lines. */
    public function addedByUse(): array
    {
        return [new AddedByUse(self::DEFAULT_THEME, 'default theme', self::THEME_MODULE, 'theme module', 'theme line')];
    }

    /** View models in templates: `$viewModels->require(X::class)`. */
    public function locators(): array
    {
        return ['Hyva\\Theme\\Model\\ViewModelRegistry' => 'require'];
    }

    public function themes(): array
    {
        return ['frontend/Hyva/default' => [self::DEFAULT_THEME, self::THEME_MODULE]];
    }

    public function diffPairs(): array
    {
        return [
            self::THEME_MODULE => [['1.3.24', '1.5.5'], ['1.5.5', '1.5.7']],
            self::DEFAULT_THEME => [['1.3.24', '1.5.5'], ['1.5.5', '1.5.7']],
            self::COMPAT_FALLBACK => [['1.0.0', '1.1.4']],
            self::BASE_LAYOUT_RESET => [['2.0.0', '2.0.7']],
            self::EMAIL => [['1.0.0', '1.0.6']],
            self::ORDER_CANCELLATION => [['1.0.0', '1.0.2']],
            self::MOLLIE_BUNDLE => [['1.0.0', '1.1.0']],
        ];
    }
}
