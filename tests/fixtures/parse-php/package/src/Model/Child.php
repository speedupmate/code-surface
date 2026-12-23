<?php

declare(strict_types=1);

namespace Acme\Parse\Model;

use Acme\Parse\Model\Helper as H;
use Vendor\Attr\Marker;

#[Marker(enabled: false)]
final class Child extends Base
{
    use \Acme\Parse\Model\SomeTrait;

    /**
     * Old.
     * @deprecated Use H::run() instead */
    public function run(H|null $helper = null, int ...$rest): ?H
    {
        return $helper;
    }

    #[\Deprecated('gone soon')]
    public function legacy(\Countable&\Traversable $x, array $map = [
        // a comment that must not leak
        'a' => self::FOO,
        'b' => new H(),
    ]): (\Countable&\Traversable)|null
    {
        return null;
    }
}
