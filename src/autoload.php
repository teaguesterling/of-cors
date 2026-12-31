<?php
declare(strict_types=1);

// Loads OfCors\Foo\Bar from src/Foo/Bar.php. The server has no Composer vendor folder.
spl_autoload_register(static function (string $class): void {
    $prefix = 'OfCors\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});
