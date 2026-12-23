<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Docs;

use CodeSurface\Docs\DocsSources;
use CodeSurface\Support\Paths;
use PHPUnit\Framework\TestCase;

final class DocsSourcesTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/code-surface-docs-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/up', 0777, true);
        foreach (['1.0.1', '2.0.0', '2.0.1', '3.0.0'] as $v) {
            file_put_contents($this->root . "/up/upgrading-to-$v.md", "# Upgrading to $v\n\n## Changes\n\n- `Acme\\X$v`\n");
        }
        file_put_contents($this->root . '/up/changelog.md', "# Changelog\n\n## [Unreleased]\n\n- `Acme\\Unreleased`\n\n## [2.0.0] - 2026-01-01\n\n### Changed\n\n- `Acme\\InTwo`\n\n## [1.0.1] and [2.0.1] - 2026-02-02\n\n### Security\n\n- `Acme\\Both`\n\n## Magewire [1.13.4] - 2026-03-03\n\n### Fixed\n\n- `Acme\\Mw`\n");
        file_put_contents($this->root . '/compat.md', "# Compat\n\n## Known Differences\n\n- `Acme.emit()`\n");
    }

    protected function tearDown(): void
    {
        Paths::removeDir($this->root);
    }

    private function sources(): DocsSources
    {
        return new DocsSources([
            'packages' => [
                'acme/demo' => [['glob' => 'up/upgrading-to-*.md', 'scope' => 'file-version'], ['file' => 'up/changelog.md', 'scope' => 'changelog'], ['file' => 'compat.md', 'scope' => 'major-change']],
                'magewirephp/magewire' => [['file' => 'up/changelog.md', 'scope' => 'changelog']],
            ],
            'verdicts' => ['compat.md' => ['Known Differences' => 'not-covered']],
        ], $this->root);
    }

    public function testScoping(): void
    {
        $spans = static fn (array $entries): array => array_merge(...array_map(static fn ($e) => $e->spans, $entries));
        $s = $this->sources();
        self::assertSame(['Acme\\X2.0.0', 'Acme\\X2.0.1', 'Acme\\InTwo', 'Acme\\Both'], $spans($s->entries('acme/demo', '1.0.1', '2.0.1', false)));
        self::assertSame(['Acme\\X3.0.0', 'Acme\\Both', 'Acme.emit()'], array_values(array_filter($spans($s->entries('acme/demo', '2.0.0', '3.0.0', true)), static fn ($x) => $x !== 'Acme\\X2.0.1')));
        self::assertSame(['Acme\\Mw'], $spans($s->entries('magewirephp/magewire', '1.13.3', '1.13.4', false)));
        self::assertSame([], $spans($s->entries('magewirephp/magewire', '1.13.4', '3.7.2', true)));
    }

    public function testVerdictSections(): void
    {
        self::assertSame(['Known Differences' => 'not-covered'], $this->sources()->verdicts('compat.md'));
        self::assertNull($this->sources()->verdicts('up/changelog.md'));
    }

    public function testVersionHelpers(): void
    {
        self::assertTrue(DocsSources::inRange('3.0.0', '1.3.16', '3.0.0'));
        self::assertFalse(DocsSources::inRange('1.3.16', '1.3.16', '3.0.0'));
        self::assertSame(['1.3.16', '3.0.2'], DocsSources::headingVersions('[1.3.16] and [3.0.2] - 2026-11-17', 'acme/demo'));
        self::assertSame([], DocsSources::headingVersions('Magewire [1.13.4] - 2026-12-10', 'acme/demo'));
        self::assertSame(['1.13.4'], DocsSources::headingVersions('Magewire [1.13.4] - 2026-12-10', 'magewirephp/magewire'));
        self::assertSame(['1.5.7', '1.4.12'], DocsSources::headingVersions('Theme Module [1.5.7], [1.4.12] - 2026-12-11', 'acme/theme', 'Theme Module'));
        self::assertSame([], DocsSources::headingVersions('Default Theme [1.5.3] - 2026-10-12', 'acme/theme', 'Theme Module'));
        self::assertSame([], DocsSources::headingVersions('[1.5.7 CSP] - 2026-12-11', 'acme/theme'), 'CSP variant sections belong to the -csp package');
    }

    public function testFileVersion(): void
    {
        self::assertSame('3.0.0', DocsSources::fileVersion('d/upgrading-to-3.0.0.md'));
        self::assertSame('3.0.0-beta1', DocsSources::fileVersion('d/upgrading-to-3.0.0-beta1.md'));
        self::assertSame('1.5.7', DocsSources::fileVersion('d/upgrading-to-1-5-7.md'));
        self::assertNull(DocsSources::fileVersion('d/upgrading-to-1-3-11-csp.md'));
    }
}
