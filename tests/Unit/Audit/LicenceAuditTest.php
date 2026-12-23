<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Audit;

use CodeSurface\Audit\LicenceAudit;
use PHPUnit\Framework\TestCase;

final class LicenceAuditTest extends TestCase
{
    public function testContractSnapshotPasses(): void
    {
        self::assertSame([], (new LicenceAudit())->audit((string) file_get_contents(__DIR__ . '/../../fixtures/contract/surface.json')));
    }

    public function testViolations(): void
    {
        $doc = json_decode((string) file_get_contents(__DIR__ . '/../../fixtures/contract/surface.json'), true);
        foreach ($doc['items'] as &$item) {
            if ($item['key'] === 'method:Acme\\Demo\\Model\\Thing::init') {
                $item['attributes']['return_type'] = "self {\n return \$this;\n}";
            }
            if ($item['key'] === 'template:frontend/Acme_Demo::thing/view.phtml') {
                $item['attributes']['calls'][] = '<div class="x">label</div>';
            }
            if ($item['key'] === 'section:acme') {
                $item['source'][0]['path'] = '../outside.xml';
            }
            if ($item['key'] === 'default:default/acme/general/enabled') {
                $item['attributes']['value'] = '<p>allowed in config defaults</p>';
            }
        }
        unset($item);
        $doc['package']['name'] = str_repeat('x', 201);
        $doc['items'][0]['key'] .= str_repeat('x', 201);
        $doc['source']['ref'] = '/tmp/code-surface-123/tree';
        $v = (new LicenceAudit())->audit((string) json_encode($doc));
        $text = implode("\n", $v);
        self::assertStringContainsString('Thing::init attributes.return_type: looks like code', $text);
        self::assertStringContainsString('thing/view.phtml attributes.calls.2: looks like markup', $text);
        self::assertStringContainsString("source path '../outside.xml'", $text);
        self::assertStringContainsString('package.name: string longer than 200', $text);
        self::assertStringContainsString('source.ref: host path', $text);
        self::assertStringNotContainsString('default/acme/general/enabled', $text);
        self::assertStringNotContainsString('items.0.key', $text);
    }
}
