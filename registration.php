<?php
use Genaker\OracleCompat\DB\Adapter\Pdo\OracleFactory;
use Genaker\OracleCompat\DB\Oracle;
use Genaker\OracleCompat\DB\OracleQuote;
use Magento\Framework\Component\ComponentRegistrar;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Setup\ConnectionAdapterRegistrar;

ComponentRegistrar::register(ComponentRegistrar::MODULE, 'Genaker_OracleCompat', __DIR__);

if (class_exists(ConnectionAdapterRegistrar::class)) {
    foreach (['oracle', 'oci'] as $engine) {
        ConnectionAdapterRegistrar::register(
            $engine,
            static fn (ObjectManagerInterface $objectManager, array $config) => new Oracle(
                $config,
                new OracleFactory($objectManager)
            ),
            static fn () => new OracleQuote()
        );
    }
}
