<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\DB\Dialect;

/**
 * Keeps the digits after the point in a calculated column.
 *
 * MySQL gives 0.0000 for IFNULL(price, 0) or SUM(price), because the column has four digits. Oracle gives 0, and for PHP
 * the text "0" is false. So such a value is cast to a number with the digits that MySQL would give.
 */
class DecimalScale
{
    private const TOKENS = '/\s*(?:(?<text>\'(?:[^\']|\'\')*\')|(?<number>\d+(?:\.\d+)?)'
        . '|(?<name>(?:[a-z_][\w$#]*|["`][^"`]+["`])(?:\s*\.\s*(?:[a-z_][\w$#]*|["`][^"`]+["`]))*)|(?<sign>[^\s]))/i';

    /** Functions that give one of their values, or a sum of them */
    private const FUNCTIONS = ['sum', 'min', 'max', 'nvl', 'ifnull', 'coalesce', 'least', 'greatest', 'abs'];

    private array $tokens = [];
    private int $position = 0;

    /** @var callable */
    private $scaleOf;

    /**
     * Cast the value if it has digits after the point
     *
     * @param callable $scaleOf Gives the digits of a column by its name in the query, null if it is not a number
     * @return string|null Null if nothing is to be changed
     */
    public function cast(string $sql, callable $scaleOf): ?string
    {
        if (!preg_match('/[(+*-]|\bcase\b/i', $sql)) {
            return null;
        }
        preg_match_all(self::TOKENS, $sql, $this->tokens, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        $this->position = 0;
        $this->scaleOf = $scaleOf;
        $scale = $this->sum();
        return $scale > 0 && $this->position === count($this->tokens) ? "CAST($sql AS NUMBER(38, $scale))" : null;
    }

    /**
     * Read values with "+" and "-" between them. -1 is a null, which takes the digits of the others.
     */
    private function sum(): ?int
    {
        $scale = $this->product();
        while ($scale !== null && ($this->take('+') || $this->take('-'))) {
            $next = $this->product();
            $scale = $next === null ? null : max($scale, $next);
        }
        return $scale;
    }

    private function product(): ?int
    {
        $scale = $this->value();
        while ($scale !== null && $this->take('*')) {
            $next = $this->value();
            $scale = $next === null ? null : max($scale, 0) + max($next, 0);
        }
        return $scale;
    }

    private function value(): ?int
    {
        $this->take('-');
        if ($this->take('(')) {
            $scale = $this->sum();
            return $this->take(')') ? $scale : null;
        }
        $token = $this->tokens[$this->position] ?? null;
        if ($token === null || $token['text'] !== null || ($token['sign'] ?? null) !== null) {
            return null;
        }
        $this->position++;
        if ($token['number'] !== null) {
            return strlen(explode('.', $token['number'])[1] ?? '');
        }
        $word = strtolower($token['name']);
        if ($word === 'null') {
            return -1;
        }
        if ($word === 'case') {
            return $this->choice();
        }
        if (!$this->take('(')) {
            return ($this->scaleOf)($token['name']);
        }
        if (!in_array($word, self::FUNCTIONS, true)) {
            return null;
        }
        do {
            $next = $this->sum();
            $scale = $next === null ? null : max($scale ?? -1, $next);
        } while ($scale !== null && $this->take(','));
        return $this->take(')') ? $scale : null;
    }

    /**
     * Read the values of CASE, the conditions do not matter
     */
    private function choice(): ?int
    {
        $scale = -1;
        while (!$this->take('end')) {
            if (!$this->take('else') && !$this->skipCondition()) {
                return null;
            }
            $next = $this->sum();
            if ($next === null) {
                return null;
            }
            $scale = max($scale, $next);
        }
        return $scale;
    }

    /**
     * Go to the place after THEN
     */
    private function skipCondition(): bool
    {
        for ($depth = 0, $count = count($this->tokens); $this->position < $count;) {
            if ($depth === 0 && $this->take('then')) {
                return true;
            }
            $word = strtolower($this->tokens[$this->position++]['name'] ?? '');
            $depth += $word === 'case' ? 1 : ($word === 'end' ? -1 : 0);
        }
        return false;
    }

    /**
     * Go on if the next word or sign is this one
     */
    private function take(string $expected): bool
    {
        $token = $this->tokens[$this->position] ?? null;
        $is = $token !== null && strtolower($token['name'] ?? $token['sign'] ?? '') === $expected;
        $this->position += (int) $is;
        return $is;
    }
}
