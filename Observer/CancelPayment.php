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

namespace YounitedCredit\YounitedPay\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Stdlib\DateTime\DateTime;
use YounitedCredit\YounitedPay\Helper\Config;
use YounitedCredit\YounitedPay\Model\Logger\YounitedLogger;
use YounitedCredit\YounitedPay\Model\Payment\Younited;
use YounitedCredit\YounitedPay\Model\V2\PaymentApi;

/**
 * Cancels the Younited Pay payment when a (not invoiced) order is cancelled in Magento
 *
 * Payments API only: legacy contracts keep their previous behaviour.
 */
class CancelPayment implements ObserverInterface
{
    /**
     * @var PaymentApi
     */
    private $paymentApi;

    /**
     * @var DateTime
     */
    private $date;

    /**
     * @var YounitedLogger
     */
    private $logger;

    /**
     * @param PaymentApi $paymentApi
     * @param DateTime $date
     * @param YounitedLogger $logger
     */
    public function __construct(
        PaymentApi $paymentApi,
        DateTime $date,
        YounitedLogger $logger
    ) {
        $this->paymentApi = $paymentApi;
        $this->date = $date;
        $this->logger = $logger;
    }

    /**
     * Execute method
     *
     * @param Observer $observer
     *
     * @return $this
     * @throws LocalizedException when an accepted payment cannot be cancelled (the order is not cancelled)
     */
    public function execute(Observer $observer)
    {
        /** @var \Magento\Sales\Model\Order $order */
        $order = $observer->getEvent()->getOrder();
        if (!$order || $order->getDisableYounitedCall()) {
            return $this;
        }

        $payment = $order->getPayment();
        if (!$payment || $payment->getMethod() !== Younited::CODE) {
            return $this;
        }

        $informations = $payment->getAdditionalInformation();
        if (!PaymentApi::isV2Payment($informations) || empty($informations['Payment ID'])) {
            return $this;
        }

        $paymentStatus = $informations['Payment Status'] ?? null;
        if (!in_array($paymentStatus, [Config::CREDIT_STATUS_TO_CONFIRME, Config::CREDIT_STATUS_CONFIRMED], true)) {
            // Already cancelled, or executed (a credit memo is needed then)
            return $this;
        }

        $paymentId = (string) $informations['Payment ID'];
        if (!$this->paymentApi->cancel($paymentId, (int) $order->getStoreId())) {
            if ($paymentStatus === Config::CREDIT_STATUS_CONFIRMED) {
                // Accepted payment: Magento and Younited must stay consistent
                throw new LocalizedException(__(
                    'Younited Pay: the payment could not be cancelled, so the order was not cancelled.'
                    . ' Please retry, or cancel the payment from the Younited Pay dashboard.'
                ));
            }
            // Payment never accepted: it expires on Younited's side, the order can be cancelled
            $this->logger->warning('[younited pay] cannot cancel payment of order ' . $order->getIncrementId());
            return $this;
        }

        $informations['Payment Status'] = Config::CREDIT_STATUS_CANCELED;
        $informations['Payment Status updated on'] = $this->date->date();
        $payment->setAdditionalInformation($informations);
        $order->addStatusHistoryComment(__('Younited Pay payment %1 cancelled.', $paymentId))
            ->setIsCustomerNotified(false);

        return $this;
    }
}
