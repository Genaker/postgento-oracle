<?php
declare(strict_types=1);

// phpcs:disable Magento2.SQL.RawQuery -- the SQL itself is the purpose of this class

namespace Genaker\OracleCompat\DB\Connection;

/**
 * Functions of MySQL that Magento writes in its queries, and Oracle does not have. BLOB_FROM_HEX is for the adapter:
 * hextoraw() of Oracle takes at most 32,767 digits.
 *
 * The package MAGENTO_SESSION knows the locks and the temporary tables of the connection. PHP can keep a connection for the
 * next request, and Oracle cannot tell which locks it has.
 */
class Functions
{
    /** A lock of MySQL has a name, and here it is a number */
    private const LOCK = 'sys.dbms_utility.get_hash_value(name_of, 0, 1073741823)';

    private const PACKAGE = 'MAGENTO_SESSION';

    private const PACKAGE_SOURCES = [
        'package ' . self::PACKAGE . ' as'
            . ' function request(id_of number, mode_of number, seconds number) return number;'
            . ' function release(id_of number) return number;'
            . ' procedure use_table(name_of varchar2); procedure leave_table(name_of varchar2); procedure clean; end;',
        'package body ' . self::PACKAGE . ' as'
            . ' type ids is table of boolean index by pls_integer; type names is table of boolean index by varchar2(128);'
            . ' locks ids; tables names;'
            . ' function request(id_of number, mode_of number, seconds number) return number is answer number; begin'
            . ' answer := sys.dbms_lock.request(id_of, mode_of, seconds);'
            // 4: this connection has the lock already, only its kind can change
            . ' if answer = 4 then answer := sys.dbms_lock.convert(id_of, mode_of, seconds); end if;'
            . ' if answer in (0, 4) then locks(id_of) := true; end if; return answer; end;'
            . ' function release(id_of number) return number is begin'
            . ' locks.delete(id_of); return sys.dbms_lock.release(id_of); end;'
            . ' procedure use_table(name_of varchar2) is begin tables(name_of) := true; end;'
            . ' procedure leave_table(name_of varchar2) is begin tables.delete(name_of); end;'
            . ' procedure clean is id_of pls_integer; name_of varchar2(128); answer number; begin rollback;'
            . ' name_of := tables.first; while name_of is not null loop'
            . ' begin execute immediate \'truncate table "\' || name_of || \'"\';'
            . ' exception when others then if sqlcode <> -942 then raise; end if; end;'
            . ' name_of := tables.next(name_of); end loop; tables.delete;'
            . ' id_of := locks.first; while id_of is not null loop'
            . ' answer := sys.dbms_lock.release(id_of); id_of := locks.next(id_of); end loop; locks.delete; end; end;',
    ];

    private const SOURCES = [
        'BLOB_FROM_HEX' => '(digits clob) return blob is result blob; place number := 1; size_of number; begin'
            . ' if digits is null then return null; end if;'
            . ' size_of := dbms_lob.getlength(digits); dbms_lob.createtemporary(result, true);'
            . ' while place <= size_of loop'
            . ' dbms_lob.append(result, to_blob(hextoraw(dbms_lob.substr(digits, 32000, place)))); place := place + 32000;'
            . ' end loop; return result; end;',
        'GET_LOCK' => '(name_of varchar2, seconds number) return number is answer number; begin'
            . ' answer := ' . self::PACKAGE . '.request(' . self::LOCK . ', sys.dbms_lock.x_mode,'
            . ' case when seconds < 0 then sys.dbms_lock.maxwait else seconds end);'
            . ' return case when answer in (0, 4) then 1 when answer = 1 then 0 end; end;',
        'RELEASE_LOCK' => '(name_of varchar2) return number is answer number; begin'
            . ' answer := ' . self::PACKAGE . '.release(' . self::LOCK . '); return case answer when 0 then 1 end; end;',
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
        $sources = self::PACKAGE_SOURCES;
        foreach (self::SOURCES as $name => $source) {
            $sources[] = "function $name$source";
        }
        foreach ($sources as $source) {
            // In its own transaction, so that the open one goes on
            $sql = str_replace("'", "''", "create or replace $source");
            $connection->exec("declare pragma autonomous_transaction; begin execute immediate '$sql'; end;");
        }
        $errors = $connection->query(
            "select name || ': ' || text from user_errors where type in ('FUNCTION', 'PACKAGE', 'PACKAGE BODY') and text like 'PLS-%'"
        )->fetchAll(\PDO::FETCH_COLUMN);
        if ($errors) {
            throw new \Zend_Db_Exception(
                'The database user needs "grant execute on sys.dbms_lock". Oracle says: ' . implode('; ', $errors)
            );
        }
    }

    /**
     * Forget what the request before this one has left: its transaction, its locks, the rows of its temporary tables
     */
    public function clean(\PDO $connection): void
    {
        $this->withPackage($connection, static fn () => $connection->exec('begin ' . self::PACKAGE . '.clean; end;'));
    }

    /**
     * Do something that needs the package. A shop that was installed without it gets it now.
     */
    public function withPackage(\PDO $connection, callable $do): mixed
    {
        try {
            return $do();
        } catch (\PDOException $e) {
            // Not declared, not valid, or created again since this connection has used it
            if (!preg_match('/PLS-00201|PLS-00302|PLS-00905|ORA-0406[158]/', $e->getMessage())) {
                throw $e;
            }
            if (!str_contains($e->getMessage(), 'ORA-04068')) {
                $this->createAll($connection);
            }
            return $do();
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
