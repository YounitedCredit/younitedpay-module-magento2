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

use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\DataObject;
use Magento\Framework\Event\Observer;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Sales\Api\CreditmemoRepositoryInterface;
use Magento\Sales\Api\Data\OrderPaymentInterface;
use YounitedCredit\YounitedPay\Model\Logger\YounitedLogger;
use YounitedCredit\YounitedPay\Helper\Config;
use YounitedCredit\YounitedPay\Helper\Maturity;
use YounitedCredit\YounitedPay\Helper\YounitedClient;
use YounitedCredit\YounitedPay\Observer\RequestHandler;
use YounitedCredit\YounitedPay\Model\V2\PaymentApi;
use YounitedPaySDK\Model\CancelContract;
use YounitedPaySDK\Model\WithdrawContract;
use YounitedPaySDK\Request\CancelContractRequest;
use YounitedPaySDK\Request\WithdrawContractRequest;

class WithdrawCredit extends RequestHandler
{
    /**
     * @var CreditmemoRepositoryInterface
     */
    protected $creditmemoRepository;

    /**
     * @var SearchCriteriaBuilder
     */
    protected $searchCriteriaBuilder;

    /**
     * @var PaymentApi
     */
    private $paymentApi;

    /**
     * WithdrawCredit constructor.
     *
     * @param Maturity $maturityHelper
     * @param CreditmemoRepositoryInterface $creditmemoRepository
     * @param SearchCriteriaBuilder $searchCriteriaBuilder
     * @param ScopeConfigInterface $scopeConfig
     * @param DateTime $date
     * @param ManagerInterface $messageManager
     * @param YounitedLogger $logger
     * @param YounitedClient $client
     * @param PaymentApi $paymentApi
     */
    public function __construct(
        Maturity $maturityHelper,
        CreditmemoRepositoryInterface $creditmemoRepository,
        SearchCriteriaBuilder $searchCriteriaBuilder,
        ScopeConfigInterface $scopeConfig,
        DateTime $date,
        ManagerInterface $messageManager,
        YounitedLogger $logger,
        YounitedClient $client,
        PaymentApi $paymentApi
    ) {
        parent::__construct($maturityHelper, $date, $messageManager, $logger, $client);
        $this->paymentApi = $paymentApi;

        $this->creditmemoRepository = $creditmemoRepository;
        $this->searchCriteriaBuilder = $searchCriteriaBuilder;
    }

    /**
     * Execute method
     *
     * @param Observer $observer
     */
    public function execute(Observer $observer)
    {
        /** @var \Magento\Sales\Model\Order\Creditmemo $creditmemo */
        $creditmemo = $observer->getEvent()->getCreditmemo();

        // Check only new credit memo
        if ($creditmemo->getIncrementId() !== null) {
            return $this;
        }

        $order = $creditmemo->getOrder();
        $payment = $order->getPayment();

        // Check only younited credit orders
        if (!$payment instanceof DataObject && !$payment instanceof OrderPaymentInterface) {
            return $this;
        }
        if ($payment->getMethod() != "younited") {
            return $this;
        }

        $informations = $payment->getAdditionalInformation();
        $paymentStatus = $informations['Payment Status'] ?? null;
        if (empty($informations['Payment ID']) || $paymentStatus === null) {
            // No Younited contract was initialised for this order: nothing to update
            return $this;
        }
        $orderTotal = (float)$order->getGrandTotal();
        $refundTotal = $creditmemo->getGrandTotal();
        $status = false;

        $searchCriteria = $this->searchCriteriaBuilder->addFilter('order_id', $order->getId())->create();
        $creditmemos = $this->creditmemoRepository->getList($searchCriteria);
        $creditmemoRecords = $creditmemos->getItems();

        foreach ($creditmemoRecords as $memo) {
            $refundTotal += (float)$memo->getGrandTotal();
        }

        if (PaymentApi::isV2Payment($informations)) {
            $this->updatePayment($creditmemo, $informations, (float) $refundTotal, $orderTotal);
            return $this;
        }

        $allowCall = true;
        if ($paymentStatus == Config::CREDIT_STATUS_CANCELED) {
            $allowCall = false;
        }

        if ($refundTotal >= $orderTotal
            && $paymentStatus != Config::CREDIT_STATUS_CANCELED
            && $paymentStatus != Config::CREDIT_STATUS_ACTIVATED) {
            // Total refund
            $status = Config::CREDIT_STATUS_CANCELED;
            $request = new CancelContractRequest();
            $body = new CancelContract();
        } elseif ($allowCall) {
            // Partial refund
            if ($paymentStatus != Config::CREDIT_STATUS_ACTIVATED) {
                throw new LocalizedException(
                    __('Younited Pay : please consider either make a total refund,'
                        . ' or make a partial refund AFTER you ship the order.')
                );
            }
            $request = new WithdrawContractRequest();
            $body = new WithdrawContract();
            $body->setAmount($creditmemo->getGrandTotal());
        }

        $order->setDisableYounitedCall(true);

        if ($allowCall) {
            $result = $this->sendRequest(
                $body,
                $request,
                $informations,
                (int) $order->getStoreId(),
                $status ?: '',
                '',
                'Younited Payment contract successfully updated.'
            );
            if ($result === false) {
                // Throwing rolls back the credit memo transaction: Magento and Younited stay consistent
                throw new LocalizedException(
                    __('Younited Pay: the refund could not be applied to the contract. The credit memo was not'
                        . ' created. Please retry, or cancel the contract from the Younited Pay dashboard.')
                );
            }
            $order->getPayment()->setAdditionalInformation($result);
        }

        return $this;
    }

