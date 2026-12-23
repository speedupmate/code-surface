<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Core;

use CodeSurface\Core\CorePackages;
use PHPUnit\Framework\TestCase;

/** Classes and module names map to the composer package that ships them. */
final class CorePackagesTest extends TestCase
{
    public function testRegularNames(): void
    {
        self::assertSame('magento/module-quote', CorePackages::forClass('Magento\\Quote\\Model\\Quote'));
        self::assertSame('magento/module-re-captcha-ui', CorePackages::forClass('Magento\\ReCaptchaUi\\Model\\Config'));
        self::assertSame('magento/framework.app', CorePackages::forClass('Magento\\Framework\\App\\Http'));
        self::assertSame('magento/framework.root', CorePackages::forClass('Magento\\Framework\\DataObject'));
        self::assertSame('magento/module-checkout', CorePackages::moduleToPackage('Magento_Checkout'));
        self::assertNull(CorePackages::forClass('Hyva\\Checkout\\Model\\Form'));
    }

    public function testSeparateFrameworkPackages(): void
    {
        foreach ([
            'Magento\\Framework\\Amqp\\Config' => 'magento/framework-amqp',
            'Magento\\Framework\\Bulk\\BulkManagementInterface' => 'magento/framework-bulk',
            'Magento\\Framework\\MessageQueue\\PublisherInterface' => 'magento/framework-message-queue',
            'Magento\\Framework\\Stomp\\Config' => 'magento/framework-stomp',
        ] as $class => $package) {
            self::assertSame($package, CorePackages::forClass($class), $class);
            self::assertTrue(CorePackages::isCore($package));
            self::assertFalse(CorePackages::isPart($package), "$package is its own composer package, not a part of magento/framework");
        }
        self::assertSame('magento/framework.root', CorePackages::forClass('Magento\\Framework\\Amqp'), 'a class named like the namespace, directly in Magento\\Framework');
    }

    public function testNamesTheKebabConversionGetsWrong(): void
    {
        foreach (CorePackages::NAMESPACE_PACKAGES as $ns => $package) {
            self::assertSame($package, CorePackages::forClass("Magento\\$ns\\Model\\Thing"), $ns);
        }
        self::assertSame('magento/module-re-captcha-version-2-checkbox', CorePackages::moduleToPackage('Magento_ReCaptchaVersion2Checkbox'));
        self::assertSame('magento/module-saas-common', CorePackages::moduleToPackage('Magento_SaaSCommon'));
        self::assertSame('magento/module-elasticsearch-8', CorePackages::moduleToPackage('Magento_Elasticsearch8'));
    }
}
