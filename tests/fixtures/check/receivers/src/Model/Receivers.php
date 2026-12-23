<?php
// Synthetic fixture written for this repo (one case per receiver rule).
namespace Acme\Receivers\Model;

use Acme\Pkg\Model\FormInterface;
use Acme\Pkg\Model\Item;
use Acme\Pkg\Exception\FooException;
use Acme\Pkg\Exception\BarException;
use Magento\Framework\App\ObjectManager;

class Receivers
{
    public function run(FormInterface $form, bool $flag): void
    {
        try {
            $form->submit();
        } catch (FooException | BarException $e) {
            $e->getMessage();
        }
        $payment = $this->payment();
        $payment->getAdditionalInformation('x');
        $this->checkout()->canSkipOrderReviewStep();
        foreach ($form->getFields() as $field) {
            $field->getName();
        }
        foreach ($this->items() as $item) {
            $item->getSku();
        }
        /** @var \Acme\Pkg\Model\Item $documented */
        $documented = $this->unknown();
        $documented->getPrice();
        array_map(fn (Item $i) => $i->getQty(), []);
        array_map(function (FormInterface $f) { return $f->getId(); }, []);
        ObjectManager::getInstance()->get(\Acme\Pkg\Model\Config::class)->getValue('a');
        $either = $flag ? new Item() : null;
        $either->getSku();
        $local = $this->unknown();
        $local->run();
        $same = $flag ? new Item() : new Item();
        $same->getQty();
        $mixed = $flag ? new Item() : $form;
        $mixed->getQty();
    }

    public function callbacks(FormInterface $form, bool $flag): void
    {
        $fields = $form->getFields();
        array_map(fn ($f) => $f->getName(), $fields);
        array_filter($form->getFields() ?? [], function ($f) {
            return $f->isRequired();
        });
        usort($this->items(), fn ($a, $b) => $a->getSku() <=> $b->getQty());
        array_reduce($this->items(), fn ($carry, $i) => $carry + $i->getPrice(), 0);
        array_filter($fields, fn ($k) => $k->isKey(), ARRAY_FILTER_USE_KEY);
        uksort($fields, fn ($ka, $kb) => $ka->cmp($kb));
        $maybe = $flag ? $form->getField('a') : null;
        $maybe->getValue();
    }

    public function afterGetList(\Acme\Pkg\Model\MethodList $subject, ?array $result): ?array
    {
        return array_filter($result ?? [], fn ($method) => $method->getCode() !== 'x');
    }

    private function payment(): ?\Acme\Pkg\Model\Payment
    {
        return null;
    }

    /**
     * @return \Acme\Pkg\Model\Checkout
     */
    private function checkout()
    {
        return null;
    }

    /**
     * @return Item[]
     */
    private function items(): array
    {
        return [];
    }

    private function unknown()
    {
        return null;
    }
}
