<?php
/**
 * Point the prepared integration tests of Magento to Oracle: php install-config.php <install config>
 */
declare(strict_types=1);

$config = [
    'db-engine' => 'oracle',
    'db-host' => '127.0.0.1:1521',
    'db-user' => 'magento',
    'db-password' => 'magento',
    'db-name' => 'FREEPDB1',
] + require $argv[1];
file_put_contents($argv[1], '<?php return ' . var_export($config, true) . ';');
