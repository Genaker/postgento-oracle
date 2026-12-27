<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\Test\Integration;

use Genaker\OracleCompat\DB\Connection\Functions;
use Magento\Framework\DB\Ddl\Table;
use Magento\Framework\DB\Ddl\Trigger;

/**
 * SQL that Magento writes for MySQL alone: SHOW, information_schema, locks
 */
class MysqlQuestionsTest extends OracleTestCase
{
    private const TRIGGER = 'oc_trg_after_insert';
    private const BODY = 'INSERT IGNORE INTO "oc_log" ("name") VALUES (NEW."name");';

    public function testATriggerIsReadAsItWasWritten(): void
    {
        $this->createTrigger();

        $triggers = $this->db->fetchAssoc(
            $this->db->select()
                ->from(['information_schema.TRIGGERS'], ['TRIGGER_NAME', 'ACTION_STATEMENT', 'EVENT_OBJECT_TABLE', 'DEFINER'])
                ->where('TRIGGER_SCHEMA = ?', 'any')
        );
        $this->assertSame(self::BODY, $triggers[self::TRIGGER]['ACTION_STATEMENT']);
        $this->assertSame(self::TABLE, $triggers[self::TRIGGER]['EVENT_OBJECT_TABLE']);
        $this->assertSame($this->db->fetchOne('SELECT CURRENT_USER()'), $triggers[self::TRIGGER]['DEFINER']);
        // The trigger for "on update" is not one of Magento.
        $this->assertCount(1, $triggers);

        $byName = 'SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_NAME = ?';
        $this->assertSame(self::TRIGGER, $this->db->fetchOne($byName, [self::TRIGGER]));
        $this->assertFalse($this->db->fetchOne($byName, ['other']));
    }

    public function testTheAdminNamesTheDatabase(): void
    {
        $resourceConnection = $this->createStub(\Magento\Framework\App\ResourceConnection::class);
        $resourceConnection->method('getConnection')->willReturn($this->db);
        [$name, $version] = (new \Genaker\OracleCompat\ViewModel\DatabaseVersion($resourceConnection))->get();
        $this->assertStringStartsWith('Oracle', $name);
        $this->assertStringNotContainsString('Release', $name);
        $this->assertMatchesRegularExpression('/^\d+(\.\d+)+$/', $version);
    }

    public function testATriggerIsRestoredFromItsText(): void
    {
        $this->createTrigger();

        $list = $this->db->query("SHOW TRIGGERS LIKE '" . self::TABLE . "'")->fetchAll();
        $this->assertSame([self::TRIGGER], array_column($list, 'Trigger'));
        $create = $this->db->query('SHOW CREATE TRIGGER ' . self::TRIGGER)->fetch()['SQL Original Statement'];
        $this->db->query('DROP TRIGGER IF EXISTS ' . self::TRIGGER);
        $this->assertSame([], $this->db->query("SHOW TRIGGERS LIKE '" . self::TABLE . "'")->fetchAll());
        $this->db->multiQuery($create);

        $this->db->insert(self::TABLE, ['sku' => 'x', 'name' => 'Logged']);
        $this->assertSame(['Logged'], $this->db->fetchCol('select "name" from "oc_log"'));
    }

    public function testStatusOfATableAndSeconds(): void
    {
        $this->createProducts();

        $status = $this->db->fetchRow("SHOW TABLE STATUS LIKE '" . self::TABLE . "'");
        $this->assertSame([self::TABLE, 'utf8mb4_general_ci'], [$status['Name'], $status['Collation']]);

        $this->assertEqualsWithDelta(time(), (int) $this->db->fetchOne('SELECT UNIX_TIMESTAMP()'), 5);
        $this->assertSame('86461', $this->db->fetchOne("SELECT UNIX_TIMESTAMP('1970-01-02 00:01:01')"));
    }

