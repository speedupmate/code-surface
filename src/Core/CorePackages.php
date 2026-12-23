<?php

declare(strict_types=1);

namespace CodeSurface\Core;

/**
 * Names of Magento core packages. Modules are composer packages (`magento/module-quote`); the framework is
 * split into one package per top-level namespace (`magento/framework.app` for `Magento\Framework\App`,
 * `magento/framework.root` for the classes directly in `Magento\Framework`), so a check builds only the parts it uses.
 */
final class CorePackages
{
    public const FRAMEWORK = 'magento/framework';
    public const PART_PREFIX = 'magento/framework.';
    public const ROOT_PART = 'magento/framework.root';

    public static function isCore(string $package): bool
    {
        return str_starts_with($package, 'magento/') && $package !== 'magento/magento2-base';
    }

    public static function isPart(string $package): bool
    {
        return str_starts_with($package, self::PART_PREFIX);
    }

    /** The composer package a store package comes from (`magento/framework.app` → `magento/framework`). */
    public static function composerName(string $package): string
    {
        return self::isPart($package) ? self::FRAMEWORK : $package;
    }

    /** `Magento_ReCaptchaUi` → `magento/module-re-captcha-ui`. */
    /**
     * Magento packages whose name the namespace does not give, from the autoload sections of the release
     * locks in the magento-sources repo (2.4.7-p10 to 2.4.9): separate framework packages, names with digits or acronyms the
     * kebab conversion gets wrong, and libraries that are not modules. Namespace below `Magento\` => package.
     */
    public const NAMESPACE_PACKAGES = [
        'Framework\\Amqp' => 'magento/framework-amqp',
        'Framework\\Bulk' => 'magento/framework-bulk',
        'Framework\\MessageQueue' => 'magento/framework-message-queue',
        'Framework\\Stomp' => 'magento/framework-stomp',
        'Elasticsearch7' => 'magento/module-elasticsearch-7',
        'Elasticsearch8' => 'magento/module-elasticsearch-8',
        'ReCaptchaVersion2Checkbox' => 'magento/module-re-captcha-version-2-checkbox',
        'ReCaptchaVersion2Invisible' => 'magento/module-re-captcha-version-2-invisible',
        'ReCaptchaVersion3Invisible' => 'magento/module-re-captcha-version-3-invisible',
        'SaaSCommon' => 'magento/module-saas-common',
        'PaymentServicesSaaSExport' => 'magento/module-payment-services-saas-export',
        'ServicesConnector' => 'magento/services-connector',
        'Composer' => 'magento/composer',
        'ComposerDependencyVersionAuditPlugin' => 'magento/composer-dependency-version-audit-plugin',
        'ComposerRootUpdatePlugin' => 'magento/composer-root-update-plugin',
        'InventoryComposerInstaller' => 'magento/inventory-composer-installer',
    ];

    public static function moduleToPackage(string $module): ?string
    {
        if (preg_match('~^Magento_([A-Z][A-Za-z0-9]*)$~', $module, $m) !== 1) {
            return null;
        }
        return self::NAMESPACE_PACKAGES[$m[1]] ?? 'magento/module-' . self::kebab($m[1]);
    }

    /** Package for a class: `Magento\Quote\…` → module, `Magento\Framework\App\…` → framework part. */
    public static function forClass(string $class): ?string
    {
        $parts = explode('\\', ltrim($class, '\\'));
        if (($parts[0] ?? '') !== 'Magento' || count($parts) < 3) {
            return null;
        }
        if (count($parts) > 3 && isset(self::NAMESPACE_PACKAGES[$parts[1] . '\\' . $parts[2]])) {
            return self::NAMESPACE_PACKAGES[$parts[1] . '\\' . $parts[2]];
        }
        if ($parts[1] === 'Framework') {
            return count($parts) === 3 ? self::ROOT_PART : self::PART_PREFIX . strtolower($parts[2]);
        }
        return self::NAMESPACE_PACKAGES[$parts[1]] ?? 'magento/module-' . self::kebab($parts[1]);
    }

    public static function kebab(string $name): string
    {
        return strtolower((string) preg_replace('~(?<=[a-z0-9])([A-Z])|(?<=[A-Z])([A-Z][a-z])~', '-$1$2', $name));
    }
}
