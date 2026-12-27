<?php

declare(strict_types=1);

namespace Genaker\OracleCompat\Test\Unit\Compat\Catalog;

use Genaker\OracleCompat\Compat\Catalog\IgnoreTrailingSpacesInSku;
use Genaker\OracleCompat\DB\Adapter\Pdo\Oracle;
use Magento\Catalog\Model\ResourceModel\Product;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class IgnoreTrailingSpacesInSkuTest extends TestCase
{
    #[TestWith([Oracle::class, 'simple ', 'simple'])]
    #[TestWith([Oracle::class, ' simple', ' simple'])]
    #[TestWith([Mysql::class, 'simple ', 'simple '])]
    public function testSpacesAtTheEndAreLeftOutOnlyOnOracle(string $adapter, string $asked, string $expected): void
    {
        $products = $this->createStub(Product::class);
        $products->method('getConnection')->willReturn($this->createStub($adapter));
        $this->assertSame([$expected], (new IgnoreTrailingSpacesInSku())->beforeGetIdBySku($products, $asked));
    }
}
