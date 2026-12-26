<?php

declare(strict_types=1);

// phpcs:disable Generic.Files.LineLength -- patterns and SQL are easier to read in one line

namespace Genaker\OracleCompat\DB\Setup;

use Magento\Framework\Setup\Declaration\Schema\Dto\Constraint;
use Magento\Framework\Setup\Declaration\Schema\Dto\Constraints\Internal;
use Magento\Framework\Setup\Declaration\Schema\Dto\Constraints\Reference;
use Magento\Framework\Setup\Declaration\Schema\Dto\Index;
use Magento\Framework\Setup\Declaration\Schema\Dto\Table;

/**
 * Gives existing indexes and constraints the names they have in db_schema.xml.
 *
 * Oracle gives the names back in capitals, and an indexer that swaps tables changes them. An element is recognised by
 * its name first, then by its type and columns. Elements that match nothing keep their name, so they can be dropped.
 */
class DeclaredNames
{
    private const FULLTEXT = 'fulltext';

    /**
     * Get the existing table with the declared names
     *
     * @param Table $declared
     * @param Table $existing
     * @return Table
     */
    public function apply(Table $declared, Table $existing): Table
    {
        return new Table(
            $existing->getName(),
            $existing->getType(),
            $existing->getNameWithoutPrefix(),
            $existing->getResource(),
            $existing->getEngine(),
            $existing->getCharset(),
            $existing->getCollation(),
            (string) $existing->getOnCreate(),
            $existing->getComment(),
            $existing->getColumns(),
            $this->match($existing->getName(), $declared->getIndexes(), $existing->getIndexes()),
            $this->match($existing->getName(), $declared->getConstraints(), $existing->getConstraints())
        );
    }

    /**
     * Match the existing elements with the declared ones
     *
     * @param string $table
     * @param Index[]|Constraint[] $declared
     * @param Index[]|Constraint[] $existing
     * @return Index[]|Constraint[]
     */
    private function match(string $table, array $declared, array $existing): array
    {
        $result = [];
        $left = $existing;
        $pending = [];
        foreach ($declared as $element) {
            $key = $this->find($left, fn ($item, $name) => $this->signature($item) === $this->signature($element)
                && strcasecmp($name, $element->getName()) === 0);
            if ($key === null) {
                $pending[] = $element;
                continue;
            }
            $result[$element->getName()] = $this->rename($left[$key], $element);
            unset($left[$key]);
        }
        foreach ($pending as $element) {
            $key = $this->find($left, fn ($item) => $this->signature($item) === $this->signature($element));
            if ($key !== null) {
                $result[$element->getName()] = $this->rename($left[$key], $element);
                unset($left[$key]);
            }
        }
        return $result + $left;
    }

    /**
     * Find an element
     *
     * @param array $elements
     * @param callable $matches
     * @return int|string|null
     */
    private function find(array $elements, callable $matches): int|string|null
    {
        foreach ($elements as $key => $element) {
            if ($matches($element, $element->getName())) {
                return $key;
            }
        }
        return null;
    }

    /**
     * Get what an index or a key consists of
     *
     * @param Index|Constraint $element
     * @return array
     */
    private function signature(Index|Constraint $element): array
    {
        if ($element instanceof Reference) {
            return [
                'foreign',
                $element->getColumn()->getName(),
                $element->getReferenceTable()->getName(),
                $element->getReferenceColumn()->getName(),
                strtoupper($element->getOnDelete()),
            ];
        }
        $isFulltext = $element instanceof Index && $element->getIndexType() === self::FULLTEXT;
        return [$element->getType(), $isFulltext, ...array_values($element->getColumnNames())];
    }

    /**
     * Get the element with its declared name
     *
     * @param Index|Constraint $element
     * @param Index|Constraint $declared
     * @return Index|Constraint
     */
    private function rename(Index|Constraint $element, Index|Constraint $declared): Index|Constraint
    {
        $name = $declared->getName();
        $short = $declared->getNameWithoutPrefix();
        return match (true) {
            $element instanceof Index => new Index(
                $name,
                $element->getType(),
                $element->getTable(),
                $element->getColumns(),
                $element->getIndexType(),
                $short
            ),
            $element instanceof Reference => new Reference(
                $name,
                $element->getType(),
                $element->getTable(),
                $short,
                $element->getColumn(),
                $element->getReferenceTable(),
                $element->getReferenceColumn(),
                $declared->getOnDelete()
            ),
            $element instanceof Internal => new Internal(
                $name,
                $element->getType(),
                $element->getTable(),
                $short,
                $element->getColumns()
            ),
            default => $element,
        };
    }
}
