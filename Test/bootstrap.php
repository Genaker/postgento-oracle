<?php
// MAGENTO_ROOT is a Magento with its vendor folder; nothing has to be installed in it.
$root = getenv('MAGENTO_ROOT') ?: dirname(__DIR__, 4);
require $root . '/vendor/autoload.php';
spl_autoload_register(static function (string $class): void {
    $prefix = 'Genaker\\OracleCompat\\';
    $file = dirname(__DIR__) . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (str_starts_with($class, $prefix) && is_file($file)) {
        require $file;
    }
});
