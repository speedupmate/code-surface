<?php
namespace Acme\Demo\Model;
class Send
{
    public const ADMIN_RESOURCE = 'Core_Sales::ship';
    public function run($authorization, $publisher, $message)
    {
        $authorization->isAllowed('Core_Sales::cancel');
        $publisher->publish('core.topic', $message);
    }
}
