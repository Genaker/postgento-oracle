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

    /** Runs the query that reads the texts together with the other values, and gives its statement or null */
    private ?\Closure $withShortTexts = null;

    /** @var array<int|string, int|string> The name and the position of a text => where it is if it is really long */
    private array $longTexts = [];

    /** Runs the corrected query and gives its statement, or null */
    private ?\Closure $again = null;

    /** @var array|null Rows that are read already and wait for fetch() */
    private ?array $ready = null;

    /** All rows are read. Oracle gives an error if it is asked for one more, MySQL says that there is none. */
    private bool $isFinished = false;

    /**
     * Set what to do if Oracle finds the error only while the rows are read
     */
    public function setAgain(\Closure $again): void
    {
        $this->again = $again;
    }

    /**
     * Set how to read long texts together with the other values
     */
    public function setWithShortTexts(\Closure $withShortTexts): void
    {
        $this->withShortTexts = $withShortTexts;
    }

    /**
     * Without an explicit length the driver takes only short values
     */
    public function _execute(?array $params = null)
    {
        $this->columns = null;
        $this->longTexts = [];
        $this->ready = null;
        $this->isFinished = false;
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
        if ($this->again === null && $this->ready === null) {
            return $this->next($style, $cursor, $offset);
        }
        // The error can come with any row, so all of them are read first, as the driver of MySQL does.
        $this->ready ??= $this->fetchAll($style);
        $row = current($this->ready);
        next($this->ready);
        return $row;
    }

    /**
     * @inheritDoc
     */
    public function fetchAll($style = null, $col = null)
    {
        if ($this->ready !== null) {
            $rows = array_slice($this->ready, (int) key($this->ready), key($this->ready) === null ? 0 : null);
            $this->ready = [];
            return $rows;
        }
        try {
            return $this->rows($style, $col);
        } catch (\Zend_Db_Statement_Exception $e) {
            if (!$this->start($e)) {
                throw $e;
            }
            return $this->rows($style, $col);
        }
    }

    /**
     * Read all rows, one by one: the driver has one place for a long text, and the next row takes it
     */
    private function rows(mixed $style, mixed $col): array
    {
        $isColumn = $style === \PDO::FETCH_COLUMN;
        $rows = [];
        while (($row = $this->next($isColumn ? \PDO::FETCH_NUM : $style)) !== false) {
            $rows[] = $isColumn ? $row[(int) $col] : $row;
        }
        return $rows;
    }

    /**
     * Read the next row, false if there are no more
     */
    private function next(mixed $style, mixed $cursor = null, mixed $offset = null): mixed
    {
        if ($this->isFinished) {
            return false;
        }
        if ($this->withShortTexts !== null) {
            $this->readTextsTogether($style ?? $this->_fetchMode);
        }
        $row = $this->read(parent::fetch($style, $cursor, $offset));
        $this->isFinished = $row === false;
        return $row;
    }

    /**
     * Before the first row: the driver asks for each long text separately, so another query gives them as short ones
     */
    private function readTextsTogether(mixed $style): void
    {
        $run = $this->withShortTexts;
        $this->withShortTexts = null;
        if (!in_array($style, [\PDO::FETCH_ASSOC, \PDO::FETCH_NUM, \PDO::FETCH_BOTH], true)) {
            return;
        }
        $names = $texts = [];
        for ($i = 0, $count = $this->_stmt->columnCount(); $i < $count; $i++) {
            $meta = $this->_stmt->getColumnMeta($i);
            $names[] = $meta['name'];
            if (($meta['native_type'] ?? '') === 'CLOB') {
                $texts[] = $i;
            }
        }
        $other = $texts ? $run($names, $texts) : null;
        if ($other instanceof self) {
            $this->_stmt = $other->_stmt;
            $this->columns = null;
            foreach ($texts as $i => $position) {
                $this->longTexts[$position] = $count + $i;
                $this->longTexts[$names[$position]] = "LONG#$position";
            }
        }
    }

    /**
     * Start again with the corrected query, if there is one
     */
    private function start(\Exception $e): bool
    {
        $again = $this->again;
        $this->again = null;
        $other = $again ? $again($e) : null;
        if (!$other instanceof self) {
            return false;
        }
        $this->_stmt = $other->_stmt;
        $this->names = $other->names;
        $this->withShortTexts = $other->withShortTexts;
        $this->longTexts = $other->longTexts;
        $this->columns = null;
        $this->isFinished = false;
        return true;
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
        foreach ($this->longTexts as $name => $long) {
            if (array_key_exists($long, $row)) {
                $row[$name] ??= $row[$long];
                unset($row[$long]);
            }
        }
        $result = [];
        foreach ($row as $name => $value) {
            if (is_resource($value)) {
                $value = stream_get_contents($value);
            }
            $key = is_int($name) ? $name : $this->names[$name] ?? strtolower($name);
            [$type, $scale] = $columns[$name];
            $result[$key] = $value === null ? null : match ($type) {
                'NUMBER' => $this->number((string) $value, $scale),
                'RAW' => $this->binary(hex2bin($value)),
                'BLOB' => $this->binary($value),
                'DATE' => substr($value, 0, 10),
                default => EmptyText::fromDatabase($value),
            };
        }
        return $result;
    }

    /**
     * One zero byte is the stored empty value, all other bytes stay
     */
    private function binary(string $value): string
    {
        return $value === EmptyText::STORED ? '' : $value;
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
