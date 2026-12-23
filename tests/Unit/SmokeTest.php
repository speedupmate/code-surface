<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit;

use CodeSurface\Cli\Application;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\ApplicationTester;

final class SmokeTest extends TestCase
{
    public function testListCommandShowsNameAndVersion(): void
    {
        $application = new Application();
        $application->setAutoExit(false);

        $tester = new ApplicationTester($application);
        $exitCode = $tester->run(['command' => 'list']);

        self::assertSame(0, $exitCode);
        self::assertStringContainsString('code-surface ' . \CodeSurface\App\ToolInfo::VERSION, $tester->getDisplay());
    }
}
