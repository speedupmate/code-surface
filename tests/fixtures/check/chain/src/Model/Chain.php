<?php
// Synthetic fixture written for this repo.
namespace Acme\Chain\Model;

class Chain
{
    public function __construct(private \Acme\Pkg\Model\ResultFactory $factory)
    {
    }

    public function run(\Acme\Pkg\Model\FormInterface $form, \Acme\Pkg\Model\ResultFactory $results): void
    {
        $results->createError()->withMessage('x');
        $field = $form->getField('email');
        $field->setAttribute('readonly', 'readonly');
        $field->getValue();
        $this->factory->createError()->withMessage('y')->block();
        $form->getFields();
        $quote = $this->factory->quote();
        $quote->getShippingAddress()->getEmail();
    }
}
