<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Extractor;

use CodeSurface\Check\Checker;
use CodeSurface\Check\ExtensionTree;
use CodeSurface\Check\PhpUsages;
use CodeSurface\Check\RawUsage;
use CodeSurface\Check\XmlUsages;
use CodeSurface\Diff\Differ;
use CodeSurface\Diff\Rules\RuleBook;
use CodeSurface\Extractor\DbSchema\DbSchemaExtractor;
use CodeSurface\Support\Paths;
use CodeSurface\Tests\Support\GoldenTestCase;
use CodeSurface\Tests\Support\SnapshotJson as S;

/** db_schema.xml as kind `db-schema`; tables an extension extends, names or points to resolve to it. */
final class DbSchemaExtractorTest extends GoldenTestCase
{
    public function testTables(): void
    {
        $items = self::byKey($this->assertGolden(new DbSchemaExtractor(), 'db-schema/basic'), 'db-schema');
        self::assertTrue($items['table:acme_note']->attributes['creates']);
        self::assertFalse($items['table:quote']->attributes['creates'], 'no primary key: it extends a table of another module');
        self::assertSame('20,4', $items['column:acme_note/amount']->attributes['size']);
        self::assertTrue($items['column:quote/acme_old']->attributes['disabled']);
        self::assertNull($items['column:quote/acme_old']->attributes['nullable'], 'a part that only disables a column says nothing about it');
        self::assertSame([true, false], [$items['column:acme_note/customer_id']->attributes['nullable'], $items['column:acme_note/customer_id']->attributes['identity']], 'left out means the default');
        self::assertSame('customer_entity/entity_id', $items['constraint:acme_note/ACME_NOTE_CUSTOMER']->attributes['references']);
        self::assertSame(['title', 'amount'], $items['index:acme_note/ACME_NOTE_TITLE']->attributes['columns']);
    }

    public function testRulesAndUsages(): void
    {
        $dir = sys_get_temp_dir() . '/code-surface-db-' . bin2hex(random_bytes(4));
        mkdir("$dir/Model", 0777, true);
        mkdir("$dir/etc");
        file_put_contents("$dir/composer.json", '{"name": "acme/notes", "type": "magento2-module", "autoload": {"psr-4": {"Acme\\\\Notes\\\\": ""}}}');
        file_put_contents("$dir/registration.php", "<?php\n\\Magento\\Framework\\Component\\ComponentRegistrar::register(\\Magento\\Framework\\Component\\ComponentRegistrar::MODULE, 'Acme_Notes', __DIR__);\n");
        copy(self::FIXTURES . '/db-schema/basic/package/src/etc/db_schema.xml', "$dir/etc/db_schema.xml");
        file_put_contents("$dir/Model/Reader.php", "<?php\nnamespace Acme\\Notes\\Model;\nclass Reader\n{\n    public function read(\$c)\n    {\n        \$c->getTableName('sales_order');\n        \$this->_init('gone_table', 'id');\n        \$c->getTable(\$name);\n    }\n}\n");
        try {
            $ctx = ExtensionTree::context($dir);
            $raws = array_values(array_filter([...(new PhpUsages())->extract($ctx), ...(new XmlUsages())->extract($ctx)], static fn (RawUsage $r): bool => str_starts_with($r->how, 'db-')));
        } finally {
            Paths::removeDir($dir);
        }
        $table = static fn (string $name): array => ['db-schema', "table:$name", ['comment' => null, 'creates' => true, 'disabled' => null, 'engine' => 'innodb', 'on_create' => null, 'resource' => 'default']];
        $column = static fn (string $key, string $type): array => ['db-schema', "column:$key", ['comment' => null, 'default' => null, 'disabled' => null, 'identity' => null, 'nullable' => false, 'on_create' => null, 'on_update' => null, 'size' => null, 'type' => $type, 'unsigned' => true]];
        $from = S::make('1.0.0', [$table('quote'), $table('gone_table'), $table('sales_order'), $column('customer_entity/entity_id', 'int')]);
        $to = S::make('2.0.0', [$table('quote'), $table('sales_order'), $column('customer_entity/entity_id', 'bigint')]);
        $found = [];
        foreach ((new Checker())->check('acme/core', $raws, $from, $to, (new Differ(RuleBook::default()))->diff($from, $to)->encode())['findings'] as $f) {
            $found[] = "{$f->usage->how} {$f->item['key']} {$f->severity()}";
        }
        sort($found);
        self::assertSame(['db-column column:customer_entity/entity_id possibly-breaking', 'db-table table:gone_table breaking'], $found);
        self::assertSame(['gone_table', 'quote', 'sales_order'], array_values(array_unique(array_filter(array_map(static fn (RawUsage $r): ?string => $r->how === 'db-table' ? $r->target : null, self::sorted($raws))))));
    }

    /** @param list<RawUsage> $raws @return list<RawUsage> */
    private static function sorted(array $raws): array
    {
        usort($raws, static fn (RawUsage $a, RawUsage $b): int => strcmp($a->target, $b->target));
        return $raws;
    }
}