    /**
     * Cancel (before execution) or refund (after execution) the payment of the credit memo
     *
     * Any API failure throws, so the credit memo transaction is rolled back.
     *
     * @param \Magento\Sales\Model\Order\Creditmemo $creditmemo
     * @param array $informations
     * @param float $refundTotal total refunded on the order including this credit memo
     * @param float $orderTotal
     *
     * @return void
     * @throws LocalizedException
     */
    private function updatePayment($creditmemo, array $informations, float $refundTotal, float $orderTotal)
    {
        $order = $creditmemo->getOrder();
        $paymentStatus = $informations['Payment Status'] ?? null;
        $paymentId = (string) $informations['Payment ID'];
        $storeId = (int) $order->getStoreId();
        $amount = round((float) $creditmemo->getGrandTotal(), 2);

        // Already cancelled (e.g. credit memo created by the cancellation notification)
        if ($paymentStatus === Config::CREDIT_STATUS_CANCELED) {
            return;
        }

        $order->setDisableYounitedCall(true);

        if ($paymentStatus !== Config::CREDIT_STATUS_ACTIVATED) {
            // Not executed yet: only a total cancellation is possible
            if ($refundTotal + 0.01 < $orderTotal) {
                throw new LocalizedException(
                    __('Younited Pay : please consider either make a total refund,'
                        . ' or make a partial refund AFTER you ship the order.')
                );
            }
            if (!$this->paymentApi->cancel($paymentId, $storeId)) {
                throw new LocalizedException(
                    __('Younited Pay: the refund could not be applied to the contract. The credit memo was not'
                        . ' created. Please retry, or cancel the contract from the Younited Pay dashboard.')
                );
            }
            $informations['Payment Status'] = Config::CREDIT_STATUS_CANCELED;
        } else {
            // Same key when the same credit memo is submitted again, so Younited does not refund twice
            $alreadyRefunded = round($refundTotal - $amount, 2);
            $idempotencyKey = sprintf(
                '%s-%s-%s',
                $order->getIncrementId(),
                number_format($alreadyRefunded, 2, '.', ''),
                number_format($amount, 2, '.', '')
            );
            if (!$this->paymentApi->refund($paymentId, $amount, $idempotencyKey, $storeId)) {
                throw new LocalizedException(
                    __('Younited Pay: the refund could not be applied to the contract. The credit memo was not'
                        . ' created. Please retry, or cancel the contract from the Younited Pay dashboard.')
                );
            }
            $informations['Refunded Amount'] = number_format($alreadyRefunded + $amount, 2, '.', '');
        }

        $informations['Payment Status updated on'] = $this->date->date();
        $order->getPayment()->setAdditionalInformation($informations);
        $this->messageManager->addSuccessMessage(__('Younited Payment contract successfully updated.'));
    }
}
