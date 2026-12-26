<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\Test\Integration\Framework;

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
        $connection = new \PDO(
            "oci:dbname=//{$this->_host}/{$this->_schema};charset=AL32UTF8",
            $this->_user,
            $this->_password,
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
        );
        $connection->exec(self::CLEAR);
    }

    /**
     * @inheritDoc
     */
    public function isDbDumpExists()
    {
        return false;
    }

    /**
     * @inheritDoc
     */
    public function storeDbDump()
    {
        // TODO: keep the data after the installation, about 12 test classes want it back.
    }

    /**
     * @inheritDoc
     */
    public function restoreFromDbDump()
    {
        throw new \LogicException('There is no dump of Oracle');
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
        return $this->_varPath . '/setup_dump_oracle_' . $this->_user . '.sql';
    }
}
