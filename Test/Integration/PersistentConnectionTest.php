<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\Test\Integration;

use Genaker\OracleCompat\DB\Connection\ConnectionFactory;
use Genaker\OracleCompat\DB\Connection\Functions;
use Genaker\OracleCompat\DB\Connection\TemporaryTables;

/**
 * A connection that PHP keeps between requests must not carry anything over from the previous one
 */
class PersistentConnectionTest extends OracleTestCase
{
    private const LOCK = "select get_lock('oc_left_over', 0) from dual";
    private const SESSION = "select sys_context('userenv', 'sid') from dual";

    private ConnectionFactory $factory;

    protected function setUp(): void
    {
        parent::setUp();
        (new Functions())->createAll($this->db->getConnection());
        $this->createProducts();
        $this->factory = new ConnectionFactory(new Functions(), 'fpm-fcgi');
        $this->startRequest();
    }

    public function testTheNextRequestGetsTheSameConnectionWithoutLeftovers(): void
    {
        $this->db->getConnection()->exec(
            'create global temporary table "OC_LEFT_OVER" (id number) on commit preserve rows'
        );
        $first = $this->open();
        $session = $this->value($first, self::SESSION);
        $this->assertSame('1', $this->value($first, self::LOCK));
        (new TemporaryTables(new Functions()))->share($first, 'oc_left_over');
        $first->exec('insert into oc_left_over values (1)');
        $first->exec("alter session set nls_numeric_characters=',.'");
        $other = $this->db->getConnection();
        $this->assertSame('0', $this->value($other, self::LOCK));
        unset($first);

        $this->startRequest();
        $second = $this->open();
        $this->assertSame($session, $this->value($second, self::SESSION));
        $this->assertSame('0', $this->value($second, 'select count(*) from oc_left_over'));
        $this->assertSame('1.5', $this->value($second, 'select to_char(3 / 2) from dual'));
        $this->assertSame('1', $this->value($other, self::LOCK));
        $this->value($other, "select release_lock('oc_left_over') from dual");
        $this->assertTrue((new TemporaryTables(new Functions()))->takeAlone($other, 'oc_left_over'));
        (new TemporaryTables(new Functions()))->release($other, 'oc_left_over');
    }

    public function testAnOpenTransactionIsNotContinued(): void
    {
        $first = $this->open();
        $first->beginTransaction();
        $first->exec("insert into oc_product (sku) values ('left')");
        unset($first);

        $this->startRequest();
        $this->open()->exec("insert into oc_product (sku) values ('new')");
        $this->assertSame(['new'], $this->db->fetchCol($this->from(self::TABLE, 'sku')));
    }

    public function testAdaptersOfOneRequestDoNotShareAConnection(): void
    {
        $first = $this->open();
        $second = $this->open();
        $this->assertNotSame($this->value($first, self::SESSION), $this->value($second, self::SESSION));
    }

    public function testAShopWithoutThePackageGetsIt(): void
    {
        $this->db->getConnection()->exec('drop package magento_session');
        $connection = $this->open();
        $this->assertSame('1', $this->value($connection, self::LOCK));
        $this->assertSame('1', $this->value($connection, "select release_lock('oc_left_over') from dual"));
    }

    public function testCommandsDoNotKeepTheConnection(): void
    {
        $this->assertTrue($this->factory->isPersistent(['persistent' => true]));
        $this->assertFalse($this->factory->isPersistent([]));
        $this->assertFalse((new ConnectionFactory(new Functions(), 'cli'))->isPersistent(['persistent' => true]));
    }

    private function open(): \PDO
    {
        return $this->factory->connect(['persistent' => true] + $this->db->getConfig());
    }

    private function startRequest(): void
    {
        (new \ReflectionProperty(ConnectionFactory::class, 'persistentCount'))->setValue(null, 0);
    }

    private function value(\PDO $connection, string $sql): string
    {
        return (string) $connection->query($sql)->fetchColumn();
    }
}
