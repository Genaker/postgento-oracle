<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\DB\Dialect;

use Magento\Framework\DB\Ddl\Table;

/**
 * One column: from Magento's description to Oracle's and back.
 *
 * Several types of MySQL are one type in Oracle, so the original one is kept as an annotation of the column.
 */
class ColumnType
{
    public const ANNOTATION = 'MAGENTO';

    /** What one text column can hold; longer texts need a CLOB, which cannot be compared, sorted or grouped */
    public const MAX_TEXT = 32767;
    /** Whole seconds, as in MySQL. CURRENT_TIMESTAMP would be rounded, so half a second could lie in the future. */
    public const NOW = ' default current_date';
    public const MAX_LENGTH = 8191;

    private const NUMBERS = [
        'boolean' => 1, 'tinyint' => 3, 'smallint' => 5, 'mediumint' => 7, 'int' => 10, 'integer' => 10, 'bigint' => 20,
    ];

    /**
     * Describe a column of Table or an array given to addColumn()
     */
    public function fromDdl(array $options): array
    {
        $options = array_change_key_case($options, CASE_UPPER);
        $type = strtolower((string) ($options['TYPE'] ?? $options['COLUMN_TYPE'] ?? $options['DATA_TYPE'] ?? 'text'));
        $length = $options['LENGTH'] ?? $options['SIZE'] ?? null;
        $precision = $options['PRECISION'] ?? null;
        $scale = $options['SCALE'] ?? null;
        if (is_string($length) && str_contains($length, ',')) {
            [$precision, $scale] = array_map('intval', explode(',', $length));
        }
        if ($type === Table::TYPE_TEXT || $type === Table::TYPE_BLOB || $type === Table::TYPE_VARBINARY) {
            $length = $this->bytes($length);
            $type = $type === Table::TYPE_TEXT ? $this->textType($length) : $this->binaryType($type, $length);
        }
        $isPrimary = !empty($options['PRIMARY']);
        return [
            'COLUMN_NAME' => $options['COLUMN_NAME'] ?? $options['NAME'] ?? '',
            'DATA_TYPE' => match ($type) {
                Table::TYPE_INTEGER => 'int',
                Table::TYPE_BOOLEAN => 'smallint',
                Table::TYPE_NUMERIC => 'decimal',
                default => $type,
            },
            'LENGTH' => in_array($type, ['varchar', 'varbinary', 'char', 'binary'], true) ? (int) ($length ?: 255) : null,
            'PRECISION' => $type === 'decimal' || $type === 'numeric' ? (int) ($precision ?? 10) : null,
            'SCALE' => $type === 'decimal' || $type === 'numeric' ? (int) ($scale ?? 0) : null,
            'UNSIGNED' => !empty($options['UNSIGNED']),
            'NULLABLE' => !$isPrimary && (bool) ($options['NULLABLE'] ?? true),
            'DEFAULT' => $options['DEFAULT'] ?? null,
            'IDENTITY' => !empty($options['IDENTITY']) || !empty($options['AUTO_INCREMENT']),
            'PRIMARY' => $isPrimary,
            'PRIMARY_POSITION' => $options['PRIMARY_POSITION'] ?? null,
        ];
    }

    /**
     * Get the type for CREATE TABLE
     */
    public function sql(array $column): string
    {
        $type = $column['DATA_TYPE'];
        return match (true) {
            isset(self::NUMBERS[$type]) => 'NUMBER(' . self::NUMBERS[$type] . ')',
            $type === 'decimal' => 'NUMBER(' . $column['PRECISION'] . ',' . $column['SCALE'] . ')',
            $type === 'float', $type === 'double', $type === 'real' => 'NUMBER',
            $type === 'date' => 'DATE',
            $type === 'timestamp', $type === 'datetime' => 'timestamp(0)',
            $type === 'varchar', $type === 'char' => 'varchar2(' . min($column['LENGTH'], self::MAX_LENGTH) . ' char) collate binary_ci',
            $type === 'text' => 'varchar2(' . self::MAX_TEXT . ') collate binary_ci',
            $type === 'mediumtext', $type === 'longtext', $type === 'json' => 'clob',
            $type === 'varbinary', $type === 'binary' => 'raw(' . min($column['LENGTH'], self::MAX_TEXT) . ')',
            str_contains($type, 'blob') => 'blob',
            default => throw new \InvalidArgumentException('Unknown column type: ' . $type),
        };
    }

