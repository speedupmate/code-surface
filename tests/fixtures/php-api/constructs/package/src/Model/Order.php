<?php
// Synthetic fixture written for this repo (@method members).
namespace Acme\Constructs\Model;

use Acme\Constructs\Api\ThingInterface as Thing;

/**
 * @method string getCustomerEmail()
 * @method $this setCustomerEmail(string $email)
 * @method Thing|null getThing()
 * @method static \Acme\Constructs\Model\Order load(int $id, ?string $field = null)
 * @method int getRealOne()
 */
class Order
{
    protected $_eventPrefix = 'acme_order';

    public function getRealOne(): int
    {
        return 1;
    }

    /**
     * @return Thing|null
     */
    public function getDocumentedThing()
    {
        return null;
    }
}
