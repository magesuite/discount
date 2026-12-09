<?php

declare(strict_types=1);

namespace MageSuite\Discount\Model\Container;

class ProductPriceData
{
    protected array $loadedProductIds = [];

    protected array $loadedProductIdsByContext = [];

    /**
     * @var array - multidimensional array used to store catalogrule_product_price table data in easily-accessible form.
     * [
     *   (int) product_id => [
     *     (int) website_id => [
     *       (int) customer_group_id => [
     *         (string) rule_date => value,
     *       ],
     *     ],
     *   ],
     * ]
     */
    protected array $rulePriceData = [];

    public function __construct(
        protected \MageSuite\Discount\Model\ResourceModel\GetRulePrices $tableDataProvider
    ) {
    }

    public function initProducts(array $productIds): void
    {
        $notLoadedProductIds = $this->getNotLoadedProductIds($productIds);

        if (empty($notLoadedProductIds)) {
            return;
        }

        foreach ($this->tableDataProvider->getRulePrices($notLoadedProductIds) as $item) {
            $this->rulePriceData[$item['product_id']][$item['website_id']][$item['customer_group_id']][$item['rule_date']] = $item['rule_price'];
        }

        foreach ($notLoadedProductIds as $productId) {
            $this->loadedProductIds[$productId] = true;
        }
    }

    public function initProductsForContext(array $productIds, \Magento\Framework\DataObject $context): void
    {
        $ruleDate = $context->getData('date')->format('Y-m-d');
        $websiteId = (int)$context->getData('website_id');
        $customerGroupId = (int)$context->getData('customer_group_id');
        $contextKey = $this->getContextKey($ruleDate, $websiteId, $customerGroupId);
        $notLoadedProductIds = array_values(array_filter($this->getNotLoadedProductIds($productIds), fn (int $productId): bool => !isset($this->loadedProductIdsByContext[$contextKey][$productId])));

        if (empty($notLoadedProductIds)) {
            return;
        }

        foreach ($this->tableDataProvider->getRulePricesForContext($notLoadedProductIds, $context) as $productId => $rulePrice) {
            $this->rulePriceData[$productId][$websiteId][$customerGroupId][$ruleDate] = $rulePrice;
        }

        foreach ($notLoadedProductIds as $productId) {
            $this->loadedProductIdsByContext[$contextKey][$productId] = true;
        }
    }

    // phpcs:ignore
    public function getRulePrices(\DateTimeInterface $date, int $websiteId, int $customerGroupId, array $productIds): array
    {
        $ruleDate = $date->format('Y-m-d');
        $contextKey = $this->getContextKey($ruleDate, $websiteId, $customerGroupId);
        $result = [];

        foreach ($productIds as $productId) {
            $isLoaded = $this->isProductLoaded((int)$productId) || isset($this->loadedProductIdsByContext[$contextKey][(int)$productId]);
            $rulePrice = $this->rulePriceData[$productId][$websiteId][$customerGroupId][$ruleDate] ?? ($isLoaded ? false : null);

            if (isset($rulePrice)) {
                $result[$productId] = $rulePrice;
            }
        }

        return $result;
    }

    protected function getNotLoadedProductIds(array $productIds): array
    {
        $notLoadedProductIds = [];

        foreach ($productIds as $productId) {
            $productId = (int)$productId;

            if (!$this->isProductLoaded($productId)) {
                $notLoadedProductIds[$productId] = $productId;
            }
        }

        return array_values($notLoadedProductIds);
    }

    protected function getContextKey(string $ruleDate, int $websiteId, int $customerGroupId): string
    {
        return sprintf('%s_%d_%d', $ruleDate, $websiteId, $customerGroupId);
    }

    protected function isProductLoaded(int $productId): bool
    {
        return isset($this->loadedProductIds[$productId]);
    }
}
