<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Support;

/** A small synthetic Magento module package in a TempGitRepo, tagged 1.0.0 and 1.1.0. */
final class SyntheticPackage
{
    public static function create(?string $in = null): TempGitRepo
    {
        $repo = TempGitRepo::create($in);
        $repo->write('composer.json', json_encode(['name' => 'acme/synthetic', 'type' => 'magento2-module', 'require' => ['php' => '>=8.1']]) . "\n")
            ->write('src/registration.php', "<?php\n\\Magento\\Framework\\Component\\ComponentRegistrar::register(\\Magento\\Framework\\Component\\ComponentRegistrar::MODULE, 'Acme_Synthetic', __DIR__);\n")
            ->write('src/etc/module.xml', "<?xml version=\"1.0\"?>\n<config><module name=\"Acme_Synthetic\"/></config>\n")
            ->write('src/etc/di.xml', "<?xml version=\"1.0\"?>\n<config>\n    <preference for=\"Acme\\Synthetic\\Api\\ThingInterface\" type=\"Acme\\Synthetic\\Model\\Thing\"/>\n</config>\n")
            ->write('src/Model/Thing.php', "<?php\nnamespace Acme\\Synthetic\\Model;\n\nclass Thing\n{\n    public function run(): void\n    {\n    }\n}\n")
            ->write('src/Test/Unit/ThingTest.php', "<?php\n")
            ->commitAndTag('1.0.0');
        $repo->write('composer.json', json_encode(['name' => 'acme/synthetic', 'type' => 'magento2-module', 'require' => ['php' => '>=8.2']]) . "\n")
            ->write('src/Model/Thing.php', "<?php\nnamespace Acme\\Synthetic\\Model;\n\nclass Thing\n{\n    public function run(?callable \$callback = null): void\n    {\n    }\n}\n")
            ->commitAndTag('1.1.0');
        return $repo;
    }
}
