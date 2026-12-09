<?php

declare(strict_types=1);

namespace MageSuite\Discount\Model\ResourceModel;

class GetRulePrices
{
    public function __construct(
        protected \Magento\Framework\App\ResourceConnection $resource
    ) {
    }

    /**
     * @see \Magento\CatalogRule\Model\ResourceModel\Rule::getRulePrices
     */
    public function getRulePrices(array $productIds): array
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from(
                $this->resource->getTableName('catalogrule_product_price'),
                ['product_id', 'rule_date', 'website_id', 'customer_group_id', 'rule_price']
            )
            ->where('product_id IN(?)', $productIds, \Zend_Db::INT_TYPE);

        return $connection->fetchAll($select);
    }

    public function getRulePricesForContext(array $productIds, \Magento\Framework\DataObject $context): array
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from($this->resource->getTableName('catalogrule_product_price'), ['product_id', 'rule_price'])
            ->where('rule_date = ?', $context->getData('date')->format('Y-m-d'))
            ->where('website_id = ?', (int)$context->getData('website_id'))
            ->where('customer_group_id = ?', (int)$context->getData('customer_group_id'))
            ->where('product_id IN(?)', $productIds, \Zend_Db::INT_TYPE);

        return $connection->fetchPairs($select);
    }
}
