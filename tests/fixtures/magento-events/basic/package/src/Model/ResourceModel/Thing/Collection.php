<?php
// Synthetic fixture written for this repo (collection events from $_eventPrefix).
namespace Acme\Events\Model\ResourceModel\Thing;

class Collection extends \Magento\Framework\Model\ResourceModel\Db\Collection\AbstractCollection
{
    protected $_eventPrefix = 'acme_thing_collection';
}
