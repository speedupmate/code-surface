<?php

declare(strict_types=1);

namespace Acme\PhpApi\Model;

use Acme\PhpApi\Api\ThingInterface;

abstract class AbstractThing implements ThingInterface
{
    use Concerns\Talks;

    protected const SECRET_LEVEL = 3;
    private const HIDDEN = 'no';
    final public const string NAME = 'abstract';

    protected ?string $label = null;
    public static int $count;
    public readonly array $data;
    private string $hidden = 'x';

    public string $fullName {
        get => $this->label ?? '';
        set => $this->label = $value;
    }

    public function __construct(
        protected readonly ThingInterface|null $inner = null,
        private int $secret = 0,
        public array $options = ['a' => self::NAME, 'b' => new \ArrayObject()],
    ) {
    }

    /**
     * Initialises.
     *
     * @deprecated since 2.0,
     *             use start()
     */
    public function init(?callable $callback = null): self
    {
        $this->label = 'body content must never appear';
        return $this;
    }

    /** @param int ...$rest @deprecated only this parameter, not the method */
    abstract protected function &reference(string &$value, int ...$rest): array;

    final public static function make(\Countable&\Traversable $items): (\Countable&\Traversable)|null
    {
        return null;
    }

    private function internal(): void
    {
    }
}
