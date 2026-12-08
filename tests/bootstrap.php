<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$vendorAutoload = $root . '/vendor/autoload.php';

if (is_file($vendorAutoload)) {
    require_once $vendorAutoload;
    $yiiFile = $root . '/vendor/yiisoft/yii2/Yii.php';
    if (is_file($yiiFile)) {
        require_once $yiiFile;
    }
} else {
    $sdkSrc = dirname($root) . '/php-sdk/src';
    spl_autoload_register(static function (string $class) use ($root, $sdkSrc): void {
        if (str_starts_with($class, 'Paymos\\Yii2\\Tests\\')) {
            $rel = str_replace('\\', '/', substr($class, strlen('Paymos\\Yii2\\Tests\\'))) . '.php';
            $path = $root . '/tests/' . $rel;
            if (is_file($path)) {
                require_once $path;
            }

            return;
        }
        if (str_starts_with($class, 'Paymos\\Yii2\\')) {
            $rel = str_replace('\\', '/', substr($class, strlen('Paymos\\Yii2\\'))) . '.php';
            $path = $root . '/src/' . $rel;
            if (is_file($path)) {
                require_once $path;
            }

            return;
        }
        if (str_starts_with($class, 'Paymos\\')) {
            $rel = str_replace('\\', '/', substr($class, strlen('Paymos\\'))) . '.php';
            $path = $sdkSrc . '/' . $rel;
            if (is_file($path)) {
                require_once $path;
            }
        }
    });
}

require_once __DIR__ . '/Stubs.php';
