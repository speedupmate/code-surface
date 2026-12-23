<?php

namespace Acme\Events\Model;

use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Event\ManagerInterface as EventManager;

class Thing
{
    public const EVENT = 'acme_thing_constant';
    private EventManager $events;
    private $legacy;

    public function __construct(
        private readonly ManagerInterface $promoted,
        ManagerInterface $assigned,
        private readonly \Magento\Framework\App\Action\Context $context,
        protected $_eventManager = null,
    ) {
        $this->legacy = $assigned;
    }

    public function save(string $type, ?ManagerInterface $param = null): void
    {
        $this->events->dispatch('acme_thing_saved', ['thing' => $this]);
        $this->promoted->dispatch('acme_thing_promoted');
        $this->legacy->dispatch('acme_thing_assigned');
        $this->_eventManager->dispatch('acme_thing_' . $type);
        $this->context->getEventManager()->dispatch(self::EVENT);
        $param?->dispatch('acme_thing_param');
        $this->events->dispatch($type);
        $this->unknown->dispatch('acme_unresolved');
        $created = $this->objectManager->create(\Magento\Framework\Event\ManagerInterface::class);
        $created->dispatch('acme_thing_created_manager');
        $other = $this->objectManager->create(\Acme\Events\Model\Thing::class);
        $other->dispatch('acme_not_a_manager');
    }
}
