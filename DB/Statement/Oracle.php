<?php
declare(strict_types=1);
// phpcs:disable Magento2.Functions.DiscouragedFunction -- PDO gives long texts as streams
// phpcs:disable Magento2.Exceptions.TryProcessSystemResources

namespace Genaker\OracleCompat\DB\Statement;

use Genaker\OracleCompat\DB\Dialect\EmptyText;
use Magento\Framework\DB\Statement\Parameter;

/**
 * Gives values to Oracle and reads them back as MySQL would return them
 */
class Oracle extends \Zend_Db_Statement_Pdo
{
    /** @var array<int|string, array{string, int}>|null The type and the digits after the point, by name and by position */
    private ?array $columns = null;

    /** @var array<string, string> Names in capital letters => as Magento wrote them, if not in small letters */
    private array $names = [];

    /**
     * Set the names of the columns that are not in small letters
     */
    public function setNames(array $names): void
    {
        $this->names = $names;
    }

    /**
     * Without an explicit length the driver takes only short values
     */
    public function _execute(?array $params = null)
    {
        $this->columns = null;
        $values = [];
        foreach ($params ?? [] as $name => $value) {
            if ($value instanceof Parameter) {
                $value = $value->getValue();
            }
            if (is_bool($value)) {
                $value = (int) $value;
            } elseif ($value instanceof \DateTimeInterface) {
                $value = $value->format('Y-m-d H:i:s');
            }
            $values[$name] = $value === null ? null : (string) EmptyText::toDatabase((string) $value);
            $this->_stmt->bindParam(
                is_int($name) ? $name + 1 : $name,
                $values[$name],
                \PDO::PARAM_STR,
                strlen((string) $values[$name]) + 1
            );
        }
        try {
            return $this->_stmt->execute();
        } catch (\PDOException $e) {
            throw new \Zend_Db_Statement_Exception($e->getMessage(), (int) $e->getCode(), $e);
        }
    }

    /**
     * @inheritDoc
     */
    public function fetch($style = null, $cursor = null, $offset = null)
    {
        return $this->read(parent::fetch($style, $cursor, $offset));
    }

    /**
     * @inheritDoc
     */
    public function fetchAll($style = null, $col = null)
    {
        // One by one: the driver has one place for a long text, and the next row takes it.
        $isColumn = $style === \PDO::FETCH_COLUMN;
        $rows = [];
        while (($row = $this->fetch($isColumn ? \PDO::FETCH_NUM : $style)) !== false) {
            $rows[] = $isColumn ? $row[(int) $col] : $row;
        }
        return $rows;
    }

    /**
     * @inheritDoc
     */
    public function fetchColumn($col = 0)
    {
        $row = $this->fetch(\PDO::FETCH_NUM);
        return $row === false ? false : $row[$col];
    }

    /**
     * Rows in a loop: PDO's own iterator would give the long texts as streams
     */
    #[\ReturnTypeWillChange]
    public function getIterator()
    {
        while (($row = $this->fetch()) !== false) {
            yield $row;
        }
    }

    /**
     * Turn a row of Oracle into a row of MySQL
     */
    private function read(mixed $row): mixed
    {
        if (!is_array($row)) {
            return $row;
        }
        $columns = $this->columns ??= $this->findColumns();
        $result = [];
        foreach ($row as $name => $value) {
            if (is_resource($value)) {
                $value = stream_get_contents($value);
            }
            $key = is_int($name) ? $name : $this->names[$name] ?? strtolower($name);
            [$type, $scale] = $columns[$name];
            $result[$key] = $value === null ? null : match ($type) {
                'NUMBER' => $this->number((string) $value, $scale),
                'RAW' => hex2bin($value),
                'BLOB' => $value,
                default => EmptyText::fromDatabase($value),
            };
        }
        return $result;
    }

    /**
     * Oracle writes .5 for 0.5 and 10 for 10.0000
     */
    private function number(string $value, int $scale): string
    {
        $value = (string) preg_replace('/^(-?)\./', '${1}0.', $value);
        if ($scale <= 0 || stripos($value, 'e') !== false) {
            return $value;
        }
        [$whole, $fraction] = explode('.', $value . '.');
        return $whole . '.' . str_pad($fraction, $scale, '0');
    }

    /**
     * Read the types of the columns
     */
    private function findColumns(): array
    {
        $columns = [];
        for ($i = 0, $count = $this->_stmt->columnCount(); $i < $count; $i++) {
            $meta = $this->_stmt->getColumnMeta($i);
            $columns[$i] = $columns[$meta['name']] = [$meta['native_type'] ?? '', (int) $meta['scale']];
        }
        return $columns;
    }
}
