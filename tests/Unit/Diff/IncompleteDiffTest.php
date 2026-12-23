<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Diff;

use CodeSurface\Diff\DiffService;
use CodeSurface\Diff\Rules\RuleBook;
use CodeSurface\Store\StoreCatalog;
use CodeSurface\Store\StoreLayout;
use CodeSurface\Support\Paths;
use CodeSurface\Tests\Support\SnapshotJson as S;
use PHPUnit\Framework\TestCase;

/** A diff stored without its compat layer (`coverage.unresolved`) is rebuilt; complete diffs are never rewritten. */
final class IncompleteDiffTest extends TestCase
{
    private string $store;

    protected function setUp(): void
    {
        $this->store = (string) realpath(sys_get_temp_dir()) . '/code-surface-incomplete-' . bin2hex(random_bytes(4));
        foreach (['1.0.0' => 'int', '2.0.0' => 'string'] as $v => $type) {
            mkdir("{$this->store}/b2/acme/app/$v", 0777, true);
            file_put_contents("{$this->store}/b2/acme/app/$v/surface.json", S::make($v, [['php-api', 'class:Acme\\Form', S::klass()], ['php-api', 'method:Acme\\Form::submit', S::method([S::param('a', $type)])]], [], 2, 'acme/app'));
        }
    }

    protected function tearDown(): void
    {
        Paths::removeDir($this->store);
    }

    public function testRebuildOnlyIncomplete(): void
    {
        $dir = "{$this->store}/b2/acme/app/diffs/1.0.0..2.0.0";
        mkdir($dir, 0777, true);
        file_put_contents("$dir/diff.json", '{"coverage": {"layer": {}, "unresolved": "No magewirephp/magewire version satisfies ~3.8.0", "verdicts": {}}, "items": []}');
        self::assertTrue(DiffService::incomplete("$dir/diff.json"));
        $service = new DiffService(new StoreCatalog(new StoreLayout($this->store), 2), RuleBook::default());
        $service->ensure('acme/app', '1.0.0', '2.0.0');
        self::assertFalse(DiffService::incomplete("$dir/diff.json"), 'rebuilt once the layer can be resolved (here: no coverage at all)');
        self::assertCount(1, json_decode((string) file_get_contents("$dir/diff.json"), true)['items']);

        touch("$dir/diff.json", 1000000000);
        $service->ensure('acme/app', '1.0.0', '2.0.0');
        clearstatcache();
        self::assertSame(1000000000, filemtime("$dir/diff.json"), 'a complete diff is never rewritten');
    }
}
