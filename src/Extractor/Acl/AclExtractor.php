<?php

declare(strict_types=1);

namespace CodeSurface\Extractor\Acl;

use CodeSurface\Extractor\Support\XmlItems;
use CodeSurface\Parse\Xml\XmlService;
use CodeSurface\Snapshot\Key;

/**
 * `acl`: permissions of `etc/acl.xml`, keyed `resource:<id>`. A resource without title only says where in the tree the ones
 * inside it belong: the module that gives the title declares it.
 */
final class AclExtractor extends XmlItems
{
    public const VERSION = 1;

    public function id(): string
    {
        return 'acl';
    }

    public function version(): int
    {
        return self::VERSION;
    }

    protected function files(): array
    {
        return ['~^etc/acl\.xml$~' => 'resources'];
    }

    public static function declares(\DOMElement $resource): bool
    {
        return trim($resource->getAttribute('title')) !== '' || $resource->hasAttribute('disabled');
    }

    protected function resources(\DOMElement $root, string $file): void
    {
        foreach ($root->getElementsByTagName('resource') as $r) {
            $id = $this->name($r, 'id');
            if ($id === null || !self::declares($r)) {
                continue;
            }
            $parent = $r->parentNode instanceof \DOMElement && $r->parentNode->localName === 'resource' ? self::text($r->parentNode, 'id') : null;
            $this->add('resource:' . Key::segment($id), ['disabled' => XmlService::bool($r, 'disabled', null), 'parent' => $parent, 'title' => self::text($r, 'title')], $file, $r);
        }
    }
}
