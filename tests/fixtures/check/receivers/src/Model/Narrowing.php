<?php
// Synthetic fixture written for this repo (instanceof narrowing, one case per form).
namespace Acme\Receivers\Model;

use Acme\Pkg\Model\Item;
use Acme\Pkg\Model\Payment;

class Narrowing
{
    public function inIf($x): void
    {
        if ($x instanceof Item) {
            $x->getSku();
        }
        $x->afterIf();
    }

    public function inAnd($x): bool
    {
        return $x instanceof Item && $x->getQty() > 0;
    }

    public function earlyReturn($x): void
    {
        if (!$x instanceof Payment) {
            return;
        }
        $x->getMethod();
    }

    public function earlyContinue(array $list): void
    {
        foreach ($list as $y) {
            if (!$y instanceof Item) {
                continue;
            }
            $y->getPrice();
        }
        $y->outside();
    }

    public function reassigned($x): void
    {
        if ($x instanceof Item) {
            $x = $this->other();
            $x->getSku();
        }
    }

    public function elseBranch($x): void
    {
        if (!$x instanceof Item) {
            $x->notNarrowed();
        } else {
            $x->getName();
        }
    }

    public function closure($x): void
    {
        if ($x instanceof Item) {
            $f = function () use ($x) {
                return $x->inClosure();
            };
        }
    }

    public function chainVariable(\Acme\Pkg\Model\FormInterface $form): void
    {
        $r = $form->getField('a');
        if ($r instanceof Item && !$r->isVirtual()) {
            $r->getStock()->getQty();
        }
        $r->getValue();
    }

    private function other()
    {
        return null;
    }
}
