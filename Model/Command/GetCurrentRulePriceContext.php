<?php

declare(strict_types=1);

namespace MageSuite\Discount\Model\Command;

class GetCurrentRulePriceContext
{
    public function __construct(
        protected \Magento\Store\Model\StoreManagerInterface $storeManager,
        protected \Magento\Framework\Stdlib\DateTime\TimezoneInterface $timezone,
        protected \Magento\Customer\Model\Session $customerSession,
        protected \Magento\Framework\DataObjectFactory $dataObjectFactory,
        protected \Psr\Log\LoggerInterface $logger
    ) {
    }

    public function execute(): ?\Magento\Framework\DataObject
    {
        try {
            $store = $this->storeManager->getStore();
        } catch (\Magento\Framework\Exception\NoSuchEntityException $exception) {
            $this->logger->error(sprintf('Unable to resolve the store for the catalog rule price context: %s', $exception->getMessage()), ['exception' => $exception]);

            return null;
        }

        return $this->dataObjectFactory->create(['data' => [
            'date' => $this->timezone->scopeDate($store->getId()),
            'website_id' => (int)$store->getWebsiteId(),
            'customer_group_id' => (int)$this->customerSession->getCustomerGroupId(),
        ]]);
    }
}
