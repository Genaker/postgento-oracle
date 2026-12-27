<?php
declare(strict_types=1);
// phpcs:disable Magento2.SQL.RawQuery -- the SQL itself is the purpose of this class

namespace Genaker\OracleCompat\DB\Adapter\Pdo;

use Genaker\OracleCompat\DB\Connection\BindCoercer;
use Genaker\OracleCompat\DB\Connection\ConnectionFactory;
use Genaker\OracleCompat\DB\Connection\DdlCache;
use Genaker\OracleCompat\DB\Connection\ExceptionMapper;
use Genaker\OracleCompat\DB\Connection\Functions;
use Genaker\OracleCompat\DB\Connection\Sequences;
use Genaker\OracleCompat\DB\Connection\TemporaryTables;
use Genaker\OracleCompat\DB\Dialect\BinaryColumns;
use Genaker\OracleCompat\DB\Dialect\ColumnsAsText;
use Genaker\OracleCompat\DB\Dialect\AggregateWithSelect;
use Genaker\OracleCompat\DB\Dialect\ColumnType;
use Genaker\OracleCompat\DB\Dialect\EmptyText;
use Genaker\OracleCompat\DB\Dialect\LongLists;
use Genaker\OracleCompat\DB\Dialect\OrderSearch;
use Genaker\OracleCompat\DB\Dialect\LongTexts;
use Genaker\OracleCompat\DB\Dialect\MixedComparison;
use Genaker\OracleCompat\DB\Dialect\MysqlFunctions;
use Genaker\OracleCompat\DB\Dialect\MysqlStatements;
use Genaker\OracleCompat\DB\Dialect\Name;
use Genaker\OracleCompat\DB\Dialect\RowsSql;
use Genaker\OracleCompat\DB\Dialect\SelectWriteSql;
use Genaker\OracleCompat\DB\Dialect\ShortTexts;
use Genaker\OracleCompat\DB\Dialect\SqlExpressions;
use Genaker\OracleCompat\DB\Dialect\SqlText;
use Genaker\OracleCompat\DB\Dialect\TableSql;
use Genaker\OracleCompat\DB\Introspection\SchemaIntrospector;
use Genaker\OracleCompat\DB\OracleSelect;
use Genaker\OracleCompat\DB\SelectFactory;
use Genaker\OracleCompat\DB\Statement\Oracle as StatementOracle;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\Cache\FrontendInterface;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Adapter\DuplicateException;
use Magento\Framework\DB\Adapter\SqlDialectInterface;
use Magento\Framework\DB\Ddl\Table;
use Magento\Framework\DB\Ddl\Trigger;
use Magento\Framework\DB\ExpressionConverter;
use Magento\Framework\DB\LoggerInterface;
use Magento\Framework\DB\Profiler;
use Magento\Framework\DB\Query\Generator as QueryGenerator;
use Magento\Framework\DB\Select;
use Magento\Framework\Setup\SchemaListener;
use Magento\Framework\Stdlib\DateTime;

/**
 * Magento's database adapter for Oracle
 */
class Oracle extends \Zend_Db_Adapter_Pdo_Oci implements AdapterInterface, SqlDialectInterface
{
    public const DDL_DESCRIBE = 1;
    public const DDL_CREATE = 2;
    public const DDL_INDEX = 3;
    public const DDL_FOREIGN_KEY = 4;

    private const REMEMBERED = 50;

    protected $_defaultStmtClass = StatementOracle::class;

    private int $transactionLevel = 0;
    private bool $isRolledBack = false;
    /** @var string|null The id of the latest new row, if it is known without asking */
    private ?string $lastId = null;
    /** @var string|null The table of the latest INSERT */
    private ?string $lastTable = null;
    /** @var array|null Written rows, null if nobody wants them */
    private ?array $written = null;

    private bool $isOwnWrite = false;
    /** Changes of temporary tables run in a transaction of their own */
    private bool $isTransactionKept = false;
    /** @var bool[] Temporary tables that this connection made */
    private array $ownTemporary = [];

    /** Temporary tables that nobody can drop while this connection works with them */
    private array $heldTemporary = [];

    /** What the temporary tables made by createTemporaryTableLike() look like */
    private array $copies = [];

    /** Tables that are dropped for the caller, but stay empty in the database for the next time */
    private array $aside = [];

