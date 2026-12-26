<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\DB\Setup;

use Genaker\OracleCompat\DB\Dialect\ColumnType;
use Genaker\OracleCompat\DB\Dialect\TableSql;
use Magento\Framework\Setup\Declaration\Schema\Dto\Column;
use Magento\Framework\Setup\Declaration\Schema\Dto\Constraints\Internal;
use Magento\Framework\Setup\Declaration\Schema\Dto\Constraints\Reference;
use Magento\Framework\Setup\Declaration\Schema\Dto\ElementInterface;
use Magento\Framework\Setup\Declaration\Schema\Dto\Index;

/**
 * Turns the elements of db_schema.xml into the arrays that the adapter makes its SQL from
 */
class ElementData
{
    public function __construct(private readonly ColumnType $types, private readonly TableSql $tableSql)
    {
    }

    /**
     * Describe an element
     */
    public function of(ElementInterface $element): array
    {
        return match (true) {
            $element instanceof Column => $this->column($element),
            $element instanceof Reference => [
                'FK_NAME' => $element->getName(),
                'COLUMN_NAME' => $element->getColumn()->getName(),
                'REF_TABLE_NAME' => $element->getReferenceTable()->getName(),
                'REF_COLUMN_NAME' => $element->getReferenceColumn()->getName(),
                'ON_DELETE' => (string) $element->getOnDelete(),
            ],
            $element instanceof Internal => [
                $element->getName(),
                array_values($element->getColumnNames()),
                $element->getType(),
            ],
            $element instanceof Index => [
                $element->getName(),
                array_values($element->getColumnNames()),
                (string) $element->getIndexType() === Index::FULLTEXT_INDEX ? Index::FULLTEXT_INDEX : 'index',
            ],
            default => throw new \InvalidArgumentException('Unknown element: ' . $element->getElementType()),
        };
    }

    /**
     * Describe a column. Two columns are the same if they get the same SQL.
     */
    private function column(Column $column): array
    {
        $params = $column->getDiffSensitiveParams();
        $type = $column->getType() === 'boolean' ? 'tinyint' : $column->getType();
        $default = $params['default'] ?? null;
        if (is_float($default) || is_int($default) || is_bool($default)) {
            $default = (string) +$default;
        }
        $isIdentity = (bool) ($params['identity'] ?? false);
        $isDate = in_array($type, ['timestamp', 'datetime'], true);
        if ($isIdentity || (is_string($default) && strcasecmp($default, 'null') === 0)) {
            $default = null;
        }
        if ($isDate && $default === '0') {
            $default = null;
        }
        return [
            'COLUMN_NAME' => $column->getName(),
            'DATA_TYPE' => $type,
            'LENGTH' => isset($params['length']) ? min((int) $params['length'], ColumnType::MAX_LENGTH) : null,
            'PRECISION' => $params['precision'] ?? null,
            'SCALE' => $params['scale'] ?? null,
            'UNSIGNED' => (bool) ($params['unsigned'] ?? false),
            'NULLABLE' => !method_exists($column, 'isNullable') || $column->isNullable(),
            'DEFAULT' => $default,
            'IDENTITY' => $isIdentity,
            'PRIMARY' => false,
            'PRIMARY_POSITION' => null,
            'ON_UPDATE' => !empty($params['onUpdate']),
        ];
    }

    /**
     * What must be equal in two columns for them to be the same
     */
    public function signature(Column $column): string
    {
        $data = $this->column($column);
        return $this->tableSql->column($data, $data['IDENTITY'] ? 'SEQ' : null) . ($data['ON_UPDATE'] ? ' on update' : '');
    }
}
