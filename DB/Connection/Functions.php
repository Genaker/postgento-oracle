<?php
declare(strict_types=1);

// phpcs:disable Magento2.SQL.RawQuery -- the SQL itself is the purpose of this class

namespace Genaker\OracleCompat\DB\Connection;

/**
 * Functions of MySQL that Magento writes in its queries, and Oracle does not have. BLOB_FROM_HEX is for the adapter:
 * hextoraw() of Oracle takes at most 32,767 digits.
 */
class Functions
{
    /** A lock of MySQL has a name, and here it is a number */
    private const LOCK = 'sys.dbms_utility.get_hash_value(name_of, 0, 1073741823)';

    private const SOURCES = [
        'BLOB_FROM_HEX' => '(digits clob) return blob is result blob; place number := 1; size_of number; begin'
            . ' if digits is null then return null; end if;'
            . ' size_of := dbms_lob.getlength(digits); dbms_lob.createtemporary(result, true);'
            . ' while place <= size_of loop'
            . ' dbms_lob.append(result, to_blob(hextoraw(dbms_lob.substr(digits, 32000, place)))); place := place + 32000;'
            . ' end loop; return result; end;',
        'GET_LOCK' => '(name_of varchar2, seconds number) return number is answer number; begin'
            . ' answer := sys.dbms_lock.request(id => ' . self::LOCK . ', timeout =>'
            . ' case when seconds < 0 then sys.dbms_lock.maxwait else seconds end);'
            // 4: this connection has it already
            . ' return case when answer in (0, 4) then 1 when answer = 1 then 0 end; end;',
        'RELEASE_LOCK' => '(name_of varchar2) return number is answer number; begin'
            . ' answer := sys.dbms_lock.release(' . self::LOCK . '); return case answer when 0 then 1 end; end;',
        'IS_USED_LOCK' => '(name_of varchar2) return number is answer number; begin'
            . ' answer := sys.dbms_lock.request(id => ' . self::LOCK . ', timeout => 0);'
            . ' if answer = 0 then answer := sys.dbms_lock.release(' . self::LOCK . '); return null; end if;'
            . ' return 1; end;',
        'FIND_IN_SET' => '(item varchar2, list varchar2) return number deterministic is place number; begin'
            . " place := instr(',' || lower(list) || ',', ',' || lower(item) || ',');"
            . " return case when item is null or list is null then null when place = 0 or instr(item, ',') > 0 then 0"
            . " else regexp_count(substr(',' || list, 1, place), ',') end; end;",
    ];

    /**
     * Create all functions
     */
    public function createAll(\PDO $connection): void
    {
        foreach (self::SOURCES as $name => $source) {
            // In its own transaction, so that the open one goes on
            $sql = str_replace("'", "''", "create or replace function $name$source");
            $connection->exec("declare pragma autonomous_transaction; begin execute immediate '$sql'; end;");
        }
        $errors = $connection->query(
            "select name || ': ' || text from user_errors where type = 'FUNCTION' and text like 'PLS-%'"
        )->fetchAll(\PDO::FETCH_COLUMN);
        if ($errors) {
            throw new \Zend_Db_Exception(
                'The database user needs "grant execute on sys.dbms_lock". Oracle says: ' . implode('; ', $errors)
            );
        }
    }

    /**
     * Create the functions if the error is about one of them
     */
    public function createMissing(\PDO $connection, string $error): bool
    {
        if (!preg_match('/ORA-(?:00904: "|06575: Package or function )(\w+)/', $error, $match) || !isset(self::SOURCES[$match[1]])) {
            return false;
        }
        $count = $connection->query(
            "select count(*) from user_objects where object_type = 'FUNCTION' and status = 'VALID' and object_name = '$match[1]'"
        )->fetchColumn();
        if ($count) {
            return false;
        }
        $this->createAll($connection);
        return true;
    }
}
