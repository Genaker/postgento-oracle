<?php

declare(strict_types=1);

// phpcs:disable Generic.Files.LineLength -- patterns and SQL are easier to read in one line

namespace Genaker\OracleCompat\Compat\Setup;

use Magento\Framework\Setup\Declaration\Schema\Diff\Diff;
use Magento\Framework\Setup\Declaration\Schema\Diff\TableDiff;
use Magento\Framework\Setup\Declaration\Schema\Dto\ElementInterface;
use Magento\Framework\Setup\Declaration\Schema\Dto\Table;
use Genaker\OracleCompat\DB\Engine;
use Genaker\OracleCompat\DB\Setup\DeclaredNames;

/**
 * Lets the schema diff match Oracle indexes and constraints with their declaration.
 */
class UseDeclaredNames
{
    /**
     * @param Engine $engine
     * @param DeclaredNames $declaredNames
     */
    public function __construct(
        private readonly Engine $engine,
        private readonly DeclaredNames $declaredNames
    ) {
    }

    /**
     * Give existing indexes and keys their declared names before the comparison
     *
     * @param TableDiff $subject
     * @param ElementInterface $declaredTable
     * @param ElementInterface $generatedTable
     * @param Diff $diff
     * @return array
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function beforeDiff(
        TableDiff $subject,
        ElementInterface $declaredTable,
        ElementInterface $generatedTable,
        Diff $diff
    ): array {
        if ($declaredTable instanceof Table && $generatedTable instanceof Table && $this->engine->isOracle()) {
            $generatedTable = $this->declaredNames->apply($declaredTable, $generatedTable);
        }
        return [$declaredTable, $generatedTable, $diff];
    }
}
