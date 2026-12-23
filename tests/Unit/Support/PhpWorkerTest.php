<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Support;

use CodeSurface\Support\Paths;
use CodeSurface\Support\PhpWorker;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Build workers inherit the parent's memory_limit (the host, php:8.4-cli-alpine without php.ini, 2026-12-21: workers
 * started with PHP's default 128M although the parent ran with -d memory_limit=4G, and 88 Magento builds failed).
 */
final class PhpWorkerTest extends TestCase
{
    public function testWorkersInheritTheParentsLimitWithoutPhpIni(): void
    {
        // a parent without php.ini (-n) and -d memory_limit=3G starts a worker the way the tool does
        $code = 'require ' . var_export(Paths::toolRoot() . '/vendor/autoload.php', true) . ';'
            . '$p = new Symfony\Component\Process\Process(CodeSurface\Support\PhpWorker::command(["-n", "-r", "echo ini_get(\"memory_limit\");"]));'
            . '$p->mustRun(); echo $p->getOutput();';
        $parent = new Process([PHP_BINARY, '-n', '-d', 'memory_limit=3G', '-r', $code]);
        $parent->mustRun();
        self::assertSame('3G', $parent->getOutput());

        $plain = new Process([PHP_BINARY, '-n', '-r', 'echo ini_get("memory_limit");']);
        self::assertSame('128M', $plain->mustRun()->getOutput(), 'what a worker got before: PHP\'s default');
        self::assertSame([PHP_BINARY, '-d', 'memory_limit=777M', 'x.php'], PhpWorker::command(['x.php'], '777M'));
    }

    public function testMemoryFloor(): void
    {
        self::assertStringStartsWith('memory_limit is 128M; build workers inherit it and need at least 1024M', (string) PhpWorker::memoryProblem('128M'));
        self::assertNotNull(PhpWorker::memoryProblem('768M'));
        self::assertNull(PhpWorker::memoryProblem('1G'));
        self::assertNull(PhpWorker::memoryProblem('4G'));
        self::assertNull(PhpWorker::memoryProblem('-1'));
    }
}
