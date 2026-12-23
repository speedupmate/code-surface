<?php

namespace Acme\Ext\Model;

use Acme\Pkg\Model\AbstractService;
use Acme\Pkg\Api\RepoInterface;
use Acme\Pkg\Model\Helper;

class Service extends AbstractService implements \Acme\Pkg\Api\ServiceInterface
{
    public function __construct(private readonly RepoInterface $repo)
    {
    }

    public function place(array $data): bool
    {
        $h = new Helper();
        $h->format($data);
        $this->repo->save($data);
        $this->validate($data);
        $this->own();
        return Helper::MODE === 'x' && Helper::make() !== null && $data['p'] === 'acme/general/enabled';
    }

    private function own(): void
    {
    }
}
