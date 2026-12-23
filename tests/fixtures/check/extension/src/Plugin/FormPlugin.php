<?php

namespace Acme\Ext\Plugin;

class FormPlugin
{
    public function afterSubmit($subject, $result) { return $result; }
    public function aroundValidate($subject, callable $proceed) { return $proceed(); }
}
