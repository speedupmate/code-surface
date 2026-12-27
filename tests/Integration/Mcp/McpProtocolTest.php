<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Integration\Mcp;

use PHPUnit\Framework\TestCase;

/** The MCP protocol over stdio; answers about real packages are tested with their rule packs. */
final class McpProtocolTest extends TestCase
{
    public function testProtocolToolsAndErrors(): void
    {
        $messages = [
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'test', 'version' => '1']]],
            ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
            ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'],
            ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'ping'],
            ['jsonrpc' => '2.0', 'id' => 4, 'method' => 'resources/list'],
            ['jsonrpc' => '2.0', 'id' => 5, 'method' => 'tools/call', 'params' => ['name' => 'check_extension', 'arguments' => ['path' => '/etc']]],
            ['jsonrpc' => '2.0', 'id' => 6, 'method' => 'tools/call', 'params' => ['name' => 'list_versions', 'arguments' => ['package' => '../../x']]],
            ['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/call', 'params' => ['name' => 'search_changes', 'arguments' => ['package' => '../../x', 'query' => 'a']]],
            ['jsonrpc' => '2.0', 'id' => 8, 'method' => 'tools/call', 'params' => ['name' => 'list_versions', 'arguments' => new \stdClass()]],
        ];
        $p = new \Symfony\Component\Process\Process([PHP_BINARY, dirname(__DIR__, 3) . '/bin/code-surface', 'mcp']);
        $p->setInput(implode("\n", array_map('json_encode', $messages)) . "\n");
        $p->mustRun();
        $r = array_column(array_map(static fn (string $l): array => (array) json_decode($l, true), array_filter(explode("\n", $p->getOutput()))), null, 'id');
        self::assertSame('code-surface', $r[1]['result']['serverInfo']['name']);
        self::assertSame('2025-06-18', $r[1]['result']['protocolVersion']);
        self::assertSame(['list_versions', 'get_surface', 'diff', 'check_extension', 'list_checks', 'compare_releases', 'search_changes', 'search_codebases'], array_column($r[2]['result']['tools'], 'name'));
        self::assertSame([], $r[3]['result']);
        self::assertSame(-32601, $r[4]['error']['code']);
        self::assertTrue($r[5]['result']['isError']);
        self::assertStringContainsString("inside this instance's application root", $r[5]['result']['content'][0]['text']);
        $all = json_decode($r[8]['result']['content'][0]['text'], true);
        self::assertSame([], array_filter(array_column($all['packages'], 'package'), \CodeSurface\Core\CorePackages::isCore(...)), 'Magento core is summed up, not listed');
        foreach ([6, 7] as $id) {
            self::assertTrue($r[$id]['result']['isError']);
            self::assertSame('Not a composer package name: ../../x', $r[$id]['result']['content'][0]['text']);
        }
    }
}
