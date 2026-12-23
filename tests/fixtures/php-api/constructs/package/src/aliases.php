<?php

class_alias(\Acme\PhpApi\Model\Value::class, 'Acme\Old\Value');
class_alias('Acme\PhpApi\Model\Color', \Acme\Old\Color::class);
if (!class_exists('Acme\Old\Thing')) {
    class_alias(\Acme\PhpApi\Model\AbstractThing::class, 'Acme\Old\Thing');
}
$name = 'Dyn';
class_alias(\Acme\PhpApi\Model\Value::class, $name);

spl_autoload_register(static function (string $class): void {
    $aliases = [
        'Acme\Legacy\Widget' => \Acme\PhpApi\Model\Value::class,
    ];
    $aliases['Acme\Legacy\Gadget'] = 'Acme\PhpApi\Model\Color';
    foreach (['Missing', 'Broken'] as $kind) {
        $aliases['Acme\\Legacy\\Exception\\' . $kind . 'Exception'] = \RuntimeException::class;
    }
    if (isset($aliases[$class])) {
        class_alias($aliases[$class], $class);
    }
});
