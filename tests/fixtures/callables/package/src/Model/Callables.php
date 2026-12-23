<?php

namespace Acme\Callables\Model;

use Acme\Pkg\Model\Helper;
use Magento\Framework\Event\ManagerInterface;

class Callables
{
    public function __construct(private Helper $helper, private ManagerInterface $eventManager, private \Magento\Framework\UrlInterface $url)
    {
    }

    public function all(\Magento\Framework\ObjectManagerInterface $objectManager): array
    {
        $create = $objectManager->create(...);
        $map = array_map(...);
        $this->eventManager->dispatch('acme_callables_' . sprintf(...));
        $this->eventManager->dispatch('acme_callables_done');
        return [$create, $map, $this->helper->format(...), $this->url->getUrl(...), $this->eventManager->dispatch(...)];
    }
}
