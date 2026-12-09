<?php

declare(strict_types=1);

namespace MageSuite\Discount\Helper;

class Discount extends \Magento\Framework\App\Helper\AbstractHelper
{
    /**
     * @var array<string, array<string, int>> Product Sku => salePercentage
     */
    protected array $cachedSalePercentage;

    protected array $configurableDiscountsByProduct = [];

    public function __construct(
        \Magento\Framework\App\Helper\Context $context,
        protected \MageSuite\Discount\Model\Command\GetSalePercentage $getSalePercentage,
        protected \MageSuite\Discount\Helper\Configuration $configuration,
        protected \MageSuite\Discount\Model\Command\GetMaxPriceForConfigurableProduct $getMaxPriceForConfigurableProduct,
        protected \MageSuite\Discount\Model\Container\ProductPriceData $container,
        protected \MageSuite\Discount\Model\AddChildrenWithPricesToLoadedItems $addChildrenWithPricesToLoadedItems,
        protected \MageSuite\Discount\Model\Command\GetCurrentRulePriceContext $getCurrentRulePriceContext
    ) {
        parent::__construct($context);
    }

    public function isOnSale(\Magento\Catalog\Api\Data\ProductInterface $product, ?float $finalPrice = null): bool
    {
        $salePercentage = $this->getCachedSalePercentage($product->getSku(), $finalPrice) ?? $this->getSalePercentage->execute($product, $finalPrice);

        if ($salePercentage !== null) {
            $this->setCachedSalePercentage($product->getSku(), $finalPrice, $salePercentage);
        }

        return $salePercentage > 0;
    }

    public function getSalePercentage(\Magento\Catalog\Api\Data\ProductInterface $product, ?float $finalPrice = null, bool $isOutOfStock = false): int
    {
        if (
            $product->getTypeId() === \Magento\ConfigurableProduct\Model\Product\Type\Configurable::TYPE_CODE
            && $this->configuration->getSalePercentageCalculationType() === \MageSuite\Discount\Model\Config\Source\CalculationType::CALCULATION_TYPE_BIGGEST_DIFFERENCE_BETWEEN_SAME_SIMPLE_SPEICAL_AND_REGULAR_PRICE
            && !$isOutOfStock
        ) {
            return $this->getBiggestConfigurationSalePercentage($product);
        }

        if (
            $product->getTypeId() === \Magento\GroupedProduct\Model\Product\Type\Grouped::TYPE_CODE
            && $this->configuration->showBiggestGroupedChildrenDiscount()
            && !$isOutOfStock
        ) {
            return $this->getBiggestSalePercentageFromChildrenOfGroupedProduct($product, $finalPrice);
        }

        $salePercentage = $this->getCachedSalePercentage($product->getSku(), $finalPrice) ?? $this->getSalePercentage->execute($product, $finalPrice);

        if ($salePercentage !== null) {
            $this->setCachedSalePercentage($product->getSku(), $finalPrice, $salePercentage);
        }

        if ((int)$salePercentage >= $this->configuration->getMinimalSalePercentage()) {
            return $salePercentage;
        }

        return 0;
    }

    public function getConfigurableDiscounts(\Magento\Catalog\Api\Data\ProductInterface $product): array
    {
        if ($product->getTypeId() != \Magento\ConfigurableProduct\Model\Product\Type\Configurable::TYPE_CODE) {
            return [];
        }

        $productKey = sprintf('%d_%d', $product->getId(), $product->getStoreId());

        if (!isset($this->configurableDiscountsByProduct[$productKey])) {
            $this->configurableDiscountsByProduct[$productKey] = $this->calculateConfigurableDiscounts($product);
        }

        return $this->configurableDiscountsByProduct[$productKey];
    }

    protected function preloadRulePrices(array $productIds): void
    {
        if (!$this->configuration->isRulePricesPreloadEnabled()) {
            $this->container->initProducts($productIds);

            return;
        }

        $context = $this->getCurrentRulePriceContext->execute();

        if ($context === null) {
            return;
        }

        $this->container->initProductsForContext($productIds, $context);
    }