    /** How many times a copy was dropped */
    private array $timesDropped = [];
    /** @var string[] Temporary tables to remove after the transaction */
    private array $dropped = [];
    /** @var array<string, array<int, string>> SQL to run when the first one ends with an error, by its number */
    private array $otherSql = [];
    private ?SchemaListener $schemaListener = null;
    private ?QueryGenerator $queryGenerator = null;

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly SelectFactory $selectFactory,
        private readonly DateTime $dateTime,
        private readonly ConnectionFactory $connectionFactory,
        private readonly ExceptionMapper $exceptionMapper,
        private readonly BindCoercer $bindCoercer,
        private readonly DdlCache $ddlCache,
        private readonly Sequences $sequences,
        private readonly SchemaIntrospector $introspector,
        private readonly ColumnType $types,
        private readonly TableSql $tableSql,
        private readonly RowsSql $rowsSql,
        private readonly SqlExpressions $expressions,
        private readonly SelectWriteSql $selectWriteSql,
        private readonly SqlText $sqlText,
        private readonly MysqlStatements $mysqlStatements,
        private readonly Functions $functions,
        private readonly MixedComparison $mixedComparison,
        private readonly LongTexts $longTexts,
        private readonly BinaryColumns $binaryColumns,
        private readonly ColumnsAsText $columnsAsText,
        private readonly MysqlFunctions $mysqlFunctions,
        private readonly AggregateWithSelect $aggregateWithSelect,
        private readonly LongLists $longLists,
        private readonly OrderSearch $orderSearch,
        private readonly TemporaryTables $temporaryTables,
        private readonly ShortTexts $shortTexts,
        array $config = []
    ) {
        parent::__construct($config);
    }

    // Connection and quoting

    /**
     * @inheritDoc
     */
    protected function _connect()
    {
        if ($this->_connection) {
            return;
        }
        $this->logger->startTimer();
        try {
            $this->_connection = $this->connectionFactory->connect($this->_config);
            $this->ownTemporary = $this->heldTemporary = $this->copies = $this->aside = [];
        } catch (\PDOException $e) {
            throw new \Zend_Db_Adapter_Exception($e->getMessage(), (int) $e->getCode(), $e);
        }
        $this->logger->logStats(LoggerInterface::TYPE_CONNECT, '');
    }

    /**
     * @inheritDoc
     */
    protected function _quote($value)
    {
        $value = (string) $value;
        return $value === '' ? EmptyText::SQL : "'" . str_replace("'", "''", $value) . "'";
    }

    /**
     * @inheritDoc
     */
    public function quoteInto($text, $value, $type = null, $count = null)
    {
        if ($value === []) {
            $value = new \Zend_Db_Expr('NULL');
        }
        if ($value instanceof \DateTimeInterface) {
            $value = $value->format('Y-m-d H:i:s');
        }
        $text = (string) $text;
        $list = $this->longLists->select($text, $value);
        if ($list !== null) {
            return str_replace('?', $list, $text);
        }
        if (is_int($value) && !str_contains((string) preg_replace("/'(?:[^']|'')*'/", '', $text), '?')) {
            // REPLACE(value, ',?,', ','): the number is a part of a text that has its quotes already
            return str_replace('?', (string) $value, $text);
        }
        if (is_string($value) || $value instanceof \Zend_Db_Expr) {
            $escaped = $this->expressions->withEscape($text, (string) $value);
            if ($escaped !== $text) {
                $text = $escaped;
                $pattern = $this->expressions->likePattern((string) $value);
                $value = is_string($value) ? $pattern : new \Zend_Db_Expr($pattern);
            }
        }
        return parent::quoteInto($text, $value, $type, $count);
    }

    /**
     * @inheritDoc
     */
    public function limit($sql, $count, $offset = 0)
    {
        return $sql . ($offset ? ' OFFSET ' . (int) $offset . ' ROWS' : '') . ' FETCH NEXT ' . (int) $count . ' ROWS ONLY';
    }

    /**
     * @inheritDoc
     */
    public function select()
    {
        return $this->selectFactory->create($this);
    }

    // Queries

    /**
     * @inheritDoc
     */
    public function query($sql, $bind = [])
    {
        $this->_connect();
        if ($sql instanceof Select && empty($bind)) {
            $bind = $sql->getBind();
        }
        $bind = is_array($bind) ? $bind : [$bind];
        $sql = $sql instanceof OracleSelect ? $sql->assembleForResult() : (string) $sql;
        $others = $this->otherSql[$sql] ?? [];
        if (preg_match('/^\s*(?:create|drop)\s+[td]/i', $sql) && $this->changedAsInMysql($sql)) {
            $sql = 'select 1 from dual';
        }
        $sql = $this->mysqlStatements->translate($sql);
        if (preg_match('/^\s*(?:select|insert|update|delete)\b.*;\s*$/is', $sql)) {
            $sql = rtrim($sql, "; \n\r\t");
        }
        $sql = $this->longLists->inQuery($sql);
        $sql = $this->orderSearch->together($sql);
        if (stripos($sql, 'timestampdiff') !== false) {
            // Oracle has it too, but counts a started day as a whole one
            $sql = $this->mysqlFunctions->translate($sql);
        }
        $sql = $this->longTexts->ignoreCase($sql, $this->describeTable(...));
        if (!$this->isOwnWrite) {
            $sql = $this->binaryColumns->insert($sql, $this->describeTable(...));
        }
        $sql = $this->binaryColumns->compare($sql, $this->describeTable(...));
        $sql = $this->columnsAsText->asInMysql($sql, $this->describeTable(...));
        [$statement, $values, $names] = $this->sqlText->prepare($sql, $bind);
        $isOwnWrite = $this->isOwnWrite;
        $this->isOwnWrite = false;
        $result = null;
        $this->logger->startTimer();
        try {
            $result = parent::query($statement, $values);
            if ($result instanceof StatementOracle) {
                $result->setNames($names);
                $result->setWithShortTexts(
                    fn (array $columns, array $texts) => $this->readShortTexts((string) $statement, $values, $columns, $texts)
                );
                if (stripos($sql, 'to_char(') !== false) {
                    $result->setAgain(fn (\Exception $e) => $this->readLongTexts($e, $sql, $bind));
                }
            }
        } catch (\Exception $e) {
            if ($this->_profiler instanceof Profiler) {
                $this->_profiler->queryEndLast();
            }
            if ($this->functions->createMissing($this->_connection, $e->getMessage())) {
                return $this->query($sql, $bind);
            }
            $code = $this->exceptionMapper->code($e);
            if (in_array($code, ExceptionMapper::NOT_UNDERSTOOD, true)) {
                $corrected = $this->mysqlFunctions->translate($sql);
                if ($corrected !== $sql) {
                    return $this->queryCorrected($corrected, $bind, $others);
                }
            }
            if ($code === ExceptionMapper::NO_SUCH_COLUMN) {
                $corrected = $this->mysqlFunctions->quotedText($sql, $e->getMessage());
                if ($corrected !== $sql) {
                    return $this->queryCorrected($corrected, $bind, $others);
                }
            }
            if ($code === ExceptionMapper::NOT_A_CONDITION) {
                $corrected = $this->mysqlFunctions->textConditions($sql);
                if ($corrected !== $sql) {
                    return $this->queryCorrected($corrected, $bind, $others);
                }
            }
            if (in_array($code, ExceptionMapper::NOT_A_NUMBER, true)) {
                [$corrected, $correctedBind] = $this->mixedComparison->correct($sql, $bind, $this->describeTable(...));
                if ($corrected !== $sql || $correctedBind !== $bind) {
                    return $this->queryCorrected($corrected, $correctedBind, $others);
                }
            }
            $result = $this->readLongTexts($e, $sql, $bind);
            if ($result !== null) {
                return $result;
            }
            if (in_array($code, ExceptionMapper::LONG_TEXT, true)) {
                $corrected = $this->longTexts->correct($sql, $this->describeTable(...));
                if ($corrected !== $sql) {
                    return $this->queryCorrected($corrected, $bind, $others);
                }
            }
            if ($code === ExceptionMapper::NOT_GROUPED) {
                $corrected = $this->aggregateWithSelect->correct($sql);
                if ($corrected !== $sql) {
                    return $this->queryCorrected($corrected, $bind, $others);
                }
            }
            $mapped = $this->exceptionMapper->map($e, $sql);
            $second = $others[$code] ?? null;
            if ($second !== null) {
                return $this->query($second, $bind);
            }
            throw $mapped;
        } finally {
            $this->logger->logStats(LoggerInterface::TYPE_QUERY, $sql, $bind, $result);
        }
        if (!$isOwnWrite && preg_match('/^\s*(?:insert\s+into|merge\s+into)\s+"?([\w$#]+)"?/i', $sql, $match)) {
            $this->afterWrite(strtolower($match[1]), $sql);
        }
        return $result;
    }

    /**
     * Run a corrected query. It keeps what to run instead of it after an error.
     */
    private function queryCorrected(string $sql, array $bind, array $others)
    {
        foreach ($others as $code => $other) {
            $this->rememberOther($sql, $code, $other);
        }
        return $this->query($sql, $bind);
    }

    /**
     * Restore a trigger, or drop a table or the database, that Magento wrote in SQL by itself
     */
    private function changedAsInMysql(string $sql): bool
    {
        if (preg_match('/^\s*drop\s+table\s+(?:if\s+exists\s+)?[`"]?(\w+)[`"]?[\s;]*$/i', $sql, $match)) {
            $this->dropTable($match[1]);
            return true;
        }
        if (preg_match('/^\s*(create|drop)\s+database\s+(?:if\s+(?:not\s+)?exists\s+)?[`"]?[\w.$#]+[`"]?[\s;]*$/i', $sql, $match)) {
            if (strtolower($match[1]) === 'drop') {
                $this->removeEverything();
            }
            return true;
        }
        if (!preg_match(
            '/^\s*create\s+trigger\s+[`"]?(\w+)[`"]?\s+(before|after)\s+(insert|update|delete)\s+on\s+[`"]?(\w+)[`"]?'
            . '\s+for\s+each\s+row\s+begin\s(.*)\send[\s;]*$/is',
            $sql,
            $match
        )) {
            return false;
        }
        [, $name, $time, $event, $table, $body] = $match;
        $trigger = (new Trigger())->setName($name)->setTime(strtoupper($time))->setEvent(strtoupper($event))->setTable($table);
        $this->createTrigger($trigger->addStatement(trim($body)));
        return true;
    }

    /**
     * Leave the database empty. What MySQL calls a database is all that belongs to the user in Oracle.
     */
    private function removeEverything(): void
    {
        $this->ddl(<<<'SQL'
            begin
                for t in (select table_name name, temporary from user_tables where nested = 'NO') loop
                    if t.temporary = 'Y' then
                        execute immediate 'truncate table "' || t.name || '"';
                    end if;
                    execute immediate 'drop table "' || t.name || '" cascade constraints purge';
                end loop;
                for o in (select object_name name, object_type type from user_objects
                    where object_type in ('VIEW', 'SEQUENCE', 'FUNCTION', 'PROCEDURE', 'PACKAGE')
                        and generated = 'N' and object_name not like 'ISEQ$$%') loop
                    execute immediate 'drop ' || o.type || ' "' || o.name || '"';
                end loop;
            end;
            SQL);
        $this->resetDdlCache();
    }

    /**
     * Keep the ids right after an INSERT that was not built here
     */
    private function afterWrite(string $table, string $sql): void
    {
        $this->lastTable = $table;
        $this->lastId = null;
        $column = $this->identity($table);
        $list = $column && preg_match('/^[^(]*\(([^()]*)\)|insert\s*\(([^()]*)\)/i', $sql, $match) ? end($match) : '';
        if ($column && preg_match('/(?<![\w])"?' . preg_quote($column['COLUMN_NAME'], '/') . '"?(?![\w])/i', $list)) {
            $id = $this->fetchOne(sprintf('select max(%s) from %s', Name::quote($column['COLUMN_NAME']), Name::quote($table)));
            $this->sequences->moveAfter($this->_connection, $column['SEQUENCE'], (int) $id);
            $this->lastId = (string) $id;
        }
    }

    /**
     * @inheritDoc
     */
    public function multiQuery($sql, $bind = [])
    {
        return $this->query($sql, $bind);
    }

    /**
     * Work with a temporary table. MySQL leaves the open transaction as it is then, Oracle would commit it.
     */
    private function keepTransaction(callable $change): void
    {
        $before = $this->isTransactionKept;
        $this->isTransactionKept = $this->transactionLevel > 0;
        try {
            $change();
        } finally {
            $this->isTransactionKept = $before;
        }
    }

    /**
     * Remove the temporary tables that were dropped while a transaction was open
     */
    private function removeDropped(): void
    {
        while ($this->transactionLevel === 0 && $this->dropped) {
            $this->remove(array_pop($this->dropped));
        }
    }

    /**
     * Change the structure. PDO would take ":new" in a trigger for a parameter, so nothing is prepared here.
     */
    private function ddl(string $sql, string $original = ''): void
    {
        $this->_connect();
        [$sql] = $this->sqlText->prepare($sql);
        $sql = str_replace(MysqlStatements::ORIGINAL, '/*MAGENTO ' . $original . ' MAGENTO*/', $sql);
        $isInTransaction = $this->transactionLevel > 0;
        $this->logger->startTimer();
        try {
            $this->_connection->exec($isInTransaction ? $this->tableSql->inOwnTransaction($sql) : $sql);
        } catch (\PDOException $e) {
            if ($isInTransaction && !$this->isTransactionKept
                && in_array($this->exceptionMapper->code($e), ExceptionMapper::USED_BY_TRANSACTION, true)
            ) {
                // The open transaction has changed this table. It ends here, as in MySQL.
                $this->_connection->exec($sql);
                return;
            }
            throw $this->exceptionMapper->map(
                new \Zend_Db_Statement_Exception($e->getMessage() . ', query was: ' . $sql, (int) $e->getCode(), $e)
            );
        } finally {
            $this->logger->logStats(LoggerInterface::TYPE_QUERY, $sql);
        }
    }

    /**
     * @inheritDoc
     */
    public function lastInsertId($tableName = null, $primaryKey = null)
    {
        $this->_connect();
        if ($this->lastId !== null) {
            return $this->lastId;
        }
        $table = $this->lastTable ?? ($tableName ? $this->bareName($tableName) : null);
        $column = $table === null ? null : $this->identity($table);
        return $column ? $this->sequences->last($this->_connection, $column['SEQUENCE']) ?? '0' : '0';
    }

    /**
     * Get the column that gets its value by itself
     */
    private function identity(string $table): ?array
    {
        foreach ($this->describeTable($table) as $column) {
            if ($column['IDENTITY']) {
                return $column;
            }
        }
        return null;
    }

    // Transactions: only the outer one is real

    /**
     * @inheritDoc
     */
    public function beginTransaction()
    {
        if ($this->isRolledBack) {
            throw new \Exception(AdapterInterface::ERROR_ROLLBACK_INCOMPLETE_MESSAGE);
        }
        if ($this->transactionLevel === 0) {
            $this->logger->startTimer();
            parent::beginTransaction();
            $this->logger->logStats(LoggerInterface::TYPE_TRANSACTION, 'BEGIN');
        }
        ++$this->transactionLevel;
        return $this;
    }

    /**
     * @inheritDoc
     */
    public function commit()
    {
        if ($this->transactionLevel === 0) {
            throw new \Exception(AdapterInterface::ERROR_ASYMMETRIC_COMMIT_MESSAGE);
        }
        if ($this->isRolledBack) {
            throw new \Exception(AdapterInterface::ERROR_ROLLBACK_INCOMPLETE_MESSAGE);
        }
        if ($this->transactionLevel === 1) {
            $this->logger->startTimer();
            try {
                parent::commit();
            } catch (\Exception $e) {
                if ($this->exceptionMapper->code($e) !== ExceptionMapper::COMMITTED_WITH_OPEN_LOB) {
                    throw $e;
                }
                // Everything is written; without this PDO thinks that the transaction still runs
                $this->_connection->rollBack();
            }
            $this->logger->logStats(LoggerInterface::TYPE_TRANSACTION, 'COMMIT');
        }
        --$this->transactionLevel;
        $this->removeDropped();
        return $this;
    }

    /**
     * @inheritDoc
     */
    public function rollBack()
    {
        if ($this->transactionLevel === 0) {
            throw new \Exception(AdapterInterface::ERROR_ASYMMETRIC_ROLLBACK_MESSAGE);
        }
        if ($this->transactionLevel === 1) {
            $this->logger->startTimer();
            parent::rollBack();
            $this->isRolledBack = false;
            $this->logger->logStats(LoggerInterface::TYPE_TRANSACTION, 'ROLLBACK');
        } else {
            $this->isRolledBack = true;
        }
        --$this->transactionLevel;
        $this->removeDropped();
        return $this;
    }

    /**
     * @inheritDoc
     */
    public function getTransactionLevel()
    {
        return $this->transactionLevel;
    }

    // Structure of the tables

    /**
     * Get the name of a table without the schema and quotes
     */
    private function bareName(mixed $table): string
    {
        $table = (string) (is_array($table) ? end($table) : $table);
        $position = strrpos($table, '.');
        return strtolower(trim($position === false ? $table : substr($table, $position + 1), '"'));
    }

    /**
     * Quote the name of a table
     */
    private function table(mixed $table): string
    {
        return Name::quote($this->bareName($table));
    }

    /**
     * @inheritDoc
     */
    public function isTableExists($tableName, $schemaName = null)
    {
        return !isset($this->aside[strtoupper($this->bareName($tableName))]) && $this->fetchOne(
            'select count(*) from user_tables where table_name = :of_table',
            ['of_table' => strtoupper($this->bareName($tableName))]
        );
    }

    /**
     * Read a description from the cache or from the database
     */
    private function remembered(string $table, int $type, callable $read): array
    {
        $data = $this->ddlCache->load($table, $type);
        if ($data === false) {
            $data = $read($this, $table);
            $this->ddlCache->save($table, $type, $data);
        }
        return $data;
    }

    /**
     * @inheritDoc
     */
    public function describeTable($tableName, $schemaName = null)
    {
        return $this->remembered($this->bareName($tableName), self::DDL_DESCRIBE, $this->introspector->columns(...));
    }

    /**
     * @inheritDoc
     */
    public function getIndexList($tableName, $schemaName = null)
    {
        return $this->remembered($this->bareName($tableName), self::DDL_INDEX, $this->introspector->indexes(...));
    }

    /**
     * @inheritDoc
     */
    public function getForeignKeys($tableName, $schemaName = null)
    {
        return $this->remembered($this->bareName($tableName), self::DDL_FOREIGN_KEY, $this->introspector->foreignKeys(...));
    }

    /**
     * @inheritDoc
     */
    public function tableColumnExists($tableName, $columnName, $schemaName = null)
    {
        return isset($this->describeTable($tableName)[$columnName]);
    }

    /**
     * @inheritDoc
     */
    public function getTables($likeCondition = null)
    {
        return $this->fetchCol(
            'select lower(table_name) from user_tables'
            . ($likeCondition === null ? '' : $this->quoteInto(' where lower(table_name) like ?', $likeCondition))
            . ' order by table_name'
        );
    }

    /**
     * @inheritDoc
     */
    public function listTables()
    {
        return $this->getTables();
    }

    /**
     * @inheritDoc
     */
    public function showTableStatus($tableName, $schemaName = null)
    {
        $table = $this->bareName($tableName);
        if (!$this->isTableExists($table)) {
            return false;
        }
        $identity = $this->identity($table);
        $next = $identity === null ? null : (int) $this->fetchOne(
            sprintf('select coalesce(max(%s), 0) + 1 from %s', Name::quote($identity['COLUMN_NAME']), Name::quote($table))
        );
        return [
            'Name' => $table,
            'Engine' => 'innodb',
            'Rows' => 0,
            'Auto_increment' => $next === null ? null : (string) $next,
            'Collation' => 'utf8mb4_general_ci',
            'Comment' => '',
        ];
    }

    /**
     * @inheritDoc
     */
    public function getPrimaryKeyName($tableName, $schemaName = null)
    {
        return 'PRIMARY';
    }

    /**
     * @inheritDoc
     */
    public function getAutoIncrementField($tableName, $schemaName = null)
    {
        $columns = $this->getIndexList($tableName)['PRIMARY']['COLUMNS_LIST'] ?? [];
        return count($columns) === 1 ? $columns[0] : false;
    }

    /**
     * @inheritDoc
     */
    public function getTablesChecksum($tableNames, $schemaName = null)
    {
        $result = [];
        foreach ((array) $tableNames as $name) {
            $result[$name] = $this->fetchOne(
                sprintf('select sum(ora_hash(json_object(* returning clob))) from %s', $this->table($name))
            );
        }
        return $result;
    }

    /**
     * @inheritDoc
     */
    public function decodeVarbinary($value)
    {
        return $value;
    }

    /**
     * @inheritDoc
     */
    public function loadDdlCache($tableCacheKey, $ddlType)
    {
        return $this->ddlCache->load((string) $tableCacheKey, (int) $ddlType);
    }

    /**
     * @inheritDoc
     */
    public function saveDdlCache($tableCacheKey, $ddlType, $data)
    {
        $this->ddlCache->save((string) $tableCacheKey, (int) $ddlType, $data);
        return $this;
    }

    /**
     * @inheritDoc
     */
    public function resetDdlCache($tableName = null, $schemaName = null)
    {
        if ($tableName === null) {
            $this->copies = [];
        } else {
            unset($this->copies[strtoupper($this->bareName($tableName))]);
        }
        $this->ddlCache->reset(
            $tableName === null ? null : $this->bareName($tableName),
            [self::DDL_DESCRIBE, self::DDL_CREATE, self::DDL_INDEX, self::DDL_FOREIGN_KEY]
        );
        return $this;
    }

    /**
     * @inheritDoc
     */
    public function allowDdlCache()
    {
        $this->ddlCache->allow(true);
        return $this;
    }

    /**
     * @inheritDoc
     */
    public function disallowDdlCache()
    {
        $this->ddlCache->allow(false);
        return $this;
    }

    /**
     * @inheritDoc
     */
    public function setCacheAdapter(FrontendInterface $cacheAdapter)
    {
        $this->ddlCache->setCache($cacheAdapter);
        return $this;
    }

    /**
     * Get the listener that writes down changes of the structure
     */
    public function getSchemaListener(): SchemaListener
    {
        return $this->schemaListener ??= ObjectManager::getInstance()->create(SchemaListener::class);
    }

    // Tables

    /**
     * @inheritDoc
     */
    public function newTable($tableName = null, $schemaName = null)
    {
        $table = new Table();
        if ($tableName !== null) {
            $table->setName($tableName);
        }
        if ($schemaName !== null) {
            $table->setSchema($schemaName);
        }
        return $table;
    }

    /**
     * @inheritDoc
     */
    public function createTable(Table $table)
    {
        $this->getSchemaListener()->createTable($table);
        $this->removeAside($table->getName());
        $this->create($this->tableSql->create($table));
        foreach ($table->getColumns() as $column) {
            $this->updateAutomatically($table->getName(), $column['COLUMN_NAME'], $column['DEFAULT'] ?? null);
        }
        $this->resetDdlCache($table->getName());
        return $this->query('select 1 from dual');
    }

    // Tables of db_schema.xml, for DB\Setup\DbSchemaWriter

    /**
     * Create a table
     *
     * @param array $elements Columns, indexes and keys as DB\Setup\ElementData describes them
     */
    public function createDeclaredTable(string $table, array $elements): void
    {
        $columns = array_values(array_filter($elements, static fn (array $element) => isset($element['DATA_TYPE'])));
        $this->create($this->tableSql->createFrom(
            $table,
            $columns,
            array_values(array_filter($elements, 'array_is_list')),
            array_filter($elements, static fn (array $element) => isset($element['FK_NAME'])),
            false
        ));
        foreach ($columns as $column) {
            $this->setUpdatedAutomatically($table, $column['COLUMN_NAME'], $column['ON_UPDATE'], false);
        }
        $this->resetDdlCache($table);
    }

    /**
     * Add a column
     */
    public function addDeclaredColumn(string $table, array $column): void
    {
        if (!$this->tableColumnExists($table, $column['COLUMN_NAME'])) {
            $this->appendColumn($table, $column['COLUMN_NAME'], $column);
            $this->setUpdatedAutomatically($table, $column['COLUMN_NAME'], $column['ON_UPDATE'], false);
            $this->resetDdlCache($table);
        }
    }

    /**
     * Change a column
     */
    public function modifyDeclaredColumn(string $table, array $column): void
    {
        $name = $column['COLUMN_NAME'];
        $isUpdated = $this->describeTable($table)[$name]['ON_UPDATE'];
        $this->redefineColumn($table, $name, $column);
        $this->setUpdatedAutomatically($table, $name, $column['ON_UPDATE'], $isUpdated);
        $this->resetDdlCache($table);
    }

    /**
     * Let the next id come after the ones in the table
     */
    public function resetIdentity(string $table): void
    {
        $this->resetDdlCache($table);
        $column = $this->identity($table);
        if ($column) {
            $last = $this->fetchOne(sprintf('select max(%s) from %s', Name::quote($column['COLUMN_NAME']), Name::quote($table)));
            $this->sequences->moveAfter($this->_connection, $column['SEQUENCE'], (int) $last);
        }
    }

    /**
     * Add or drop the trigger for ON UPDATE CURRENT_TIMESTAMP
     */
    private function setUpdatedAutomatically(string $table, string $column, bool $isWanted, bool $isPresent): void
    {
        if ($isWanted && !$isPresent) {
            $this->ddl($this->tableSql->updatedAutomatically($table, $column));
        } elseif ($isPresent && !$isWanted) {
            foreach ($this->fetchCol(
                'select trigger_name from user_triggers where table_name = :of_table',
                ['of_table' => strtoupper($table)]
            ) as $trigger) {
                if (Name::original($trigger) === strtoupper('TRG_ON_UPDATE_' . $column)) {
                    $this->ddl('drop trigger ' . Name::quote($trigger));
                }
            }
        }
    }

    /**
     * Create a table. If it cannot be created, its sequence must not stay behind.
     */
    private function create(array $statements): void
    {
        $sequences = [];
        foreach ($statements as $sql) {
            try {
                $this->ddlWithForeignKey($sql);
            } catch (\Exception $e) {
                array_map(fn (string $name) => $this->ddl('drop sequence if exists ' . $name), $sequences);
                throw $e;
            }
            if (preg_match('/^create sequence (\S+)/', $sql, $match)) {
                $sequences[] = $match[1];
            } elseif (preg_match('/^create (?:global temporary )?table /', $sql)) {
                $sequences = [];
            }
        }
    }

    /**
     * Run SQL with a foreign key. It can go to a unique key, which must be a constraint in Oracle and not only an index.
     */
    private function ddlWithForeignKey(string $sql): void
    {
        try {
            $this->ddl($sql);
            return;
        } catch (\Exception $e) {
            if ($this->exceptionMapper->code($e) !== ExceptionMapper::NO_REFERENCED_KEY
                || !preg_match_all('/ references "([^"]+)" \("([^"]+)"\)/', $sql, $matches, PREG_SET_ORDER)
            ) {
                throw $e;
            }
        }
        foreach ($matches as [, $table, $column]) {
            foreach ($this->getIndexList(strtolower($table)) as $index) {
                if ($index['INDEX_TYPE'] === AdapterInterface::INDEX_TYPE_UNIQUE
                    && $index['COLUMNS_LIST'] === [strtolower($column)]
                    && !$this->uniqueConstraint($index['RELATION_NAME'])
                ) {
                    $this->ddl(sprintf(
                        'alter table %s add constraint %s unique (%s) using index %s',
                        Name::quote($table),
                        Name::quote(Name::unique($index['KEY_NAME'])),
                        Name::quote($column),
                        Name::quote($index['RELATION_NAME'])
                    ));
                }
            }
        }
        $this->ddl($sql);
    }

    /**
     * Get the name of the unique constraint that uses an index
     */
    private function uniqueConstraint(string $index): ?string
    {
        return $this->fetchOne(
            "select constraint_name from user_constraints where constraint_type = 'U' and index_name = :of_index",
            ['of_index' => $index]
        ) ?: null;
    }

    /**
     * Create the trigger for ON UPDATE CURRENT_TIMESTAMP
     */
    private function updateAutomatically(string $table, string $column, mixed $default): void
    {
        if (in_array($default, [Table::TIMESTAMP_UPDATE, Table::TIMESTAMP_INIT_UPDATE], true)) {
            $this->ddl($this->tableSql->updatedAutomatically($table, $column));
        }
    }

    /**
     * @inheritDoc
     */
    public function createTemporaryTable(Table $table)
    {
        $this->makeTemporary($table->getName(), fn () => $this->create($this->tableSql->create($table, true)));
        $this->resetDdlCache($table->getName());
        return $this->query('select 1 from dual');
    }

    /**
     * @inheritDoc
     */
    public function createTemporaryTableLike($temporaryTableName, $originTableName, $ifNotExists = false)
    {
        if (!$ifNotExists || !$this->shareTemporary($temporaryTableName)) {
            $key = strtoupper($this->bareName($temporaryTableName));
            $copy = [$this->describeTable($originTableName), $this->getIndexList($originTableName)];
            if (isset($this->aside[$key]) && $this->aside[$key] == $copy) {
                unset($this->aside[$key]);
                $this->ownTemporary[$key] = $this->heldTemporary[$key] = true;
                $this->copies[$key] = $copy;
            } elseif ($this->makeTemporary(
                $temporaryTableName,
                fn () => $this->copyStructure($originTableName, $temporaryTableName, true)
            )) {
                $this->copies[$key] = $copy;
            }
        }
        return $this->query('select 1 from dual');
    }

    /**
     * Create a temporary table that a stopped process may have left
     *
     * In MySQL such a table is gone with its connection. In Oracle only the rows are, the empty table stays for everyone.
     *
     * @return bool False if another connection works with this table now. Then both use it, each sees only its own rows.
     */
    private function makeTemporary(string $name, callable $create): bool
    {
        $key = strtoupper($this->bareName($name));
        $this->removeAside($name);
        if (!isset($this->ownTemporary[$key])) {
            $this->dropTemporaryTable($name);
            if (!$this->temporaryTables->takeAlone($this->getConnection(), $key) && $this->shareTemporary($name)) {
                return false;
            }
            if ($this->isTemporary($name)) {
                $this->keepTransaction(fn () => $this->remove($name));
            }
        }
        $this->keepTransaction($create);
        $this->heldTemporary[$key] = $this->temporaryTables->share($this->getConnection(), $key) ?: null;
        $this->ownTemporary[$key] = true;
        return true;
    }

    /**
     * Really drop a table that was kept for the next time, its name is needed for another one
     */
    private function removeAside(string $name): void
    {
        $key = strtoupper($this->bareName($name));
        if (isset($this->aside[$key])) {
            unset($this->aside[$key]);
            $this->dropTemporaryTable($name);
        }
    }

    /**
     * Use a temporary table that is there already, false if there is none
     */
    private function shareTemporary(string $name): bool
    {
        $key = strtoupper($this->bareName($name));
        if (isset($this->heldTemporary[$key])) {
            return true;
        }
        if (!$this->isTableExists($name)) {
            return false;
        }
        if (!$this->isTemporary($name)) {
            return true;
        }
        $isHeld = $this->temporaryTables->share($this->getConnection(), $key);
        if (!$this->isTemporary($name)) {
            return false;
        }
        $this->heldTemporary[$key] = $isHeld ?: null;
        return true;
    }

    private function isTemporary(string $name): bool
    {
        return (bool) $this->fetchOne(
            "select count(*) from user_tables where table_name = :of_table and temporary = 'Y'",
            ['of_table' => strtoupper($this->bareName($name))]
        );
    }

    /**
     * @inheritDoc
     */
    public function createTableLike($newTableName, $originTableName)
    {
        $this->copyStructure($originTableName, $newTableName, false);
        return $this->query('select 1 from dual');
    }

    /**
     * Create an empty table with the same columns and indexes. As in MySQL, foreign keys are not copied.
     */
    private function copyStructure(string $from, string $to, bool $isTemporary): void
    {
        $this->removeAside($to);
        $columns = array_map(static function (array $column): array {
            if ($column['DEFAULT'] === 'CURRENT_TIMESTAMP') {
                $column['DEFAULT'] = new \Zend_Db_Expr('CURRENT_TIMESTAMP');
            }
            return $column;
        }, array_values($this->describeTable($from)));
        $indexes = [];
        foreach ($this->getIndexList($from) as $index) {
            if ($index['INDEX_TYPE'] !== AdapterInterface::INDEX_TYPE_PRIMARY) {
                $indexes[] = [$index['KEY_NAME'], $index['COLUMNS_LIST'], $index['INDEX_TYPE']];
            }
        }
        $this->create($this->tableSql->createFrom($this->bareName($to), $columns, $indexes, [], $isTemporary));
        $updated = $this->fetchCol(
            "select trigger_name from user_triggers where table_name = :of_table and trigger_name like 'TRG_ON_UPDATE_%'",
            ['of_table' => strtoupper($this->bareName($from))]
        );
        foreach ($updated as $trigger) {
            $column = strtolower(substr(Name::original($trigger), strlen('TRG_ON_UPDATE_')));
            $this->ddl($this->tableSql->updatedAutomatically($this->bareName($to), $column));
        }
        $this->resetDdlCache($to);
    }

    /**
     * @inheritDoc
     */
    public function createTableByDdl($tableName, $newTableName)
    {
        $table = $this->newTable($newTableName)->setComment(ucwords(str_replace('_', ' ', (string) $newTableName)));
        foreach ($this->describeTable($tableName) as $column) {
            $type = match ($column['DATA_TYPE']) {
                'int', 'mediumint' => Table::TYPE_INTEGER,
                'tinyint' => Table::TYPE_SMALLINT,
                'double', 'real' => Table::TYPE_FLOAT,
                'varchar', 'char', 'text', 'mediumtext', 'longtext', 'json' => Table::TYPE_TEXT,
                'binary' => Table::TYPE_VARBINARY,
                'mediumblob', 'longblob', 'tinyblob' => Table::TYPE_BLOB,
                default => $column['DATA_TYPE'],
            };
            $length = match ($column['DATA_TYPE']) {
                'text' => 65536, 'mediumtext' => 16777216, 'longtext', 'json' => 4294967295, default => $column['LENGTH'],
            };
            $table->addColumn($column['COLUMN_NAME'], $type, $length, [
                'nullable' => $column['NULLABLE'],
                'default' => $column['DEFAULT'] === 'CURRENT_TIMESTAMP' ? Table::TIMESTAMP_INIT : $column['DEFAULT'],
                'precision' => $column['PRECISION'],
                'scale' => $column['SCALE'],
                'unsigned' => $column['UNSIGNED'],
                'identity' => $column['IDENTITY'],
                'primary' => $column['PRIMARY'],
                'primary_position' => $column['PRIMARY_POSITION'],
            ], $column['COLUMN_NAME']);
        }
        foreach ($this->getIndexList($tableName) as $index) {
            if ($index['INDEX_TYPE'] !== AdapterInterface::INDEX_TYPE_PRIMARY) {
                $table->addIndex($index['KEY_NAME'], $index['COLUMNS_LIST'], ['type' => $index['INDEX_TYPE']]);
            }
        }
        return $table;
    }

    /**
     * @inheritDoc
     */
    public function dropTemporaryTable($tableName, $schemaName = null)
    {
        // Core also calls this with names of permanent tables, which must stay.
        $key = strtoupper($this->bareName($tableName));
        if (isset($this->aside[$key]) || (!isset($this->heldTemporary[$key]) && !$this->isTemporary($tableName))) {
            return true;
        }
        if ($this->transactionLevel === 0 && isset($this->copies[$key], $this->heldTemporary[$key])) {
            $this->timesDropped[$key] = ($this->timesDropped[$key] ?? 0) + 1;
            if ($this->timesDropped[$key] > 1) {
                // Indexers make the same table for each part of the products. In Oracle that takes longer than their work.
                $this->truncateTable($tableName);
                $copy = $this->copies[$key];
                $this->forgetTemporary($tableName);
                $this->aside[$key] = $copy;
                return true;
            }
        }
        $isAlone = $this->temporaryTables->takeAlone($this->getConnection(), $this->bareName($tableName));
        try {
            if (!$isAlone) {
                $this->query('delete from ' . $this->table($tableName));
            } elseif ($this->transactionLevel > 0 && isset($this->ownTemporary[strtoupper($this->bareName($tableName))])) {
                // Oracle does not drop a table that the open transaction uses, but gives it another name
                $dropped = Name::unique('DROPPED');
                $this->keepTransaction(fn () => $this->ddl(
                    'alter table ' . $this->table($tableName) . ' rename to ' . Name::quote($dropped)
                ));
                $this->dropped[] = $dropped;
                $this->resetDdlCache($tableName);
            } else {
                $this->keepTransaction(fn () => $this->remove($tableName));
            }
        } catch (\Exception $e) {
            if (!in_array($this->exceptionMapper->code($e), ExceptionMapper::USED_BY_OTHERS, true)) {
                throw $e;
            }
            // Another connection has rows in it, only our own are removed
            $this->query('delete from ' . $this->table($tableName));
        } finally {
            $this->temporaryTables->release($this->getConnection(), $this->bareName($tableName));
        }
        $this->forgetTemporary($tableName);
        return true;
    }

    /**
     * @inheritDoc
     */
    public function dropTable($tableName, $schemaName = null)
    {
        if ($this->transactionLevel > 0 && $this->isTemporary($tableName)) {
            // The open transaction can have rows in it
            $this->dropTemporaryTable($tableName);
        } else {
            $this->remove($tableName);
        }
        $this->getSchemaListener()->dropTable($tableName);
        return true;
    }

    private function forgetTemporary(string $name): void
    {
        $key = strtoupper($this->bareName($name));
        unset($this->ownTemporary[$key], $this->heldTemporary[$key], $this->copies[$key], $this->aside[$key]);
    }

    /**
     * Drop a table with its sequence
     */
    private function remove(string $tableName): void
    {
        $this->forgetTemporary($tableName);
        $this->resetDdlCache($tableName);
        $sequence = $this->identity($this->bareName($tableName))['SEQUENCE'] ?? null;
        $drop = 'drop table if exists ' . $this->table($tableName) . ' cascade constraints purge';
        try {
            $this->ddl($drop);
        } catch (\Exception $e) {
            if ($this->exceptionMapper->code($e) !== ExceptionMapper::TEMPORARY_TABLE_IN_USE || $this->transactionLevel > 0) {
                throw $e;
            }
            // Oracle drops a temporary table only when this connection has no rows in it.
            $this->ddl('truncate table ' . $this->table($tableName));
            $this->ddl($drop);
        }
        if ($sequence !== null) {
            $this->ddl('drop sequence if exists ' . Name::quote($sequence));
        }
        $this->resetDdlCache($tableName);
    }

    /**
     * @inheritDoc
     */
    public function truncateTable($tableName, $schemaName = null)
    {
        $key = strtoupper($this->bareName($tableName));
        if ($this->transactionLevel > 0 && (isset($this->heldTemporary[$key]) || $this->isTemporary($tableName))) {
            // Changes of tables have a transaction of their own. Oracle refuses this one when the open transaction has
            // rows in the table, but only after it has emptied a part of the table and its indexes.
            $this->_connection->exec('delete from ' . $this->table($tableName));
        } else {
            $this->ddl('truncate table ' . $this->table($tableName));
        }
        $sequence = $this->identity($this->bareName($tableName))['SEQUENCE'] ?? null;
        if ($sequence !== null) {
            $this->sequences->restart($this->_connection, $sequence);
        }
        return $this;
    }

    /**
     * @inheritDoc
     */
    public function renameTable($oldTableName, $newTableName, $schemaName = null)
    {
        return $this->renameTablesBatch([['oldName' => $oldTableName, 'newName' => $newTableName]]);
    }

    /**
     * @inheritDoc
     */
    public function renameTablesBatch(array $tablePairs)
    {
        if (!$tablePairs) {
            throw new \Zend_Db_Exception('Please provide tables for rename');
        }
        foreach ($tablePairs as $pair) {
            $this->removeAside($pair['newName']);
            $this->forgetTemporary($pair['oldName']);
            $this->ddl(sprintf('alter table %s rename to %s', $this->table($pair['oldName']), $this->table($pair['newName'])));
            $this->resetDdlCache($pair['oldName']);
            $this->resetDdlCache($pair['newName']);
        }
        return true;
    }

    /**
     * @inheritDoc
     */
    public function getCreateTable($tableName, $schemaName = null)
    {
        return '';
    }

    // Columns

    /**
     * @inheritDoc
     */
    public function addColumn($tableName, $columnName, $definition, $schemaName = null)
    {
        $this->getSchemaListener()->addColumn($tableName, $columnName, $definition);
        if ($this->tableColumnExists($tableName, $columnName)) {
            return true;
        }
        if (is_array($definition) && empty(array_change_key_case($definition, CASE_UPPER)['COMMENT'])) {
            throw new \Zend_Db_Exception('Impossible to create a column without comment.');
        }
        $this->appendColumn($tableName, $columnName, $definition);
        return true;
    }

    /**
     * Add a column that is not there yet
     */
    private function appendColumn(string $tableName, string $columnName, array|string $definition): void
    {
        $primary = '';
        $sql = $definition;
        if (is_array($definition)) {
            $definition = array_change_key_case($definition, CASE_UPPER);
            $column = $this->types->fromDdl($definition);
            $sequence = null;
            if ($column['IDENTITY']) {
                $sequence = Name::unique('SEQ_' . $this->bareName($tableName));
                $this->ddl('create sequence ' . Name::quote($sequence));
            }
            $sql = $this->tableSql->column($column, $sequence);
            $primary = $column['PRIMARY'] ? ', ' . $this->tableSql->primaryKey([$columnName]) : '';
        }
        $this->ddl(sprintf('alter table %s add (%s %s%s)', $this->table($tableName), Name::quote($columnName), $sql, $primary));
        $this->updateAutomatically(
            $this->bareName($tableName),
            $columnName,
            is_array($definition) ? $definition['DEFAULT'] ?? null : null
        );
        $this->resetDdlCache($tableName);
    }

    /**
     * @inheritDoc
     */
    public function dropColumn($tableName, $columnName, $schemaName = null)
    {
        if (!$this->tableColumnExists($tableName, $columnName)) {
            return true;
        }
        $this->getSchemaListener()->dropColumn($tableName, $columnName);
        foreach ($this->getForeignKeys($tableName) as $key) {
            if ($key['COLUMN_NAME'] === $columnName) {
                $this->dropForeignKey($tableName, $key['FK_NAME']);
            }
        }
        $indexes = $this->getIndexList($tableName);
        uasort($indexes, static fn (array $first, array $second) => ($first['RELATION_NAME'] !== null)
            <=> ($second['RELATION_NAME'] !== null));
        $present = [];
        foreach ($indexes as $index) {
            if (!in_array($columnName, $index['COLUMNS_LIST'], true)) {
                $present[] = $index['COLUMNS_LIST'];
            } elseif ($index['INDEX_TYPE'] !== AdapterInterface::INDEX_TYPE_PRIMARY) {
                $this->dropRelation($tableName, $index);
            }
        }
        $sequence = $this->describeTable($tableName)[$columnName]['SEQUENCE'];
        $this->changeColumnSql(
            $tableName,
            $columnName,
            sprintf('alter table %s drop column %s cascade constraints', $this->table($tableName), Name::quote($columnName))
        );
        if ($sequence !== null) {
            $this->ddl('drop sequence ' . Name::quote($sequence));
        }
        $this->resetDdlCache($tableName);
        // MySQL keeps the index on the other columns.
        foreach ($indexes as $index) {
            $left = array_values(array_diff($index['COLUMNS_LIST'], [$columnName]));
            if ($left && $left !== $index['COLUMNS_LIST'] && !in_array($left, $present, true)
                && $index['INDEX_TYPE'] !== AdapterInterface::INDEX_TYPE_PRIMARY
            ) {
                $this->createIndex($tableName, $index['KEY_NAME'], $left, $index['INDEX_TYPE']);
            }
        }
        $this->resetDdlCache($tableName);
        return true;
    }

    /**
     * @inheritDoc
     */
    public function changeColumn(
        $tableName,
        $oldColumnName,
        $newColumnName,
        $definition,
        $flushData = false,
        $schemaName = null
    ) {
        $this->getSchemaListener()->changeColumn($tableName, $oldColumnName, $newColumnName, $definition);
        $this->requireColumn($tableName, $oldColumnName);
        if ($oldColumnName !== $newColumnName) {
            $affected = array_filter(
                $this->getIndexList($tableName),
                static fn (array $index) => in_array($oldColumnName, $index['COLUMNS_LIST'], true)
            );
            $this->changeColumnSql($tableName, $oldColumnName, sprintf(
                'alter table %s rename column %s to %s',
                $this->table($tableName),
                Name::quote($oldColumnName),
                Name::quote($newColumnName)
            ));
            $this->resetDdlCache($tableName);
            foreach ($affected as $index) {
                if ($index['RELATION_NAME'] === null) {
                    $this->ddl(sprintf(
                        "alter table %s annotations (replace %s '%s:%s')",
                        $this->table($tableName),
                        Name::quote(TableSql::DECLARED . $index['KEY_NAME']),
                        $index['INDEX_TYPE'],
                        implode(',', str_replace($oldColumnName, $newColumnName, $index['COLUMNS_LIST']))
                    ));
                } elseif ($index['INDEX_TYPE'] !== AdapterInterface::INDEX_TYPE_PRIMARY) {
                    $this->ddl(sprintf(
                        "alter index %s annotations (replace %s '%s')",
                        Name::quote($index['RELATION_NAME']),
                        ColumnType::ANNOTATION,
                        implode(',', str_replace($oldColumnName, $newColumnName, $index['COLUMNS_LIST']))
                    ));
                }
            }
        }
        return $this->redefineColumn($tableName, $newColumnName, $definition);
    }

    /**
     * @inheritDoc
     */
    public function modifyColumn($tableName, $columnName, $definition, $flushData = false, $schemaName = null)
    {
        $this->getSchemaListener()->modifyColumn($tableName, $columnName, $definition);
        $this->requireColumn($tableName, $columnName);
        return $this->redefineColumn($tableName, $columnName, $definition);
    }

    /**
     * @inheritDoc
     */
    public function modifyColumnByDdl($tableName, $columnName, $definition, $flushData = false, $schemaName = null)
    {
        return $this->modifyColumn($tableName, $columnName, $definition, $flushData, $schemaName);
    }

    /**
     * Stop if there is no such column
     */
    private function requireColumn(string $table, string $column): void
    {
        if (!$this->tableColumnExists($table, $column)) {
            throw new \Zend_Db_Exception(sprintf('Column "%s" does not exist in table "%s".', $column, $table));
        }
    }

    /**
     * Change a column that can have a copy for triggers. The copy is made again if the column is still there.
     */
    private function changeColumnSql(string $table, string $column, string $sql): void
    {
        try {
            $this->ddl($sql);
        } catch (\Exception $e) {
            if (!in_array($this->exceptionMapper->code($e), ExceptionMapper::COLUMN_HAS_COPY, true)) {
                throw $e;
            }
            $this->ddl(sprintf(
                'alter table %s drop column %s',
                $this->table($table),
                Name::quote($this->tableSql->copyName($column))
            ));
            $this->ddl($sql);
            $this->resetDdlCache($table);
            if ($this->tableColumnExists($table, $column)) {
                $this->ddl($this->tableSql->addCopy($this->bareName($table), $column));
            }
        }
    }

    /**
     * Give a column its new type, default and annotation
     */
    private function redefineColumn(string $table, string $name, array|string $definition): bool
    {
        $current = $this->describeTable($table)[$name];
        $isNewIdentity = false;
        $sql = $definition;
        if (is_array($definition)) {
            $column = $this->types->fromDdl($definition);
            $sequence = $column['IDENTITY'] ? $current['SEQUENCE'] : null;
            if ($column['IDENTITY'] && $sequence === null) {
                $sequence = Name::unique('SEQ_' . $this->bareName($table));
                $this->ddl('create sequence ' . Name::quote($sequence));
                $isNewIdentity = true;
            }
            $sql = $this->tableSql->column($column, $sequence);
            $sql = str_replace(' annotations (', ' annotations (add or replace ', $sql);
            if (in_array($current['DATA_TYPE'], ['varchar', 'char', 'text'], true)) {
                // Oracle does not take the same collation again.
                $sql = str_replace(' collate binary_ci', '', $sql);
            }
            if (!str_contains($sql, ' default ')) {
                $sql = preg_replace('/( not null)?( annotations )/', ' default null$1$2', $sql, 1);
            }
            // Oracle does not take NOT NULL for a column that is NOT NULL already, and the other way round.
            if (!$column['NULLABLE'] && !$current['NULLABLE']) {
                $sql = str_replace(' not null annotations ', ' annotations ', $sql);
            } elseif ($column['NULLABLE'] && !$current['NULLABLE']) {
                $sql = str_replace(' annotations ', ' null annotations ', $sql);
            }
        }
        $sql = sprintf('alter table %s modify (%s %s)', $this->table($table), Name::quote($name), $sql);
        try {
            $this->changeColumnSql($table, $name, $sql);
        } catch (\Exception $e) {
            if ($this->exceptionMapper->code($e) !== ExceptionMapper::COLUMN_IN_EXPRESSION) {
                throw $e;
            }
            $indexes = array_filter(
                $this->getIndexList($table),
                static fn (array $index) => $index['INDEX_TYPE'] !== AdapterInterface::INDEX_TYPE_PRIMARY
                    && in_array($name, $index['COLUMNS_LIST'], true)
            );
            array_walk($indexes, fn (array $index) => $this->dropRelation($table, $index));
            $this->changeColumnSql($table, $name, $sql);
            $this->resetDdlCache($table);
            array_walk(
                $indexes,
                fn (array $index) => $this->createIndex($table, $index['KEY_NAME'], $index['COLUMNS_LIST'], $index['INDEX_TYPE'])
            );
        }
        $this->resetDdlCache($table);
        if ($isNewIdentity) {
            $this->resetIdentity($this->bareName($table));
        }
        return true;
    }

    // Indexes and foreign keys

    /**
     * @inheritDoc
     */
    public function addIndex(
        $tableName,
        $indexName,
        $fields,
        $indexType = AdapterInterface::INDEX_TYPE_INDEX,
        $schemaName = null
    ) {
        $this->getSchemaListener()->addIndex($tableName, $indexName, $fields, $indexType);
        $fields = (array) $fields;
        foreach ($fields as $field) {
            if (!$this->tableColumnExists($tableName, $field)) {
                throw new \Zend_Db_Exception(sprintf(
                    'There is no field "%s" that you are trying to create an index on "%s"',
                    $field,
                    $tableName
                ));
            }
        }
        $type = strtolower((string) $indexType);
        $index = $this->getIndexList($tableName)[$type === 'primary' ? 'PRIMARY' : strtoupper((string) $indexName)] ?? null;
        if ($index) {
            $this->dropRelation($tableName, $index);
        }
        $this->withoutOwnRows($tableName, fn () => $this->createIndex($tableName, $indexName, array_values($fields), $type));
        $this->resetDdlCache($tableName);
        return $this;
    }

    /**
     * Change a table. Oracle does not change a temporary one that has rows, so they wait in another table meanwhile.
     */
    private function withoutOwnRows(string $table, callable $change): void
    {
        try {
            $change();
            return;
        } catch (\Exception $e) {
            if ($this->transactionLevel > 0 || !$this->isTemporary($table)
                || !in_array($this->exceptionMapper->code($e), ExceptionMapper::USED_BY_OTHERS, true)
            ) {
                throw $e;
            }
        }
        [$from, $aside] = [$this->table($table), Name::quote(Name::unique('ASIDE'))];
        $this->_connection->exec("create global temporary table $aside on commit preserve rows as select * from $from where 1 = 0");
        try {
            $this->_connection->exec("insert into $aside select * from $from");
            $this->_connection->exec("truncate table $from");
            try {
                $change();
            } finally {
                $this->_connection->exec("insert into $from select * from $aside");
            }
        } finally {
            $this->_connection->exec("truncate table $aside");
            $this->_connection->exec("drop table $aside purge");
        }
    }

    /**
     * Create an index
     */
    private function createIndex(string $table, ?string $name, array $columns, string $type): void
    {
        if ($type === AdapterInterface::INDEX_TYPE_PRIMARY) {
            $this->ddl(sprintf('alter table %s add %s', $this->table($table), $this->tableSql->primaryKey($columns)));
            return;
        }
        $this->resetDdlCache($table);
        $present = array_filter($this->getIndexList($table), static fn (array $index) => $index['RELATION_NAME'] !== null);
        $twins = [];
        if ($type === AdapterInterface::INDEX_TYPE_UNIQUE) {
            // Oracle has one index on the same columns, so the unique one takes the place of the plain one.
            $twins = array_filter($present, static fn (array $index) => $index['COLUMNS_LIST'] === $columns
                && $index['INDEX_TYPE'] === AdapterInterface::INDEX_TYPE_INDEX);
            array_walk($twins, fn (array $index) => $this->dropPhysicalIndex($table, $index));
            $present = array_diff_key($present, $twins);
        }
        $nullable = array_column($this->describeTable($table), 'NULLABLE', 'COLUMN_NAME');
        array_map($this->ddl(...), $this->tableSql->index(
            $this->bareName($table),
            $name,
            $columns,
            $type,
            $nullable,
            array_column($present, 'COLUMNS_LIST')
        ));
        $this->resetDdlCache($table);
        array_walk($twins, fn (array $index) => $this->createIndex($table, $index['KEY_NAME'], $columns, $index['INDEX_TYPE']));
    }

    /**
     * @inheritDoc
     */
    public function dropIndex($tableName, $keyName, $schemaName = null)
    {
        $this->getSchemaListener()->dropIndex($tableName, $keyName, 'index');
        $index = $this->getIndexList($tableName)[strtoupper((string) $keyName)] ?? null;
        if ($index) {
            $this->dropRelation($tableName, $index);
            $this->resetDdlCache($tableName);
        }
        return $this;
    }

    /**
     * Drop an index. If another one on the same columns was only written down because of it, that one is created now.
     */
    private function dropRelation(string $table, array $index): void
    {
        if ($index['RELATION_NAME'] === null) {
            $this->ddl($this->tableSql->forgetIndex($this->bareName($table), $index['KEY_NAME']));
            return;
        }
        $this->dropPhysicalIndex($table, $index);
        $this->resetDdlCache($table);
        foreach ($this->getIndexList($table) as $twin) {
            if ($twin['RELATION_NAME'] === null && $twin['COLUMNS_LIST'] === $index['COLUMNS_LIST']
                && $twin['INDEX_TYPE'] !== AdapterInterface::INDEX_TYPE_FULLTEXT
            ) {
                $this->ddl($this->tableSql->forgetIndex($this->bareName($table), $twin['KEY_NAME']));
                $this->createIndex($table, $twin['KEY_NAME'], $twin['COLUMNS_LIST'], $twin['INDEX_TYPE']);
            }
        }
    }

    /**
     * Drop an index, with the plain one that a unique key can have beside it
     */
    private function dropPhysicalIndex(string $table, array $index): void
    {
        if ($index['INDEX_TYPE'] === AdapterInterface::INDEX_TYPE_PRIMARY) {
            $this->ddl(sprintf('alter table %s drop primary key cascade drop index', $this->table($table)));
            return;
        }
        $names = $this->fetchCol(
            'select index_name from user_indexes where table_name = :of_table',
            ['of_table' => strtoupper($this->bareName($table))]
        );
        foreach ($names as $name) {
            if (strcasecmp(Name::original($name), Name::original($index['RELATION_NAME'])) !== 0) {
                continue;
            }
            try {
                $this->ddl('drop index ' . Name::quote($name));
            } catch (\Exception $e) {
                if ($this->exceptionMapper->code($e) !== ExceptionMapper::INDEX_OF_CONSTRAINT) {
                    throw $e;
                }
                $this->ddl(sprintf(
                    'alter table %s drop constraint %s cascade drop index',
                    $this->table($table),
                    Name::quote((string) $this->uniqueConstraint($name))
                ));
            }
        }
    }

    /**
     * @inheritDoc
     */
    public function getIndexName($tableName, $fields, $indexType = '')
    {
        $prefix = match (strtolower((string) $indexType)) {
            AdapterInterface::INDEX_TYPE_UNIQUE => 'unq_',
            AdapterInterface::INDEX_TYPE_FULLTEXT => 'fti_',
            default => 'idx_',
        };
        return strtoupper(
            ExpressionConverter::shortenEntityName($tableName . '_' . implode('_', (array) $fields), $prefix)
        );
    }

    /**
     * @inheritDoc
     */
    public function addForeignKey(
        $fkName,
        $tableName,
        $columnName,
        $refTableName,
        $refColumnName,
        $onDelete = AdapterInterface::FK_ACTION_CASCADE,
        $purge = false,
        $schemaName = null,
        $refSchemaName = null
    ) {
        $this->dropForeignKey($tableName, $fkName);
        if ($purge) {
            $this->purgeOrphanRecords($tableName, $columnName, $refTableName, $refColumnName, $onDelete);
        }
        $this->ddlWithForeignKey(sprintf(
            'alter table %s add %s',
            $this->table($tableName),
            $this->tableSql->foreignKey($fkName, $columnName, $this->bareName($refTableName), $refColumnName, (string) $onDelete)
        ));
        $this->resetDdlCache($tableName);
        return $this->query('select 1 from dual');
    }

    /**
     * @inheritDoc
     */
    public function dropForeignKey($tableName, $fkName, $schemaName = null)
    {
        $name = strtoupper((string) preg_replace('/^FK_/i', '', (string) $fkName));
        $key = $this->getForeignKeys($tableName)[$name] ?? null;
        if ($key) {
            $this->ddl(sprintf('alter table %s drop constraint %s', $this->table($tableName), Name::quote($key['RELATION_NAME'])));
            $this->resetDdlCache($tableName);
            $this->getSchemaListener()->dropForeignKey($tableName, $fkName);
        }
        return $this;
    }

    /**
     * @inheritDoc
     */
    public function getForeignKeyName($priTableName, $priColumnName, $refTableName, $refColumnName)
    {
        return strtoupper(ExpressionConverter::shortenEntityName(
            sprintf('%s_%s_%s_%s', $priTableName, $priColumnName, $refTableName, $refColumnName),
            'fk_'
        ));
    }

    /**
     * @inheritDoc
     */
    public function disableTableKeys($tableName, $schemaName = null)
    {
        return $this;
    }

    /**
     * @inheritDoc
     */
    public function enableTableKeys($tableName, $schemaName = null)
    {
        return $this;
    }

    // Triggers

    /**
     * @inheritDoc
     */
    public function getTriggerName($tableName, $time, $event)
    {
        return ExpressionConverter::shortenEntityName('trg_' . $tableName . '_' . $time . '_' . $event, 'trg_');
    }

    /**
     * @inheritDoc
     */
    public function createTrigger(Trigger $trigger)
    {
        if (!$trigger->getStatements()) {
            throw new \Zend_Db_Exception('Trigger ' . $trigger->getName() . ' has not statements available');
        }
        $original = $body = implode(PHP_EOL, $trigger->getStatements());
        $body = preg_replace('/\bINSERT\s+IGNORE\b/i', 'INSERT', $body);
        $body = preg_replace('/\bSET\s+NEW\./i', 'NEW.', $body);
        $body = preg_replace('/(?<![\w:"])(NEW|OLD)\./', ':$1.', $body);
        $body = preg_replace(
            '/([\w:."]+)\s*<=>\s*([\w:."]+)/',
            '(($1 IS NULL AND $2 IS NULL) OR ($1 IS NOT NULL AND $2 IS NOT NULL AND $1 = $2))',
            $body
        );
        $body = $this->withCopies($this->bareName($trigger->getTable()), $body);
        $this->ddl(sprintf(
            "create or replace trigger %s %s %s on %s for each row\nbegin " . MysqlStatements::ORIGINAL . "\n%s\nend;",
            Name::quote($trigger->getName()),
            $trigger->getTime(),
            $trigger->getEvent(),
            $this->table($trigger->getTable()),
            $body
        ), $original);
        $errors = $this->fetchCol(
            'select text from user_errors where name = :of_trigger order by sequence',
            ['of_trigger' => strtoupper($trigger->getName())]
        );
        if ($errors) {
            // Oracle keeps a trigger with mistakes, and then every change of the table fails.
            $this->dropTrigger($trigger->getName());
            throw new \Zend_Db_Exception(sprintf("Trigger %s: %s\n%s", $trigger->getName(), implode(' ', $errors), $body));
        }
        return $this->query('select 1 from dual');
    }

    /**
     * Let the trigger read the copies of text columns, see TableSql::addCopy()
     */
    private function withCopies(string $table, string $body): string
    {
        $texts = array_filter(
            $this->describeTable($table),
            static fn (array $column) => in_array($column['DATA_TYPE'], ['varchar', 'char', 'text'], true)
        );
        $used = [];
        $body = (string) preg_replace_callback(
            '/(:(?:NEW|OLD)\.)"?(\w+)"?/i',
            function (array $match) use ($texts, &$used): string {
                $column = strtolower($match[2]);
                if (!isset($texts[$column])) {
                    return $match[0];
                }
                $used[$column] = true;
                return $match[1] . Name::quote($this->tableSql->copyName($column));
            },
            $body
        );
        $present = $this->fetchCol(
            "select lower(column_name) from user_tab_cols where table_name = :of_table and virtual_column = 'YES'",
            ['of_table' => strtoupper($table)]
        );
        foreach (array_keys($used) as $column) {
            if (!in_array($this->tableSql->copyName($column), $present, true)) {
                $this->ddl($this->tableSql->addCopy($table, $column));
            }
        }
        return $body;
    }

    /**
     * @inheritDoc
     */
    public function dropTrigger($triggerName, $schemaName = null)
    {
        if (empty($triggerName)) {
            throw new \InvalidArgumentException('Trigger name is not defined');
        }
        $this->ddl('drop trigger if exists ' . Name::quote($triggerName));
        return true;
    }

    // Writing

    /**
     * @inheritDoc
     */
    public function insert($table, array $bind)
    {
        $table = $this->bareName($table);
        $this->keepWritten($table, [$bind]);
        $describe = $this->describeTable($table);
        $row = $this->bindCoercer->coerce($describe, $bind);
        $identity = $this->identity($table);
        $id = $identity ? $row[$identity['COLUMN_NAME']] ?? null : null;
        if ($identity && $id === null) {
            unset($row[$identity['COLUMN_NAME']]);
        }
        if (!$row) {
            // MySQL takes a row without values.
            $row = [array_key_first($describe) => new \Zend_Db_Expr('DEFAULT')];
        }
        [$names, $values, $parameters] = $this->assignments($describe, $row);
        $count = $this->write(
            sprintf('INSERT INTO %s (%s) VALUES (%s)', Name::quote($table), implode(', ', $names), implode(', ', $values)),
            $parameters
        );
        $this->wrote($table, $identity, $id === null ? [] : [$id]);
        return $count;
    }

    /**
     * @inheritDoc
     */
    public function update($table, array $bind, $where = '')
    {
        $table = $this->bareName($table);
        $describe = $this->describeTable($table);
        [$names, $values, $parameters] = $this->assignments($describe, $this->bindCoercer->coerce($describe, $bind));
        $set = array_map(static fn (string $name, string $value) => "$name = $value", $names, $values);
        $where = $this->_whereExpr($where);
        return $this->write(
            sprintf('UPDATE %s SET %s%s', Name::quote($table), implode(', ', $set), $where ? " WHERE $where" : ''),
            $parameters
        );
    }

    /**
     * Get the names, the SQL of the values and the parameters. Long values go last, Oracle takes them only there.
     */
    private function assignments(array $describe, array $row): array
    {
        uasort($row, static fn ($a, $b) => (is_string($a) && strlen($a) > 4000) <=> (is_string($b) && strlen($b) > 4000));
        $names = $values = $parameters = [];
        foreach ($row as $name => $value) {
            $names[] = Name::quote((string) $name);
            $column = $describe[$name] ?? null;
            [$values[], $sent] = $this->rowsSql->parameter($column, $this->rowsSql->toText($column, $value));
            array_push($parameters, ...$sent);
        }
        return [$names, $values, $parameters];
    }

    /**
     * Start to remember the rows that are written, or stop and get them. The generator of test data repeats them.
     *
     * @return array<int, array{array[], string}> Rows and the table
     */
    public function rememberWritten(bool $isWanted): array
    {
        $written = $this->written ?? [];
        $this->written = $isWanted ? [] : null;
        return $written;
    }

    /**
     * Remember rows, with an empty id if they have none
     */
    private function keepWritten(string $table, array $rows): void
    {
        if ($this->written === null) {
            return;
        }
        $id = $this->identity($table)['COLUMN_NAME'] ?? null;
        $this->written[] = [
            array_values(array_map(static fn (array $row) => $row && $id !== null ? $row + [$id => null] : $row, $rows)),
            $table,
        ];
    }

    /**
     * Run a statement that was built here, which keeps the ids right by itself
     */
    private function write(string $sql, array $bind): int
    {
        $this->isOwnWrite = true;
        return $this->query($sql, $bind)->rowCount();
    }

    /**
     * Remember the new ids
     *
     * @param array $ids The ids that were written by hand
     */
    private function wrote(string $table, ?array $identity, array $ids): void
    {
        $this->lastTable = $table;
        $ids = array_filter($ids, 'is_numeric');
        $this->lastId = $ids ? (string) reset($ids) : null;
        if ($identity && $ids) {
            $this->sequences->moveAfter($this->_connection, $identity['SEQUENCE'], (int) max($ids));
        }
    }

    /**
     * @inheritDoc
     */
    public function insertMultiple($table, array $data)
    {
        $row = reset($data);
        if (!is_array($row)) {
            return $this->insert($table, $data);
        }
        if (count($data) === 1) {
            return $this->insert($table, $row);
        }
        $table = $this->bareName($table);
        $this->keepWritten($table, $data);
        $describe = $this->describeTable($table);
        $rows = $this->equalRows($describe, $data);
        [$rows, $given, $first] = $this->withIds($table, $rows);
        $columns = array_keys($rows[0]);
        [$source, $bind] = $this->rowsSql->source($describe, $columns, $rows);
        $names = $this->tableSql->names($columns);
        $count = $this->write(sprintf('INSERT INTO %s (%s) SELECT %2$s FROM (%s)', Name::quote($table), $names, $source), $bind);
        $this->wrote($table, $this->identity($table), $given);
        $this->lastId = $first ?? $this->lastId;
        return $count;
    }

    /**
     * Give an id to every row that has none. MySQL tells the first new id, so all of them are taken before.
     *
     * @return array{array, array, string|null} Rows, the ids that were given by hand, the first new id
     */
    private function withIds(string $table, array $rows): array
    {
        $identity = $this->identity($table);
        if (!$identity) {
            return [$rows, [], null];
        }
        $name = $identity['COLUMN_NAME'];
        $given = array_filter(array_column($rows, $name), static fn ($id) => $id !== null);
        $missing = count($rows) - count($given);
        if (!$missing) {
            return [$rows, $given, null];
        }
        $this->_connect();
        $ids = $this->sequences->take($this->_connection, $identity['SEQUENCE'], $missing);
        $first = $ids[0];
        foreach ($rows as $key => $row) {
            if (($row[$name] ?? null) === null) {
                $rows[$key] = [$name => array_shift($ids)] + $row;
            }
        }
        return [$rows, $given, $first];
    }

    /**
     * Put the values of all rows in the order of the first one and turn them into what the columns accept
     */
    private function equalRows(array $describe, array $data): array
    {
        $columns = array_fill_keys(array_keys(reset($data)), null);
        $rows = [];
        foreach ($data as $row) {
            if (array_diff_key($columns, $row) || array_diff_key($row, $columns)) {
                throw new \Zend_Db_Exception('Invalid data for insert');
            }
            $rows[] = $this->bindCoercer->coerce($describe, array_replace($columns, $row));
        }
        return count($rows) > 1 ? $this->withoutNull($describe, $rows) : $rows;
    }

    /**
     * MySQL refuses NULL for a NOT NULL column in one row, but writes 0 or an empty text when there are several rows
     */
    private function withoutNull(array $describe, array $rows): array
    {
        $values = [];
        foreach (array_keys($rows[0]) as $name) {
            $column = $describe[$name] ?? null;
            if ($column === null || $column['NULLABLE'] || $column['IDENTITY']
                || in_array($column['DATA_TYPE'], ['timestamp', 'datetime', 'date'], true)
            ) {
                continue;
            }
            $isText = in_array($column['DATA_TYPE'], ['varchar', 'char', 'text', 'mediumtext', 'longtext', 'json'], true)
                || str_contains($column['DATA_TYPE'], 'blob') || str_contains($column['DATA_TYPE'], 'binary');
            $values[$name] = $isText ? '' : '0';
        }
        foreach ($rows as $key => $row) {
            foreach ($values as $name => $value) {
                $rows[$key][$name] = $row[$name] ?? $value;
            }
        }
        return $rows;
    }

    /**
     * @inheritDoc
     */
    public function insertArray($table, array $columns, array $data, $strategy = 0)
    {
        $rows = [];
        foreach ($data as $row) {
            // For one column the values can be given without an array around each.
            if (count((array) $row) !== count($columns)) {
                throw new \Zend_Db_Exception('Invalid data for insert');
            }
            $rows[] = array_combine($columns, (array) $row);
        }
        return match (true) {
            !$rows => 0,
            $strategy === self::INSERT_ON_DUPLICATE, $strategy === self::REPLACE
                => $this->insertOnDuplicate($table, $rows, $columns),
            $strategy === self::INSERT_IGNORE => $this->merge($table, $rows, null),
            default => $this->insertMultiple($table, $rows),
        };
    }

    /**
     * @inheritDoc
     */
    public function insertForce($table, array $bind)
    {
        return $this->insert($table, $bind);
    }

    /**
     * @inheritDoc
     */
    public function insertOnDuplicate($table, array $data, array $fields = [])
    {
        $rows = is_array(reset($data)) ? $data : [$data];
        return $this->merge($table, $rows, $fields ?: array_keys(reset($rows)));
    }

    /**
     * Add rows, and for those that are there already change the fields. Without fields they stay as they are.
     */
    private function merge(string|array $table, array $data, ?array $fields): int
    {
        $table = $this->bareName($table);
        $describe = $this->describeTable($table);
        $rows = $this->equalRows($describe, $data);
        $columns = array_keys($rows[0]);
        $keys = $this->keys($table, $columns, $rows);
        if (!$keys) {
            return $this->insertMultiple($table, $rows);
        }
        $this->keepWritten($table, $data);
        $count = 0;
        foreach ($this->withoutRepeatedKeys($rows, $keys) as $part) {
            [$source, $bind] = $this->rowsSql->source($describe, $columns, $part);
            $count += $this->mergeByKeys($table, $source, $bind, $columns, $keys, $fields, $describe);
        }
        $identity = $this->identity($table);
        $this->wrote($table, $identity, $identity ? array_column($rows, $identity['COLUMN_NAME']) : []);
        return $count;
    }

    /**
     * Find the rows by the first key. If another key stops that, the rows are searched by all of them.
     */
    private function mergeByKeys(
        string $table,
        string $source,
        array $bind,
        array $columns,
        array $keys,
        ?array $fields,
        array $describe
    ): int {
        if ($fields === null) {
            return $this->write($this->rowsSql->merge($table, $source, $columns, $keys, [], true), $bind);
        }
        $updates = $this->updates($fields, $keys[0], $describe);
        try {
            return $this->write($this->rowsSql->merge($table, $source, $columns, [$keys[0]], $updates, true), $bind);
        } catch (DuplicateException $e) {
            // With the ids, if at least one row has it
            $keys = $this->keys($table, $columns, []);
            if (count($keys) === 1) {
                throw $e;
            }
        }
        $updates = $this->updates($fields, [], $describe);
        return $this->write($this->rowsSql->mergeByAnyKey($table, $source, $columns, $keys, $updates, true), $bind);
    }

    /**
     * Build "column = value" for the rows that are there
     */
    private function updates(array $fields, array $key, array $describe): array
    {
        $columns = array_keys($describe);
        $updates = [];
        foreach ($fields as $name => $value) {
            if (is_int($name)) {
                [$name, $value] = [$value, null];
            }
            if (!is_string($name) || in_array($name, $key, true)) {
                continue;
            }
            $updates[$name] = match (true) {
                $value === null, $value === $name => 's.' . Name::quote($name),
                $value instanceof \Zend_Db_Expr => $this->rowsSql->updateExpression((string) $value, $columns),
                is_string($value) => 's.' . Name::quote($value),
                $value instanceof \PhpDb\Sql\Expression
                    => $this->rowsSql->updateExpression((string) $value->getExpression(), $columns),
                default => (string) $this->quote($value),
            };
            if (!empty($describe[$name]['IDENTITY']) && $updates[$name] === 's.' . Name::quote($name)) {
                // A row that is there keeps its id when the new one has none.
                $updates[$name] = sprintf('coalesce(TO_NUMBER(s.%1$s), t.%1$s)', Name::quote($name));
            }
        }
        return $updates;
    }

    /**
     * Get the unique keys whose columns all have values
     *
     * @return string[][]
     */
    private function keys(string $table, array $columns, array $rows): array
    {
        $unique = $primary = [];
        foreach ($this->getIndexList($table) as $index) {
            $list = $index['COLUMNS_LIST'];
            if (array_diff($list, $columns)) {
                continue;
            }
            if ($index['INDEX_TYPE'] === AdapterInterface::INDEX_TYPE_UNIQUE) {
                $unique[] = $list;
            } elseif ($index['INDEX_TYPE'] === AdapterInterface::INDEX_TYPE_PRIMARY
                && !array_filter($rows, static fn (array $row) => count($list) === 1 && $row[$list[0]] === null)
            ) {
                $primary[] = $list;
            }
        }
        return [...$unique, ...$primary];
    }

    /**
     * Split the rows so that no key is twice in one statement. The later row then changes the earlier one.
     */
    private function withoutRepeatedKeys(array $rows, array $keys): array
    {
        $parts = $seen = [];
        foreach ($rows as $row) {
            $part = 0;
            $ids = [];
            foreach ($keys as $number => $key) {
                $values = array_map(static fn (string $column) => $row[$column], $key);
                if (in_array(null, $values, true)) {
                    continue;
                }
                $id = $number . "\1" . mb_strtolower(implode("\1", array_map('strval', $values)));
                $part = max($part, ($seen[$id] ?? -1) + 1);
                $ids[] = $id;
            }
            foreach ($ids as $id) {
                $seen[$id] = $part;
            }
            $parts[$part][] = $row;
        }
        return $parts;
    }

    /**
     * @inheritDoc
     */
    public function insertFromSelect(Select $select, $table, array $fields = [], $mode = false)
    {
        $table = $this->bareName($table);
        $describe = $this->describeTable($table);
        if (!$fields) {
            $first = $select;
            while ($first instanceof Select && $first->getPart(Select::UNION)) {
                $first = $first->getPart(Select::UNION)[0][0];
            }
            $parts = $first instanceof Select ? $first->getPart(Select::COLUMNS) : [];
            $hasAll = !$parts || in_array(Select::SQL_WILDCARD, array_column($parts, 1), true);
            $fields = array_slice(array_keys($describe), 0, $hasAll ? null : count($parts));
        }
        $fields = array_values($fields);
        $longTexts = array_filter(
            $fields,
            static fn (string $field) => in_array($describe[$field]['DATA_TYPE'] ?? '', ['mediumtext', 'longtext', 'json'], true)
        );
        $isPlain = $mode === false || $mode === 0;
        $keys = $isPlain ? [] : $this->keys($table, $fields, []);
        $source = $this->rowsSql->selectToWrite($this->withNames($select, $fields));
        $build = fn (string $source) => $keys
            ? $this->mergeFromSelect($table, $source, $fields, $keys, $mode === self::INSERT_IGNORE, $describe)
            : sprintf('INSERT INTO %s (%s) %s', Name::quote($table), $this->tableSql->names($fields), $source);
        $sql = $build($source);
        if ($longTexts) {
            // Only Oracle knows whether an expression is a short text, and it wants a conversion for a short one alone.
            $columns = array_map(static fn (string $field) => in_array($field, $longTexts, true)
                ? sprintf('to_clob(q.%1$s collate using_nls_comp) %1$s', Name::quote($field))
                : 'q.' . Name::quote($field), $fields);
            $this->rememberOther(
                $sql,
                ExceptionMapper::TEXT_TO_CLOB,
                $build('select ' . implode(', ', $columns) . ' from (' . $source . ') q')
            );
        }
        $this->rememberWithoutNull($sql, $source, $fields, $describe, $build);
        return $sql;
    }

    /**
     * MySQL writes 0 or an empty text when a select gives NULL for a column that does not take it
     */
    private function rememberWithoutNull(string $sql, string $source, array $fields, array $describe, callable $build): void
    {
        $columns = [];
        $isChanged = false;
        foreach ($fields as $field) {
            $column = $describe[$field] ?? null;
            $name = Name::quote($field);
            if ($column === null || $column['NULLABLE'] || $column['IDENTITY']
                || in_array($column['DATA_TYPE'], ['timestamp', 'datetime', 'date'], true)
            ) {
                $columns[] = "q.$name";
                continue;
            }
            $default = substr($this->tableSql->implicitDefault($column), strlen(' default '));
            $columns[] = "nvl(q.$name, $default) $name";
            $isChanged = true;
        }
        if ($isChanged) {
            $other = $build('select ' . implode(', ', $columns) . ' from (' . $source . ') q');
            foreach (ExceptionMapper::NULL_IN_COLUMN as $code) {
                $this->rememberOther($sql, $code, $other);
            }
        }
    }

    /**
     * Build INSERT ... ON DUPLICATE KEY UPDATE or INSERT IGNORE from a select
     */
    private function mergeFromSelect(
        string $table,
        string $source,
        array $fields,
        array $keys,
        bool $isIgnore,
        array $describe
    ): string {
        $allKeys = $keys;
        $keys = $isIgnore ? $keys : [$keys[0]];
        $updates = $isIgnore ? [] : $this->updates($fields, $keys[0], $describe);
        $sql = $this->rowsSql->merge($table, $source, $fields, $keys, $updates);
        // The select can have one key twice. That is rare, and counting the rows costs time, so it waits for the error.
        $once = sprintf(
            'select * from (select q.*, row_number() over (partition by %s order by null) rn from (%s) q) where rn = 1',
            $this->tableSql->names($keys[0]),
            $source
        );
        $other = count($allKeys) > 1 && !$isIgnore
            ? $this->rowsSql->mergeByAnyKey($table, $once, $fields, $allKeys, $this->updates($fields, [], $describe))
            : $this->rowsSql->merge($table, $once, $fields, $keys, $updates);
        $this->rememberOther($sql, ExceptionMapper::DUPLICATE, $other);
        $this->rememberOther($sql, ExceptionMapper::ROWS_NOT_STABLE, $other);
        return $sql;
    }

    /**
     * Run a query again so that its texts come together with the other values, null if that is not possible
     */
    private function readShortTexts(string $sql, array $values, array $names, array $texts): ?StatementOracle
    {
        $together = $this->shortTexts->together($sql, $names, $texts);
        if ($together === null) {
            return null;
        }
        try {
            $statement = new StatementOracle($this, $together);
            $statement->_execute($values);
            return $statement;
        } catch (\Zend_Db_Statement_Exception | \PDOException) {
            return null;
        }
    }

    /**
     * Run a query again if a text was too long for it: the error can come with the first rows too
     *
     * @return \Zend_Db_Statement_Interface|null Null if there is nothing to correct
     */
    private function readLongTexts(\Exception $e, string $sql, array $bind)
    {
        if (!in_array($this->exceptionMapper->code($e), ExceptionMapper::TEXT_TOO_LONG, true)) {
            return null;
        }
        $corrected = $this->longTexts->widen($sql, $this->describeTable(...));
        return $corrected === $sql ? null : $this->query($corrected, $bind);
    }

    /**
     * Remember what to run instead of a query if it ends with this error
     */
    private function rememberOther(string $sql, int $code, string $other): void
    {
        if (count($this->otherSql) >= self::REMEMBERED) {
            array_shift($this->otherSql);
        }
        $this->otherSql[$sql][$code] = $other;
    }

    /**
     * Name the columns of a select as the columns of the table
     */
    private function withNames(Select $select, array $fields): string
    {
        $copy = clone $select;
        $union = $select->getPart(Select::UNION);
        if ($union && $copy instanceof OracleSelect) {
            // The first select gives the names to the whole union
            if ($union[0][0] instanceof Select) {
                $union[0][0] = $this->withNames($union[0][0], $fields);
                $copy->setUnionParts($union);
            }
            return $copy->assemble();
        }
        $columns = [];
        foreach ($select->getPart(Select::COLUMNS) as $position => [$table, $column, $alias]) {
            if ($column === Select::SQL_WILDCARD) {
                return $select->assemble();
            }
            $columns[] = [$table, $column, $fields[$position] ?? $alias];
        }
        if (!$columns || !$copy instanceof OracleSelect) {
            return $select->assemble();
        }
        $copy->setColumnParts($columns);
        return $copy->assemble();
    }

    /**
     * @inheritDoc
     */
    public function updateFromSelect(Select $select, $table)
    {
        return $this->selectWriteSql->update($this, $select, $table);
    }

    /**
     * @inheritDoc
     */
    public function deleteFromSelect(Select $select, $table)
    {
        return $this->selectWriteSql->delete($this, $select, $table);
    }

    /**
     * @inheritDoc
     */
    public function purgeOrphanRecords(
        $tableName,
        $columnName,
        $refTableName,
        $refColumnName,
        $onDelete = AdapterInterface::FK_ACTION_CASCADE
    ) {
        $column = Name::quote($columnName);
        $where = sprintf(
            '%s is not null and not exists (select 1 from %s r where r.%s = p.%1$s)',
            $column,
            $this->table($refTableName),
            Name::quote($refColumnName)
        );
        $onDelete = strtoupper((string) $onDelete);
        if ($onDelete === AdapterInterface::FK_ACTION_CASCADE || $onDelete === AdapterInterface::FK_ACTION_RESTRICT) {
            $this->query(sprintf('delete from %s p where %s', $this->table($tableName), $where));
        } elseif ($onDelete === AdapterInterface::FK_ACTION_SET_NULL) {
            $this->query(sprintf('update %s p set %s = null where %s', $this->table($tableName), $column, $where));
        }
        return $this;
    }

    /**
     * @inheritDoc
     */
    public function selectsByRange($rangeField, Select $select, $stepCount = 100)
    {
        $this->queryGenerator ??= ObjectManager::getInstance()->create(QueryGenerator::class);
        return iterator_to_array($this->queryGenerator->generate($rangeField, $select, $stepCount), false);
    }

    // SQL expressions

    /**
     * @inheritDoc
     */
    public function getTableName($tableName)
    {
        return ExpressionConverter::shortenEntityName($tableName, 't_');
    }

    /**
     * @inheritDoc
     */
    public function getCheckSql($expression, $true, $false)
    {
        // MySQL accepts a number as a condition, so core sometimes passes only the name of a column.
        if (preg_match('/^\s*[\w."`]+\s*$/', (string) $expression)) {
            $expression .= ' != 0';
        }
        return $this->expressions->check($expression, $true, $false);
    }

    /**
     * @inheritDoc
     */
    public function getIfNullSql($expression, $value = 0)
    {
        return $this->expressions->ifNull($expression, $value);
    }

    /**
     * @inheritDoc
     */
    public function getCaseSql($valueName, $casesResults, $defaultValue = null)
    {
        return $this->expressions->caseSql((string) $valueName, $casesResults, $defaultValue);
    }

    /**
     * @inheritDoc
     */
    public function getConcatSql(array $data, $separator = null)
    {
        return $this->expressions->concat($this, $data, $separator);
    }

    /**
     * @inheritDoc
     */
    public function getLengthSql($string)
    {
        return $this->expressions->length((string) $string);
    }

    /**
     * @inheritDoc
     */
    public function getGroupConcatSql($expression, $separator = ',', $orderBy = null, $distinct = false)
    {
        return $this->expressions->groupConcat($this, (string) $expression, (string) $separator, $orderBy, (bool) $distinct);
    }

    /**
     * @inheritDoc
     */
    public function getFieldSql($expression, array $values)
    {
        $values = array_filter($values, static fn ($value) => $value !== '' && $value !== null);
        return $this->expressions->field((string) $expression, array_map($this->quote(...), $values));
    }

    /**
     * @inheritDoc
     */
    public function castToText($expression)
    {
        return new \Zend_Db_Expr("TO_CHAR($expression)");
    }

    /**
     * @inheritDoc
     */
    public function getLeastSql(array $data)
    {
        return new \Zend_Db_Expr('LEAST(' . implode(', ', $data) . ')');
    }

    /**
     * @inheritDoc
     */
    public function getGreatestSql(array $data)
    {
        return new \Zend_Db_Expr('GREATEST(' . implode(', ', $data) . ')');
    }

    /**
     * @inheritDoc
     */
    public function getDateAddSql($date, $interval, $unit)
    {
        return $this->expressions->dateAdd($date, (int) $interval, (string) $unit);
    }

    /**
     * @inheritDoc
     */
    public function getDateSubSql($date, $interval, $unit)
    {
        return $this->expressions->dateAdd($date, -(int) $interval, (string) $unit);
    }

    /**
     * @inheritDoc
     */
    public function getDateFormatSql($date, $format)
    {
        return $this->expressions->dateFormat($date, (string) $format);
    }

    /**
     * @inheritDoc
     */
    public function getDatePartSql($date)
    {
        return $this->expressions->datePart($date);
    }

    /**
     * @inheritDoc
     */
    public function getSubstringSql($stringExpression, $pos, $len = null)
    {
        return $this->expressions->substring((string) $stringExpression, $pos, $len);
    }

    /**
     * @inheritDoc
     */
    public function getStandardDeviationSql($expressionField)
    {
        return new \Zend_Db_Expr("STDDEV_SAMP($expressionField)");
    }

    /**
     * @inheritDoc
     */
    public function getDateExtractSql($date, $unit)
    {
        return $this->expressions->dateExtract($date, (string) $unit);
    }

    /**
     * @inheritDoc
     */
    public function orderRand(Select $select, $field = null)
    {
        $select->order(new \Zend_Db_Expr('DBMS_RANDOM.VALUE'));
        return $this;
    }

    /**
     * @inheritDoc
     */
    public function createTemporaryTableFromSelect($name, array $indexStatements, Select $select, $dbEngine = 'innodb')
    {
        // Parameters are not allowed in CREATE TABLE.
        $source = $this->withValues((string) $select, $select->getBind());
        $table = Name::quote($name);
        $isNew = $this->makeTemporary($name, function () use ($table, $source) {
            $this->ddl("create global temporary table $table on commit preserve rows as select * from ($source) where 1 = 0");
        });
        $hint = '';
        foreach ($indexStatements as $statement) {
            // For example: PRIMARY KEY("id"), UNIQUE "UNQ_A"("a","b"), INDEX "A" USING HASH("a")
            if (!preg_match('/^(PRIMARY KEY|UNIQUE)?.*?\(([^()]+)\)$/is', $statement, $match)) {
                throw new \InvalidArgumentException('Unknown index: ' . $statement);
            }
            if ($isNew) {
                $index = Name::quote(Name::unique('IDX_' . $name));
                $sql = sprintf('create %sindex %s on %s (%s)', $match[1] === '' ? '' : 'unique ', $index, $table, $match[2]);
                $this->keepTransaction(fn () => $this->ddl($sql));
            }
            if ($match[1] !== '' && $hint === '') {
                $index = Name::quote((string) $this->fetchOne(
                    "select min(index_name) from user_indexes where uniqueness = 'UNIQUE' and table_name = :of_table",
                    ['of_table' => strtoupper($name)]
                ));
                // MySQL keeps one row for each key: CREATE TABLE ... IGNORE.
                $hint = "/*+ IGNORE_ROW_ON_DUPKEY_INDEX($table, $index) */ ";
            }
        }
        $this->resetDdlCache($name);
        return $this->query("insert {$hint}into $table select * from ($source)");
    }

    /**
     * Write the values of the parameters into the SQL
     */
    private function withValues(string $sql, array $bind): string
    {
        $values = [];
        foreach ($bind as $name => $value) {
            $values[ltrim((string) $name, ':')] = $value === null ? 'NULL' : (string) $this->quote($value);
        }
        return (string) preg_replace_callback(
            '/"[^"]*+"|\'[^\']*+(?:\'\'[^\']*+)*+\'|(?<![:\w]):(\w+)/',
            static fn (array $match) => $values[$match[1] ?? ''] ?? $match[0],
            $sql
        );
    }

    /**
     * @inheritDoc
     */
    public function forUpdate($sql)
    {
        return $sql . ' FOR UPDATE';
    }

    /**
     * @inheritDoc
     */
    public function supportStraightJoin()
    {
        return false;
    }

    /**
     * @inheritDoc
     */
    public function formatDate($date, $includeTime = true)
    {
        $date = $this->dateTime->formatDate($date, $includeTime);
        return new \Zend_Db_Expr($date === null ? 'NULL' : (string) $this->quote($date));
    }

    /**
     * @inheritDoc
     */
    public function prepareColumnValue(array $column, $value)
    {
        if ($value instanceof \Zend_Db_Expr || $value instanceof \Magento\Framework\DB\Statement\Parameter
            || !isset($column['DATA_TYPE']) || ($value === null && $column['NULLABLE'])
        ) {
            return $value;
        }
        switch ($column['DATA_TYPE']) {
            case 'smallint':
            case 'int':
                return (int) $value;
            case 'bigint':
                return is_int($value) ? $value : sprintf('%.0f', (float) $value);
            case 'decimal':
                return (float) sprintf('%.' . (int) $column['SCALE'] . 'F', (float) $value);
            case 'float':
                return (float) sprintf('%F', (float) $value);
            case 'date':
                return $this->formatDate($value, false);
            case 'datetime':
            case 'timestamp':
                return $this->formatDate($value);
            case 'varchar':
            case 'text':
            case 'mediumtext':
            case 'longtext':
                $value = (string) $value;
                return $column['NULLABLE'] && $value === '' ? null : $value;
        }
        return $value;
    }

    /**
     * @inheritDoc
     */
    public function prepareSqlCondition($fieldName, $condition)
    {
        return $this->expressions->condition($this, (string) $fieldName, $condition);
    }

    /**
     * @inheritDoc
     */
    public function startSetup()
    {
        return $this;
    }

    /**
     * @inheritDoc
     */
    public function endSetup()
    {
        return $this;
    }
}
