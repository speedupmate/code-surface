<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Runtime;

use CodeSurface\Cli\DoctorCommand;
use CodeSurface\Runtime\Accounts;
use PHPUnit\Framework\TestCase;

/** `doctor` names data files a writer cannot write, but never asks to open config.php, which must not be writable by others. */
final class DoctorDataTreeTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/data-tree-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/data', 0700, true);
        file_put_contents($this->dir . '/data/config.php', '<?php return [];');
        chmod($this->dir . '/data/config.php', 0644);
        file_put_contents($this->dir . '/passwd', "other:x:54321:54321::/:/bin/sh\n");
        file_put_contents($this->dir . '/group', "other:x:54321:\n");
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), [...(glob($this->dir . '/data/*') ?: []), $this->dir . '/passwd', $this->dir . '/group']);
        rmdir($this->dir . '/data');
        rmdir($this->dir);
    }

    public function testConfigIsNotReported(): void
    {
        self::assertSame('ok', $this->check()[1]);
    }

    public function testOtherFilesAreAndTheFixKeepsTheConfigClosed(): void
    {
        file_put_contents($this->dir . '/data/report.md', 'x');
        chmod($this->dir . '/data/report.md', 0644);
        [, $status, $detail] = $this->check();
        self::assertSame('warn', $status);
        self::assertStringContainsString('1 entries', $detail);
        self::assertStringContainsString('report.md', $detail);
        self::assertStringEndsWith("chmod go-w {$this->dir}/data/config.php)", $detail);
    }

    /** @return array{0: string, 1: string, 2: string} */
    private function check(): array
    {
        return DoctorCommand::treeCheck($this->dir . '/data', ['other'], new Accounts($this->dir . '/passwd', $this->dir . '/group'), 'www-data');
    }
}