    public function testExpressionsWithoutBrackets(): void
    {
        $this->createProducts();
        $this->db->insertMultiple(self::TABLE, [
            ['sku' => 'media/Testing/a.jpg', 'name' => 'simple,virtual'],
            ['sku' => 'media/testing/b.jpg', 'name' => 'bundle'],
        ]);
        $find = fn (string $where, $value = null): array => $this->db->fetchCol(
            $this->from(self::TABLE, ['id'])->where($where, $value)->order('id')
        );

        $this->assertSame(['1'], $find('BINARY sku REGEXP ? ', '^media/Testing/[^\/]*$'));
        $this->assertSame(['1', '2'], $find('sku REGEXP ?', '^media/Testing/[^\/]*$'));
        $this->assertSame(['2'], $find('`sku` NOT REGEXP ?', 'a\.jpg$'));
        $this->assertSame(['1'], $find("(`name` IS NULL) OR (FIND_IN_SET('simple', `name`) AND FIND_IN_SET('virtual', `name`))"));
        $this->assertSame(['1'], $find("FIND_IN_SET('virtual', name) = 2"));
        $this->assertSame(
            ['1', '2'],
            $this->db->fetchCol('SELECT `t1`.`id` FROM `' . self::TABLE . '` AS `t1` FORCE INDEX(PRIMARY) ORDER BY 1')
        );
        $rows = $this->db->query('EXPLAIN ' . $this->from(self::TABLE))->fetchAll();
        $this->assertSame(2, (int) max(array_column($rows, 'rows')));
        $count = $this->from(self::TABLE, [new \Zend_Db_Expr('COUNT(DISTINCT p.id)')]);
        $this->assertSame(2, (int) max(array_column($this->db->query('EXPLAIN ' . $count)->fetchAll(), 'rows')));
    }

    public function testLocks(): void
    {
        $other = $this->connect();
        (new Functions())->createAll($this->db->getConnection());

        $this->assertSame('1', $this->db->fetchOne('SELECT GET_LOCK(?, ?);', ['oc_lock', 0]));
        $this->assertSame('1', $this->db->fetchOne('SELECT GET_LOCK(?, ?);', ['oc_lock', 0]), 'The same connection again');
        $this->assertSame('0', $other->fetchOne('SELECT GET_LOCK(?, ?);', ['oc_lock', 0]));
        $this->assertNotNull($other->fetchOne('SELECT IS_USED_LOCK(?);', ['oc_lock']));
        $this->assertSame('1', $this->db->fetchOne('SELECT RELEASE_LOCK(?);', ['oc_lock']));
        $this->assertNull($other->fetchOne('SELECT IS_USED_LOCK(?);', ['oc_lock']));
        $this->assertSame('1', $other->fetchOne('SELECT GET_LOCK(?, ?);', ['oc_lock', 0]));
        $other->closeConnection();
    }

    public function testFunctionsAreCreatedWhenTheyAreMissing(): void
    {
        $this->db->getConnection()->exec('drop function if exists find_in_set');

        $this->assertSame('2', $this->db->fetchOne("select FIND_IN_SET('b', 'a,B,c')"));
        $this->assertSame('0', $this->db->fetchOne("select FIND_IN_SET('d', 'a,b,c')"));
    }

    public function testShortTextIsCopiedToALongOne(): void
    {
        $this->createProducts();
        $this->addProducts();
        $this->db->createTable(
            $this->db->newTable('oc_long')
                ->addColumn('sku', Table::TYPE_TEXT, 64, ['nullable' => false, 'primary' => true])
                ->addColumn('body', Table::TYPE_TEXT, '2M', [])
        );
        $select = $this->from(self::TABLE, ['sku', 'name']);

        $this->db->query($this->db->insertFromSelect($select, 'oc_long', ['sku', 'body']));
        $this->db->update(self::TABLE, ['name' => 'new']);
        $this->db->query($this->db->insertFromSelect($select, 'oc_long', ['sku', 'body'], 1));

        $this->assertSame(['new', 'new', 'new'], $this->db->fetchCol('select "body" from "oc_long"'));
    }

    private function createTrigger(): void
    {
        $this->createProducts();
        $this->db->createTable($this->db->newTable('oc_log')->addColumn('name', Table::TYPE_TEXT, 255, []));
        $this->db->createTrigger(
            (new Trigger())->setName(self::TRIGGER)->setTime('AFTER')->setEvent('INSERT')->setTable(self::TABLE)
                ->addStatement(self::BODY)
        );
    }
}
