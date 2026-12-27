<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\Test\Integration\Framework;

use Genaker\OracleCompat\DB\Connection\ConnectionFactory;
use Magento\TestFramework\Db\AbstractDb;

/**
 * The database of Magento's integration tests
 */
class Database extends AbstractDb
{
    private const CLEAR = "begin
        for t in (select table_name n from user_tables) loop
            execute immediate 'drop table \"' || t.n || '\" cascade constraints purge';
        end loop;
        for s in (select sequence_name n from user_sequences where sequence_name not like 'ISEQ%') loop
            execute immediate 'drop sequence \"' || s.n || '\"';
        end loop;
        for v in (select view_name n from user_views) loop
            execute immediate 'drop view \"' || v.n || '\"';
        end loop;
    end;";

    /**
     * @inheritDoc
     */
    public function cleanup()
    {
        $this->connection()->exec(self::CLEAR);
    }

    /**
     * @inheritDoc
     */
    public function isDbDumpExists()
    {
        return is_file($this->getSetupDbDumpFilename());
    }

    /**
     * @inheritDoc
     */
    public function storeDbDump()
    {
        (new Dump($this->connection(), $this->getSetupDbDumpFilename()))->store();
    }

    /**
     * @inheritDoc
     */
    public function restoreFromDbDump()
    {
        (new Dump($this->connection(), $this->getSetupDbDumpFilename()))->restore();
    }

    /**
     * @inheritDoc
     */
    public function getVendorName()
    {
        return 'oracle';
    }

    /**
     * @inheritDoc
     */
    protected function getSetupDbDumpFilename()
    {
        return $this->_varPath . '/setup_dump_oracle_' . $this->_user . '.data';
    }

    private function connection(): \PDO
    {
        return (new ConnectionFactory(new \Genaker\OracleCompat\DB\Connection\Functions()))->connect([
            'host' => $this->_host,
            'dbname' => $this->_schema,
            'username' => $this->_user,
            'password' => $this->_password,
        ]);
    }
}
