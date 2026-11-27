<?php
declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    $prefix = 'LabLink\\';
    if (str_starts_with($class, $prefix)) {
        $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

date_default_timezone_set('Asia/Hong_Kong');
