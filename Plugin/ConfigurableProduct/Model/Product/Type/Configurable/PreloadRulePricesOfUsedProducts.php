<?php

declare(strict_types=1);

namespace MageSuite\Discount\Plugin\ConfigurableProduct\Model\Product\Type\Configurable;

class PreloadRulePricesOfUsedProducts
{
    protected const string PRODUCT_VIEW_ACTION_NAME = 'catalog_product_view';

    public function __construct(
        protected \MageSuite\Discount\Model\Container\ProductPriceData $container,
        protected \Magento\Framework\App\Request\Http $request,
        protected \MageSuite\Discount\Model\Command\GetCurrentRulePriceContext $getCurrentRulePriceContext,
        protected \MageSuite\Discount\Helper\Configuration $configuration
    ) {
    }

    public function afterGetUsedProducts(\Magento\ConfigurableProduct\Model\Product\Type\Configurable $subject, array $result, \Magento\Catalog\Api\Data\ProductInterface $product): array
    {
        if (!$this->shouldPreloadRulePrices($result, $product)) {
            return $result;
        }

        $context = $this->getCurrentRulePriceContext->execute();

        if ($context === null) {
            return $result;
        }

        $productIds = array_map(fn (\Magento\Catalog\Api\Data\ProductInterface $usedProduct): int => (int)$usedProduct->getId(), $result);
        $this->container->initProductsForContext($productIds, $context);

        return $result;
    }

    protected function shouldPreloadRulePrices(array $usedProducts, \Magento\Catalog\Api\Data\ProductInterface $product): bool
    {
        return $this->configuration->isRulePricesPreloadEnabled() && count($usedProducts) > 1 && $this->isViewedProduct($product);
    }

    protected function isViewedProduct(\Magento\Catalog\Api\Data\ProductInterface $product): bool
    {
        return $this->request->getFullActionName() === self::PRODUCT_VIEW_ACTION_NAME && (int)$this->request->getParam('id') === (int)$product->getId();
    }
}