    protected function calculateConfigurableDiscounts(\Magento\Catalog\Api\Data\ProductInterface $product): array
    {
        $childrenProducts = $this->getChildrenProducts($product);

        $productIds = array_map(function ($product) {
            return (int)$product->getId();
        }, $childrenProducts);

        $this->preloadRulePrices($productIds);

        $configurableDiscounts = [];
        $maxConfigurablePrice = $this->getMaxPriceForConfigurableProduct->execute($product);

        foreach ($childrenProducts as $childProduct) {
            $configurableDiscounts[$childProduct->getId()] = $this->getConfigurableChildProductDiscount($maxConfigurablePrice, $childProduct);
        }

        if (empty($configurableDiscounts)) {
            $configurableDiscounts[$product->getId()] = $this->getSalePercentage($product, null, true);
        }

        return $configurableDiscounts;
    }

    protected function getChildrenProducts(\Magento\Catalog\Api\Data\ProductInterface $product): array
    {
        if ($product->getData('origins_from_collection') instanceof \Magento\Eav\Model\Entity\Collection\AbstractCollection) {
            $this->addChildrenWithPricesToLoadedItems->execute($product->getData('origins_from_collection'));
        }

        if (empty($product->getChildrenWithPrices())) {
            $this->addChildrenWithPricesToLoadedItems->addChildrenWithPricesToProducts([$product]);
        }

        $childrenProducts = $product->getChildrenWithPrices();

        if (!empty($childrenProducts)) {
            return $childrenProducts;
        }

        return $this->getEnabledProducts($product->getTypeInstance()->getUsedProducts($product));
    }

    protected function getEnabledProducts(array $products): array
    {
        return array_values(array_filter($products, function ($product) {
            return (int)$product->getStatus() === \Magento\Catalog\Model\Product\Attribute\Source\Status::STATUS_ENABLED;
        }));
    }

    protected function getConfigurableChildProductDiscount(?float $maxConfigurablePrice, \Magento\Catalog\Api\Data\ProductInterface $childProduct): ?int
    {
        //ensure product has correct prices for configurable item
        $childProductPrice = $childProduct->getData('final_price') ?? $childProduct->getFinalPrice();
        if ($childProductPrice === null) {
            $childProductPrice = $childProduct->getPriceInfo()
                ->getPrice(\Magento\Catalog\Pricing\Price\FinalPrice::PRICE_CODE)
                ->getAmount()
                ->getValue();
        }

        if ($this->configuration->getSalePercentageCalculationType() === \MageSuite\Discount\Model\Config\Source\CalculationType::CALCULATION_TYPE_CHEAPEST_SIMPLE_TO_MOST_EXPENSIVE_REGULAR) {
            $childProduct->setData('price', $maxConfigurablePrice);
        }

        $childProduct->setData('final_price', $childProductPrice);

        return $this->getSalePercentage($childProduct);
    }

    protected function getCachedSalePercentage(string $productSku, ?float $finalPrice): ?int
    {
        if (!isset($this->cachedSalePercentage[$productSku])) {
            return null;
        }

        if ($finalPrice) {
            return $this->cachedSalePercentage[$productSku][(string)$finalPrice] ?? null;
        }

        return $this->cachedSalePercentage[$productSku]['default'] ?? null;
    }

    protected function setCachedSalePercentage(string $productSku, ?float $finalPrice, int $salePercentage): void
    {
        if ($finalPrice) {
            $this->cachedSalePercentage[$productSku][(string)$finalPrice] = $salePercentage;
        } else {
            $this->cachedSalePercentage[$productSku]['default'] = $salePercentage;
        }
    }

    protected function getBiggestConfigurationSalePercentage(\Magento\Catalog\Api\Data\ProductInterface $product): int
    {
        $discounts = $this->getConfigurableDiscounts($product);

        if (!empty($discounts)) {
            return max($discounts);
        }

        return 0;
    }

    protected function getBiggestSalePercentageFromChildrenOfGroupedProduct(\Magento\Catalog\Api\Data\ProductInterface $product, ?float $finalPrice = null): int
    {
        $salePercentage = 0;
        $associatedProducts = $product->getTypeInstance()->getAssociatedProducts($product);

        foreach ($associatedProducts as $associatedProduct) {
            $childrenSalePercentage = $this->getCachedSalePercentage($associatedProduct->getSku(), $finalPrice) ?? $this->getSalePercentage->execute($associatedProduct, $finalPrice);
            if ($childrenSalePercentage > $salePercentage) {
                $salePercentage = $childrenSalePercentage;
            }
        }

        if ((int)$salePercentage >= $this->configuration->getMinimalSalePercentage()) {
            return $salePercentage;
        }

        return 0;
    }
}
