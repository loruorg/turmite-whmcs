<?php

declare(strict_types=1);

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'Turmite\\Whmcs\\')) {
        require __DIR__ . '/src/' . substr($class, 14) . '.php';
    }
});
