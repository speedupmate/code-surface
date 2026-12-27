<?php

declare(strict_types=1);

namespace CodeSurface\Mcp;

use CodeSurface\App\ToolInfo;

/**
 * MCP over stdio: JSON-RPC 2.0, one message per line. Only protocol messages go to the output stream.
 */
final class Server
{
    public const DEFAULT_PROTOCOL = '2025-06-18';
    /** Extension data may hold bytes that are not UTF-8: replaced, so every request gets an answer. */
    private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

    public function __construct(private readonly Tools $tools)
    {
    }

    /** @param resource $in @param resource $out */
    public function serve($in, $out): void
    {
        while (($line = fgets($in)) !== false) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $response = $this->handle($line);
            if ($response !== null) {
                fwrite($out, json_encode($response, self::JSON) . "\n");
                fflush($out);
            }
        }
    }

    /** @return array<string, mixed>|null null for notifications */
    public function handle(string $line): ?array
    {
        $msg = json_decode($line, true);
        if (!is_array($msg) || ($msg['jsonrpc'] ?? null) !== '2.0' || !isset($msg['method'])) {
            return ['jsonrpc' => '2.0', 'id' => $msg['id'] ?? null, 'error' => ['code' => -32600, 'message' => 'Invalid request']];
        }
        $id = $msg['id'] ?? null;
        $isNotification = !array_key_exists('id', $msg);
        $params = is_array($msg['params'] ?? null) ? $msg['params'] : [];
        if ($isNotification && str_starts_with((string) $msg['method'], 'notifications/')) {
            return null;
        }
        try {
            $result = match ($msg['method']) {
                'initialize' => [
                    'protocolVersion' => is_string($params['protocolVersion'] ?? null) ? $params['protocolVersion'] : self::DEFAULT_PROTOCOL,
                    'capabilities' => ['tools' => ['listChanged' => false]],
                    'serverInfo' => ['name' => ToolInfo::NAME, 'version' => ToolInfo::VERSION],
                    'instructions' => 'Contents, changes and extension checks of Magento, Mage-OS and ' . implode(', ', array_map(static fn (\CodeSurface\Pack\Pack $p): string => $p->label(), array_filter(\CodeSurface\Pack\Packs::active(), static fn (\CodeSurface\Pack\Pack $p): bool => $p->packages() !== []))) . '. Answers come from an index, without the code of those versions. '
                        . 'Lists are paged (offset, limit).',
                ],
                'ping' => new \stdClass(),
                'tools/list' => ['tools' => $this->tools->definitions()],
                'tools/call' => $this->call($params),
                default => throw new RpcError('Method not found: ' . $msg['method'], -32601),
            };
        } catch (RpcError $e) {
            return $isNotification ? null : ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $e->getCode(), 'message' => $e->getMessage()]];
        }
        return $isNotification ? null : ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /** @param array<string, mixed> $params */
    private function call(array $params): array
    {
        $name = $params['name'] ?? null;
        if (!is_string($name) || !$this->tools->has($name)) {
            throw new RpcError('Unknown tool: ' . (is_string($name) ? $name : '?'), -32602);
        }
        try {
            $data = $this->tools->call($name, is_array($params['arguments'] ?? null) ? $params['arguments'] : []);
            return ['content' => [['type' => 'text', 'text' => json_encode($data, self::JSON | JSON_THROW_ON_ERROR)]], 'isError' => false];
        } catch (\Throwable $e) {
            return ['content' => [['type' => 'text', 'text' => trim(strtok($e->getMessage(), "\n") ?: get_class($e))]], 'isError' => true];
        }
    }
}
