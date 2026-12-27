<?php

declare(strict_types=1);

namespace Genaker\OracleCompat\Compat\Catalog;

use Magento\Catalog\Model\ResourceModel\Product;
use Genaker\OracleCompat\DB\Adapter\Pdo\Oracle;

/**
 * MySQL ignores spaces at the end of a text when it compares, so "sku " finds the product "sku". Stored SKUs never end
 * with a space: Magento trims them when it saves a product.
 */
class IgnoreTrailingSpacesInSku
{
    /**
     * Find a product also when the SKU ends with spaces, as MySQL does
     *
     * @param Product $subject
     * @param mixed $sku
     * @return array
     */
    public function beforeGetIdBySku(Product $subject, $sku): array
    {
        return [$subject->getConnection() instanceof Oracle ? rtrim((string) $sku, ' ') : $sku];
    }
}
