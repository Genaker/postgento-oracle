<?php
declare(strict_types=1);
// phpcs:disable Magento2.SQL.RawQuery -- settings of the session

namespace Genaker\OracleCompat\DB\Connection;

/**
 * Opens a connection to Oracle
 */
class ConnectionFactory
{
    /** Dates are read and written as in MySQL, and all times are in UTC */
    /** Dates have the time too, so that they can be compared with a text that has it. It is left out when they are read. */
    /** Magento writes values into the SQL; with shared cursors Oracle prepares such a query once, not for each value */
    private const SESSION = "alter session set nls_date_format='YYYY-MM-DD HH24:MI:SS'"
        . " nls_timestamp_format='YYYY-MM-DD HH24:MI:SS' nls_timestamp_tz_format='YYYY-MM-DD HH24:MI:SS'"
        . " nls_numeric_characters='.,' time_zone='UTC' cursor_sharing=force";

    /**
     * Build the address: host[:port] and the name of the service
     */
    public function dsn(array $config): string
    {
        $host = (string) $config['host'];
        if (!str_contains($host, ':')) {
            $host .= ':1521';
        }
        return 'oci:dbname=//' . $host . '/' . $config['dbname'] . ';charset=AL32UTF8';
    }

    /**
     * Connect
     */
    public function connect(array $config): \PDO
    {
        if (!extension_loaded('pdo_oci')) {
            throw new \Zend_Db_Adapter_Exception('The PHP extension pdo_oci is not installed.');
        }
        $options = [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_PREFETCH => 200]
            + array_filter($config['driver_options'] ?? [], 'is_int', ARRAY_FILTER_USE_KEY);
        if (!empty($config['persistent'])) {
            $options[\PDO::ATTR_PERSISTENT] = true;
        }
        $connection = new \PDO($this->dsn($config), $config['username'], $config['password'], $options);
        $connection->exec(self::SESSION);
        return $connection;
    }
}
