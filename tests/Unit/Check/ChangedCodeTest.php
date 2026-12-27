<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Check;

use CodeSurface\Check\ChangedCode;
use CodeSurface\Check\NewVersion;
use CodeSurface\Check\Range;
use CodeSurface\Check\Usage;
use CodeSurface\Diff\Usage as UsageType;
use CodeSurface\Source\CodeSearch;
use CodeSurface\Source\MaterialisedVersion;
use CodeSurface\Source\VersionSource;
use CodeSurface\Tests\Support\SnapshotJson as S;
use PHPUnit\Framework\TestCase;

/** Functions the extension builds on whose code changed while their signature did not. */
final class ChangedCodeTest extends TestCase
{
    private const OLD = ['Item.php' => <<<'T'
        <?php
        namespace Acme\Pkg;
        class Item
        {
            protected function name($x)
            {
                return strtolower($x);
            }
            protected function same($x)
            {
                return $x; // a comment
            }
        }
        T, 'Runner.php' => <<<'T'
        <?php
        namespace Acme\Pkg;
        class Runner
        {
            public function run(Walks $w) { while ($w->walk()) { } }
            public function stop(Walks $w) { return 1; }
        }
        T];
    private const NEW = ['Item.php' => <<<'T'
        <?php
        namespace Acme\Pkg;
        class Item
        {
            protected function name($x)
            {
                return strtolower(substr($x, 3));
            }
            protected function same($x)
            {
                return
                    $x;
            }
        }
        T, 'Runner.php' => <<<'T'
        <?php
        namespace Acme\Pkg;
        class Runner
        {
            public function run(Walks $w) { foreach ($w->walk() as $x) { } }
            public function stop(Walks $w) { return 2; }
        }
        T];

    public function testCodeToRead(): void
    {
        $read = $this->read([self::OLD, self::NEW], [
            new Usage('acme/pkg', 'php-api', 'method:Acme\Pkg\Item::name', UsageType::Call, 'a.php', 5, 'inherited-call', receiver: 'Acme\Pkg\Item'),
            new Usage('acme/pkg', 'php-api', 'method:Acme\Pkg\Item::name', UsageType::Call, 'a.php', 9, 'inherited-call', receiver: 'Acme\Pkg\Item'),
            new Usage('acme/pkg', 'php-api', 'method:Acme\Pkg\Item::same', UsageType::Call, 'a.php', 6, 'inherited-call', receiver: 'Acme\Pkg\Item'),
            new Usage('acme/pkg', 'php-api', 'method:Acme\Pkg\Walks::walk', UsageType::Call, 'b.php', 3, 'implements', receiver: 'Acme\Pkg\Walks', own: S::method()),
        ], $without);
        self::assertSame(['method:Acme\Pkg\Item::name', 'method:Acme\Pkg\Runner::run'], array_column($read, 'key'), 'not comments and white space, nor a function that does not call the implementation');
        self::assertSame(['a.php:5', 'a.php:9'], $read[0]['uses']);
        self::assertStringContainsString("-        return strtolower(\$x);\n+        return strtolower(substr(\$x, 3));", $read[0]['diff']);
        self::assertSame(['line' => 5, 'package' => 'acme/pkg', 'path' => 'Item.php', 'version' => '1.0.0'], $read[0]['from']);
        self::assertSame('walk', $read[1]['calls']);
        self::assertSame([], $without);
    }

    /** A call of a public function is not listed: only what the extension takes the place of or is built on. */
    public function testPlainCallsAreNotListed(): void
    {
        self::assertSame([], $this->read([self::OLD, self::NEW], [new Usage('acme/pkg', 'php-api', 'method:Acme\Pkg\Item::name', UsageType::Call, 'a.php', 5, 'instance-call', receiver: 'Acme\Pkg\Item')]));
    }

    public function testWithoutSources(): void
    {
        self::assertSame([], $this->read([[], []], [new Usage('acme/pkg', 'php-api', 'method:Acme\Pkg\Item::name', UsageType::Call, 'a.php', 5, 'inherited-call', receiver: 'Acme\Pkg\Item')], $without));
        self::assertSame(['acme/pkg 1.0.0', 'acme/pkg 2.0.0'], $without);
    }

    /**
     * @param array{0: array<string, string>, 1: array<string, string>} $files
     * @param list<Usage> $usages
     * @param list<string>|null $without
     * @return list<array<string, mixed>>
     */
    private function read(array $files, array $usages, ?array &$without = null): array
    {
        $source = new class (['1.0.0' => $files[0], '2.0.0' => $files[1]]) implements VersionSource, CodeSearch {
            /** @param array<string, array<string, string>> $files */
            public function __construct(private readonly array $files)
            {
            }

            public function code(string $package, string $version, string $path): ?string
            {
                return $this->files[$version][$path] ?? null;
            }

            public function filesWith(string $package, string $version, string $word): array
            {
                return array_keys(array_filter($this->files[$version], static fn (string $c): bool => str_contains($c, $word)));
            }

            public function materialise(string $package, string $version): MaterialisedVersion
            {
                throw new \LogicException('nothing is unpacked');
            }

            public function tags(): array
            {
                return array_keys($this->files);
            }

            public function file(string $tag, string $path): ?string
            {
                return null;
            }
        };
        $places = ['method:Acme\Pkg\Item::name' => ['path' => 'Item.php', 'line' => 5, 'end_line' => 8], 'method:Acme\Pkg\Item::same' => ['path' => 'Item.php', 'line' => 9, 'end_line' => 12],
            'method:Acme\Pkg\Walks::walk' => ['path' => 'Walks.php', 'line' => 5, 'end_line' => 5]];
        $doc = json_decode(S::make('2.0.0', [['php-api', 'class:Acme\Pkg\Item', S::klass()], ['php-api', 'class:Acme\Pkg\Walks', S::klass([], 'interface')], ...array_map(static fn (string $k): array => ['php-api', $k, S::method()], array_keys($places))]), true);
        foreach ($doc['items'] as &$i) {
            $place = $places[$i['key']] ?? null;
            $i['source'] = $place === null ? [] : [($i['key'] === 'method:Acme\Pkg\Item::same' ? ['end_line' => 13] : []) + $place];
        }
        unset($i);
        $new = new NewVersion();
        $new->add((string) json_encode($doc), 'acme/pkg');
        $code = new ChangedCode(static fn (string $package): VersionSource => $source);
        $out = $code->toRead(new Range('acme/pkg', '1.0.0', '2.0.0', ''), $usages, [], $places, $new);
        $without = $code->takeWithout();
        return $out;
    }
}
