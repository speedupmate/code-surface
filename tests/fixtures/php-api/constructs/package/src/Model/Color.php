<?php

namespace Acme\PhpApi\Model;

#[\Attribute(\Attribute::TARGET_CLASS)]
enum Color: string implements \JsonSerializable
{
    case Red = 'red';
    case Blue = 'blue';

    public const DEFAULT = self::Red;

    #[\Deprecated('use label()')]
    public function jsonSerialize(): mixed
    {
        return $this->value;
    }
}