    /**
     * Get the original type for the annotation
     */
    public function annotation(array $column): string
    {
        return $column['DATA_TYPE'] . ($column['UNSIGNED'] ? ' unsigned' : '');
    }

    /**
     * Get the DEFAULT clause. The empty text is stored as a character, see EmptyText.
     */
    public function defaultSql(array $column, ?string $sequence = null): string
    {
        if ($sequence !== null) {
            return ' default on null ' . Name::quote($sequence) . '.nextval';
        }
        $default = $column['DEFAULT'];
        if ($default instanceof \Zend_Db_Expr) {
            $default = (string) $default;
        }
        if (is_string($default) && preg_match('/^(CURRENT_TIMESTAMP|TIMESTAMP_INIT)/i', $default)) {
            return self::NOW;
        }
        if ($default === Table::TIMESTAMP_UPDATE || $default === false || $default === null) {
            return '';
        }
        if ($default === true) {
            $default = 1;
        }
        if (in_array($column['DATA_TYPE'], ['date', 'timestamp', 'datetime'], true) && str_starts_with((string) $default, '0')) {
            return '';
        }
        return ' default ' . ($default === '' ? EmptyText::SQL : "'" . str_replace("'", "''", (string) $default) . "'");
    }

    /**
     * Read the type back
     */
    public function fromDatabase(array $row): array
    {
        $annotation = strtolower((string) $row['annotation']);
        $type = explode(' ', $annotation)[0];
        if ($type === '') {
            $type = $this->guess($row);
        }
        $isDecimal = $type === 'decimal';
        return [
            'DATA_TYPE' => $type,
            'LENGTH' => in_array($type, ['varchar', 'char', 'varbinary', 'binary'], true) ? (int) $row['chars'] : null,
            'PRECISION' => $isDecimal ? (int) $row['data_precision'] : null,
            'SCALE' => $isDecimal ? (int) $row['data_scale'] : null,
            'UNSIGNED' => str_contains($annotation, 'unsigned') ?: null,
        ];
    }

    /**
     * Read the default back
     */
    public function defaultFromDatabase(?string $default): ?string
    {
        $default = trim((string) $default);
        if ($default === '' || strcasecmp($default, 'null') === 0 || stripos($default, 'nextval') !== false) {
            return null;
        }
        if (strcasecmp($default, EmptyText::SQL) === 0) {
            return '';
        }
        if (preg_match('/^current_(?:timestamp|date)/i', $default)) {
            return 'CURRENT_TIMESTAMP';
        }
        return preg_match("/^'(.*)'$/s", $default, $match) ? str_replace("''", "'", $match[1]) : $default;
    }

    /**
     * Name the type of a column that was not made here
     */
    private function guess(array $row): string
    {
        $native = strtoupper((string) $row['data_type']);
        if ($native === 'NUMBER') {
            return match (true) {
                $row['data_precision'] === null => 'float',
                $row['data_scale'] > 0 => 'decimal',
                $row['data_precision'] <= 5 => 'smallint',
                $row['data_precision'] <= 10 => 'int',
                default => 'bigint',
            };
        }
        return match (true) {
            str_starts_with($native, 'TIMESTAMP') => 'timestamp',
            $native === 'DATE' => 'date',
            $native === 'CLOB' => 'longtext',
            $native === 'BLOB' => 'blob',
            $native === 'RAW' => 'varbinary',
            default => 'varchar',
        };
    }

    /**
     * Read a length such as 64k or 2M
     */
    private function bytes(mixed $length): ?int
    {
        if ($length === null || $length === '') {
            return null;
        }
        $factor = match (strtolower(substr((string) $length, -1))) {
            'k' => 1024, 'm' => 1048576, 'g' => 1073741824, default => 1,
        };
        return (int) $length * $factor;
    }

    /**
     * Choose the type of a text by its length, as Magento does for MySQL
     */
    private function textType(?int $length): string
    {
        return match (true) {
            $length === null => 'text',
            $length <= 255 => 'varchar',
            $length <= 65536 => 'text',
            $length <= 16777216 => 'mediumtext',
            default => 'longtext',
        };
    }

    /**
     * Choose the type of binary data by its length
     */
    private function binaryType(string $type, ?int $length): string
    {
        return $type === Table::TYPE_VARBINARY || ($length !== null && $length <= 255) ? 'varbinary' : 'blob';
    }
}
