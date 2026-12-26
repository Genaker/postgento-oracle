<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\DB\Ddl;

use Genaker\OracleCompat\DB\Dialect\ColumnType;
use Genaker\OracleCompat\DB\Dialect\TableSql;
use Genaker\OracleCompat\DB\Engine;
use Magento\Framework\DB\Ddl\Table;

/**
 * Tables that give the numbers of orders, invoices and other documents
 */
class Sequence extends \Magento\Framework\DB\Ddl\Sequence
{
    public function __construct(
        private readonly Engine $engine,
        private readonly ColumnType $types,
        private readonly TableSql $tableSql
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getCreateSequenceDdl(
        $name,
        $startNumber = 1,
        $columnType = Table::TYPE_INTEGER,
        $unsigned = true
    ) {
        if (!$this->engine->isOracle()) {
            return parent::getCreateSequenceDdl($name, $startNumber, $columnType, $unsigned);
        }
        $column = $this->types->fromDdl([
            'column_name' => 'sequence_value',
            'type' => $columnType,
            'unsigned' => $unsigned,
            'identity' => true,
            'primary' => true,
            'primary_position' => 0,
        ]);
        // The caller sends one statement, and here two are needed.
        $statements = array_map(
            static fn (string $sql) => "execute immediate '" . str_replace("'", "''", $sql) . "';",
            $this->tableSql->createFrom(trim((string) $name, '`"'), [$column], [], [], false, (int) $startNumber)
        );
        return 'begin ' . implode(' ', $statements) . ' end;';
    }
}
