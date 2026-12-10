<?php
declare(strict_types=1);

date_default_timezone_set('Africa/Abidjan');

spl_autoload_register(static function (string $class): void {
    $prefix = 'AvivaRide\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $file = __DIR__ . DIRECTORY_SEPARATOR . str_replace('\\', DIRECTORY_SEPARATOR, $relative) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

AvivaRide\Config\Env::load();
