<?php
/**
 * Copyright since 2022 Younited Credit
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Academic Free License (AFL 3.0)
 * that is bundled with this package in the file LICENSE.md.
 * It is also available through the world-wide-web at this URL:
 * https://opensource.org/licenses/AFL-3.0
 * If you did not receive a copy of the license and are unable to
 * obtain it through the world-wide-web, please send an email
 * to tech@202-ecommerce.com so we can send you a copy immediately.
 *
 * @author     202 ecommerce <tech@202-ecommerce.com>
 * @copyright 2022 Younited Credit
 * @license   https://opensource.org/licenses/AFL-3.0  Academic Free License (AFL 3.0)
 */

namespace YounitedCredit\YounitedPay\Cron;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory;
use YounitedCredit\YounitedPay\Helper\Config;
use YounitedCredit\YounitedPay\Model\Logger\YounitedLogger;
use YounitedCredit\YounitedPay\Model\Payment\Younited;
use YounitedCredit\YounitedPay\Observer\ValidateCredit;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Retries the contract confirmation / activation of orders whose last attempt failed
 */
class SynchronizeContracts
{
    /**
     * Orders handled per run
     */
    private const BATCH_SIZE = 50;

    /**
     * Only orders updated in this period (days) are retried
     */
    private const LOOKBACK_DAYS = 30;

    /**
     * Orders updated less than this many minutes ago are left to the after-save observer
     */
    private const GRACE_MINUTES = 10;

    /**
     * An order still not synchronised after this many hours is reported as critical
     */
    private const ALERT_HOURS = 24;

    /**
     * @var CollectionFactory
     */
    private $orderCollectionFactory;

    /**
     * @var ValidateCredit
     */
    private $validateCredit;

    /**
     * @var YounitedLogger
     */
    private $logger;

    /**
     * @var ScopeConfigInterface
     */
    private $scopeConfig;

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @param CollectionFactory $orderCollectionFactory
     * @param ValidateCredit $validateCredit
     * @param YounitedLogger $logger
     * @param ScopeConfigInterface $scopeConfig
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        CollectionFactory $orderCollectionFactory,
        ValidateCredit $validateCredit,
        YounitedLogger $logger,
        ScopeConfigInterface $scopeConfig,
        StoreManagerInterface $storeManager
    ) {
        $this->orderCollectionFactory = $orderCollectionFactory;
        $this->validateCredit = $validateCredit;
        $this->logger = $logger;
        $this->scopeConfig = $scopeConfig;
        $this->storeManager = $storeManager;
    }

    /**
     * Cron entry point
     *
     * @return void
     */
    public function execute()
    {
        $now = time();
        $collection = $this->orderCollectionFactory->create();
        $connection = $collection->getConnection();
        $collection->getSelect()
            ->join(
                ['younited_payment' => $collection->getTable('sales_order_payment')],
                'younited_payment.parent_id = main_table.entity_id',
                []
            )
            ->where('younited_payment.method = ?', Younited::CODE);

        // To confirm: processing orders still "To confirme". To activate: "Confirmed" orders in a trigger status.
        $conditions = [
            '(' . $connection->quoteInto('younited_payment.additional_information LIKE ?', $this->statusPattern(
                Config::CREDIT_STATUS_TO_CONFIRME
            )) . ' AND ' . $connection->quoteInto('main_table.state = ?', Order::STATE_PROCESSING) . ')',
        ];
        $triggerStatuses = $this->getTriggerStatuses();
        if (!empty($triggerStatuses)) {
            $conditions[] = '(' . $connection->quoteInto('younited_payment.additional_information LIKE ?', $this->statusPattern(
                Config::CREDIT_STATUS_CONFIRMED
            )) . ' AND ' . $connection->quoteInto('main_table.status IN (?)', $triggerStatuses) . ')';
        }
        $collection->getSelect()->where(implode(' OR ', $conditions));

        $collection
            ->addFieldToFilter('main_table.updated_at', [
                'gteq' => gmdate('Y-m-d H:i:s', $now - self::LOOKBACK_DAYS * 86400),
            ])
            ->addFieldToFilter('main_table.updated_at', [
                'lteq' => gmdate('Y-m-d H:i:s', $now - self::GRACE_MINUTES * 60),
            ])
            ->setPageSize(self::BATCH_SIZE);
        // Random order: orders failing repeatedly cannot starve the others
        $collection->getSelect()->order(new \Zend_Db_Expr('RAND()'));

        /** @var Order $order */
        foreach ($collection as $order) {
            try {
                $synchronized = $this->validateCredit->synchronize($order);
            } catch (\Exception $e) {
                $this->logger->critical(
                    '[younited pay] contract synchronisation error for order ' . $order->getIncrementId(),
                    ['exception' => $e]
                );
                $synchronized = false;
            }

            if (!$synchronized
                && strtotime((string) $order->getUpdatedAt() . ' UTC') < $now - self::ALERT_HOURS * 3600
            ) {
                $this->logger->critical(
                    '[younited pay] contract of order ' . $order->getIncrementId()
                    . ' still not confirmed / activated, please check it in the Younited Pay back office'
                );
            }
        }
    }

    /**
     * Order statuses that trigger the contract activation, all stores together
     *
     * @return string[]
     */
    private function getTriggerStatuses()
    {
        $statuses = [];
        foreach ($this->storeManager->getStores() as $store) {
            $value = (string) $this->scopeConfig->getValue(
                Config::XML_PATH_TRIGGER_STATUS,
                ScopeInterface::SCOPE_STORE,
                $store->getId()
            );
            $statuses = array_merge($statuses, array_filter(array_map('trim', explode(',', $value))));
        }

        return array_values(array_unique($statuses));
    }

    /**
     * LIKE pattern matching a contract status in the serialized additional information
     *
     * @param string $status
     *
     * @return string
     */
    private function statusPattern(string $status)
    {
        return '%"Payment Status":"' . $status . '"%';
    }
}
