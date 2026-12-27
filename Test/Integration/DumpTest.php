<?php
declare(strict_types=1);

namespace Genaker\OracleCompat\Test\Integration;

use Genaker\OracleCompat\Test\Integration\Framework\Dump;

/**
 * The copy of the database for Magento's integration tests
 */
class DumpTest extends OracleTestCase
{
    public function testDataIsPutBack(): void
    {
        $this->createProducts();
        $this->addProducts();
        $this->db->insert(self::TABLE, ['sku' => 'empty', 'name' => '', 'body' => str_repeat('довгий ', 9000)]);
        $rows = $this->all();
        $file = tempnam(sys_get_temp_dir(), 'dump');

        try {
            $dump = new Dump($this->db->getConnection(), $file);
            $dump->store();
            $this->db->delete(self::TABLE, ['sku <> ?' => 'empty']);
            $this->db->insert(self::TABLE, ['sku' => 'new']);
            $this->db->createTable($this->db->newTable('oc_new')->addColumn('id', 'integer'));
            $dump->restore();
        } finally {
            unlink($file);
        }

        $this->assertSame($rows, $this->all());
        $this->assertFalse($this->db->isTableExists('oc_new'));
        $this->db->insert(self::TABLE, ['sku' => 'next']);
        $this->assertGreaterThan((int) max(array_column($rows, 'id')), (int) $this->db->lastInsertId(self::TABLE));
    }

    private function all(): array
    {
        return $this->db->fetchAll($this->from(self::TABLE, ['*'])->order('id'));
    }
}
