<?php
// Synthetic fixture written for this repo (model events from $_eventPrefix).
namespace Acme\Events\Model;

class Order extends \Magento\Framework\Model\AbstractModel
{
    protected $_eventPrefix = 'acme_order';
}
