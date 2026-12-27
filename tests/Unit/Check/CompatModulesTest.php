<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Check;

use CodeSurface\Check\CompatModules;
use CodeSurface\Check\Finding;
use CodeSurface\Check\NewVersion;
use CodeSurface\Check\Usage;
use CodeSurface\Diff\Usage as UsageType;
use CodeSurface\Source\VersionSource;
use CodeSurface\Tests\Support\MemorySource;
use CodeSurface\Tests\Support\SnapshotJson as S;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A compat module that does itself what the platform no longer does with a method of the extension. */
final class CompatModulesTest extends TestCase
{
    private const FILES = [
        'src/Listens.php' => <<<'T'
            <?php
            namespace Acme\Compat;
            class Listens
            {
                public function run($component)
                {
                    if (method_exists($component, 'names') && $component->plain()) {
                        return $this->plugins->getNext($component::class, 'listeners');
                    }
                }
            }
            T,
        'src/ItemPlugin.php' => <<<'T'
            <?php
            namespace Acme\Compat;
            use Acme\Pkg\Item;
            class ItemPlugin
            {
                public function afterTitle(Item $subject, $result)
                {
                    return $result;
                }
            }
            T,
        'tests/ItemPlugin.php' => '<?php class T { public function afterTested(\Acme\Pkg\Item $subject, $result) { } }',
    ];

    /** @return array<string, array{0: string, 1: string, 2: bool, 3: ?string}> class, method, whether a plugin uses it, place in the module */
    public static function methods(): array
    {
        return [
            'calls its plugins' => ['Acme\Pkg\Item', 'listeners', true, 'src/Listens.php:8'],
            'an override is no plugin' => ['Acme\Pkg\Item', 'listeners', false, null],
            'looks the method up' => ['Acme\Pkg\Item', 'names', false, 'src/Listens.php:7'],
            'that does not run plugins' => ['Acme\Pkg\Item', 'names', true, null],
            'a call says nothing' => ['Acme\Pkg\Item', 'plain', true, null],
            'plugin on the class' => ['Acme\Pkg\Item', 'title', true, 'src/ItemPlugin.php:6'],
            'plugin on its parent' => ['Acme\Pkg\Child', 'title', true, 'src/ItemPlugin.php:6'],
            'plugin on another class' => ['Acme\Pkg\Other', 'title', true, null],
            'only in its tests' => ['Acme\Pkg\Item', 'tested', true, null],
        ];
    }

    #[DataProvider('methods')]
    public function testHandledByTheModule(string $class, string $method, bool $plugin, ?string $place): void
    {
        $new = new NewVersion();
        $new->add(S::make('2.0.0', [['php-api', 'class:Acme\Pkg\Item', S::klass()], ['php-api', 'class:Acme\Pkg\Child', S::klass(['Acme\Pkg\Item'])], ['php-api', 'class:Acme\Pkg\Other', S::klass()]]));
        $usage = new Usage('acme/pkg', 'php-api', "method:$class::$method", UsageType::Override, 'etc/di.xml', 3, 'overrides-method', $class,
            $plugin ? null : S::method(), $plugin ? ["after$method" => S::method()] : []);
        $finding = new Finding($usage, ['kind' => 'php-api', 'key' => "method:$class::$method", 'change' => 'removed', 'rules' => ['php-api.method.removed'], 'severity' => 'breaking',
            'impacts' => ['override' => 'breaking'], 'docs' => [], 'coverage' => ['provider' => null, 'reason' => 'coverage.no-evidence', 'verdict' => 'not-covered']], 'key');
        $by = (new CompatModules(static fn (string $package): VersionSource => new MemorySource(['1.0.0' => self::FILES])))->handles($finding, ['acme/compat' => '1.0.0'], $new);
        self::assertSame($place, $by === null ? null : "{$by['path']}:{$by['line']}");
        if ($by !== null) {
            $handled = json_decode((string) json_encode($finding->handledBy($by)->toObj()), true);
            self::assertSame(['possibly-breaking', "handled by the module acme/compat 1.0.0 where it is installed: read $place"], [$finding->handledBy($by)->severity(), $finding->handledBy($by)->ratedReason]);
            self::assertIsArray($handled);
        }
    }
}
