<?php

declare(strict_types=1);

namespace Genaker\OracleCompat\Test\Unit\Console;

use Magento\Framework\Indexer\ConfigInterface;
use Genaker\OracleCompat\Console\Command\MigrateCommand;
use Genaker\OracleCompat\Migration\Migrator;
use Genaker\OracleCompat\Migration\MysqlSource;
use Genaker\OracleCompat\Migration\OldStore;
use Genaker\OracleCompat\Migration\OracleTarget;
use Genaker\OracleCompat\Migration\Plan;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

class MigrateCommandTest extends TestCase
{
    /**
     * With both, the database of env.php was copied and --dbname was left unused without a word.
     */
    public function testAFolderAndADatabaseNameAreNotTakenTogether(): void
    {
        $oldStore = $this->createMock(OldStore::class);
        $oldStore->expects($this->never())->method('read');
        $source = $this->createMock(MysqlSource::class);
        $source->expects($this->never())->method('connect');
        $migrator = $this->createMock(Migrator::class);
        $migrator->expects($this->never())->method('run');
        $target = $this->createMock(OracleTarget::class);
        $target->method('isOracle')->willReturn(true);
        $command = new MigrateCommand(
            $oldStore,
            $source,
            $target,
            $migrator,
            $this->createMock(ConfigInterface::class)
        );

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Give --from, or --dbname and --user, not both');
        (new CommandTester($command))->execute(['--from' => '/old/store', '--dbname' => 'other', '--yes' => true]);
    }

    /**
     * After an error the table of the stores is empty, and Magento cannot read its indexers then.
     */
    public function testIndexersAreReadAfterTheCopy(): void
    {
        $isCopied = false;
        $source = $this->createMock(MysqlSource::class);
        $source->method('scheduledViews')->willReturn(['prices']);
        $migrator = $this->createMock(Migrator::class);
        $migrator->method('plan')->willReturn(new Plan());
        $migrator->method('run')->willReturnCallback(static function () use (&$isCopied): array {
            $isCopied = true;
            return ['rows' => 1, 'tables' => 1, 'warnings' => []];
        });
        $target = $this->createMock(OracleTarget::class);
        $target->method('isOracle')->willReturn(true);
        $indexers = $this->createMock(ConfigInterface::class);
        $indexers->method('getIndexers')->willReturnCallback(static function () use (&$isCopied): array {
            self::assertTrue($isCopied);
            return [['indexer_id' => 'price_index', 'view_id' => 'prices'], ['indexer_id' => 'other', 'view_id' => 'other']];
        });
        $oldStore = $this->createMock(OldStore::class);
        $oldStore->method('read')->willReturn(['connection' => [], 'prefix' => '', 'problems' => []]);
        $tester = new CommandTester(new MigrateCommand($oldStore, $source, $target, $migrator, $indexers));

        self::assertSame(0, $tester->execute(['--from' => '/old/store', '--yes' => true]));
        self::assertStringContainsString("indexer:set-mode schedule price_index\n", $tester->getDisplay());
    }
}
