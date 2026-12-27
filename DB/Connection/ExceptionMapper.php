<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\DB\Connection;

use Magento\Framework\DB\Adapter\ConnectionException;
use Magento\Framework\DB\Adapter\DeadlockException;
use Magento\Framework\DB\Adapter\DuplicateException;
use Magento\Framework\DB\Adapter\LockWaitException;
use Magento\Framework\DB\Adapter\TableNotFoundException;

/**
 * Turns the errors of Oracle into the exceptions that Magento waits for
 */
class ExceptionMapper
{
    private const EXCEPTIONS = [
        1 => DuplicateException::class,
        60 => DeadlockException::class,
        54 => LockWaitException::class,
        30006 => LockWaitException::class,
        942 => TableNotFoundException::class,
        28 => ConnectionException::class,
        1012 => ConnectionException::class,
        3113 => ConnectionException::class,
        3114 => ConnectionException::class,
        3135 => ConnectionException::class,
        12541 => ConnectionException::class,
    ];

    /** The column is used in an index with an expression, so its type cannot be changed */
    /** Also a text in double quotes */
    public const NO_SUCH_COLUMN = 904;

    /** A text that is a whole condition */
    public const NOT_A_CONDITION = 61800;
    public const COLUMN_IN_EXPRESSION = 30556;

    /** The column has a copy for triggers, see Oracle::createTrigger() */
    public const COLUMN_HAS_COPY = [54031, 54032, 54033];

    public const DUPLICATE = 1;

    /** NULL for a column that does not take it, in INSERT and in UPDATE */
    public const NULL_IN_COLUMN = [1400, 1407];

    /** MERGE got two rows for one stored row */
    public const ROWS_NOT_STABLE = 30926;

    /** A number is compared with a text that is not a number */
    public const NOT_A_NUMBER = [932, 1722, 1426];

    /** An unknown function, or a query that cannot be read: it may have functions of MySQL */
    public const NOT_UNDERSTOOD = [904, 907, 909, 920, 923, 933, 936, 939, 2000, 30089, 30495, 3047, 3048, 3049, 3050];

    /** A column or a select beside an aggregate */
    public const NOT_GROUPED = 937;

    /** A long text (CLOB) is compared, sorted or grouped */
    public const LONG_TEXT = [932, 22848, 22849, 22835];

    /** TO_CHAR gets a text over 32,767 bytes */
    public const TEXT_TOO_LONG = [22835, 64203];

    /** A text with a collation goes to a column with a long text */
    public const TEXT_TO_CLOB = 43912;

    /** Only a warning: the transaction is written, but a long text is still open for reading */
    public const COMMITTED_WITH_OPEN_LOB = 22297;

    public const TEMPORARY_TABLE_IN_USE = 14452;
    /** A temporary table with rows of another connection cannot be dropped or renamed */
    public const USED_BY_OTHERS = [14450, 14452, 14462];

    /** Another transaction, here the one around it, has changed the table */
    public const USED_BY_TRANSACTION = [54, 60];

    /** A foreign key to a column with a unique index: Oracle wants a unique constraint too */
    public const NO_REFERENCED_KEY = 2270;

    /** The unique index belongs to a constraint */
    public const INDEX_OF_CONSTRAINT = 2429;

    /** NOT NULL, checks and foreign keys: Magento looks for the code 23000 */
    private const BROKEN_RULES = [1400, 1407, 2290, 2291, 2292];

    /**
     * Get the number of the error, 0 if it is not one of Oracle
     */
    public function code(\Throwable $e): int
    {
        return preg_match('/ORA-(\d{5})/', $e->getMessage(), $match) ? (int) $match[1] : 0;
    }

    /**
     * Get the exception for Magento
     *
     * @param string|null $sql The query, to be shown in the message
     */
    public function map(\Exception $e, ?string $sql = null): \Exception
    {
        if ($sql !== null) {
            $message = preg_replace('/\s*\(\S*oci_\w+\.c:\d+\)/', '', $e->getMessage()) . ', query was: ' . $sql;
            $e = new \Zend_Db_Statement_Exception($message, (int) $e->getCode(), $e);
        }
        $code = $this->code($e);
        if (isset(self::EXCEPTIONS[$code])) {
            $class = self::EXCEPTIONS[$code];
            return new $class($e->getMessage(), 0, $e);
        }
        return in_array($code, self::BROKEN_RULES, true)
            ? new \Zend_Db_Statement_Exception($e->getMessage(), 23000, $e)
            : $e;
    }
}
