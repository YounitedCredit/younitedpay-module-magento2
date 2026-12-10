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

namespace YounitedCredit\YounitedPay\Model\V2;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\DB\TransactionFactory;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderManagementInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Creditmemo\ItemCreationFactory;
use Magento\Sales\Model\Order\Email\Sender\InvoiceSender;
use Magento\Sales\Model\Order\Email\Sender\OrderSender;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\RefundOrder;
use Magento\Sales\Model\Service\InvoiceService;
use Magento\Store\Model\ScopeInterface;
use YounitedCredit\YounitedPay\Helper\Config;
use YounitedCredit\YounitedPay\Model\Logger\YounitedLogger;
use YounitedCredit\YounitedPay\Model\OrderGuard;

/**
 * Applies a Younited Pay payment outcome to the Magento order (invoice, cancel, offline refund)
 */
class OrderProcessor
{
    public const RESULT_INVOICED = 'invoiced';
    public const RESULT_ALREADY_PROCESSED = 'already_processed';
    public const RESULT_NOT_AWAITING_PAYMENT = 'not_awaiting_payment';

    /**
     * Seconds to wait for the order lock held by a concurrent request
     */
    private const LOCK_TIMEOUT = 10;

    /**
     * Accepted difference between the payment amount and the order grand total
     */
    private const AMOUNT_TOLERANCE = 0.01;

    /**
     * @var OrderGuard
     */
    private $orderGuard;

    /**
     * @var LockManagerInterface
     */
    private $lockManager;

    /**
     * @var OrderFactory
     */
    private $orderFactory;

    /**
     * @var OrderRepositoryInterface
     */
    private $orderRepository;

    /**
     * @var OrderManagementInterface
     */
    private $orderManagement;

    /**
     * @var InvoiceService
     */
    private $invoiceService;

    /**
     * @var InvoiceSender
     */
    private $invoiceSender;

    /**
     * @var TransactionFactory
     */
    private $transactionFactory;

    /**
     * @var RefundOrder
     */
    private $refundOrder;

    /**
     * @var ItemCreationFactory
     */
    private $itemCreationFactory;

    /**
     * @var ScopeConfigInterface
     */
    private $scopeConfig;

    /**
     * @var DateTime
     */
    private $date;

    /**
     * @var YounitedLogger
     */
    private $logger;

    /**
     * @var OrderSender
     */
    private $orderSender;

    /**
     * @param OrderGuard $orderGuard
     * @param LockManagerInterface $lockManager
     * @param OrderFactory $orderFactory
     * @param OrderRepositoryInterface $orderRepository
     * @param OrderManagementInterface $orderManagement
     * @param InvoiceService $invoiceService
     * @param InvoiceSender $invoiceSender
     * @param TransactionFactory $transactionFactory
     * @param RefundOrder $refundOrder
     * @param ItemCreationFactory $itemCreationFactory
     * @param ScopeConfigInterface $scopeConfig
     * @param DateTime $date
     * @param YounitedLogger $logger
     * @param OrderSender $orderSender
     */
    public function __construct(
        OrderGuard $orderGuard,
        LockManagerInterface $lockManager,
        OrderFactory $orderFactory,
        OrderRepositoryInterface $orderRepository,
        OrderManagementInterface $orderManagement,
        InvoiceService $invoiceService,
        InvoiceSender $invoiceSender,
        TransactionFactory $transactionFactory,
        RefundOrder $refundOrder,
        ItemCreationFactory $itemCreationFactory,
        ScopeConfigInterface $scopeConfig,
        DateTime $date,
        YounitedLogger $logger,
        OrderSender $orderSender
    ) {
        $this->orderSender = $orderSender;
        $this->orderGuard = $orderGuard;
        $this->lockManager = $lockManager;
        $this->orderFactory = $orderFactory;
        $this->orderRepository = $orderRepository;
        $this->orderManagement = $orderManagement;
        $this->invoiceService = $invoiceService;
        $this->invoiceSender = $invoiceSender;
        $this->transactionFactory = $transactionFactory;
        $this->refundOrder = $refundOrder;
        $this->itemCreationFactory = $itemCreationFactory;
        $this->scopeConfig = $scopeConfig;
        $this->date = $date;
        $this->logger = $logger;
    }

    /**
     * Whether the payment was created for this order amount
     *
     * @param OrderInterface $order
     * @param array $payment GetPayment response
     *
     * @return bool
     */
    public function amountMatches(OrderInterface $order, array $payment): bool
    {
        if (!isset($payment['amount']) || !is_numeric($payment['amount'])) {
            return false;
        }

        return abs(round((float) $payment['amount'], 2) - round((float) $order->getGrandTotal(), 2))
            <= self::AMOUNT_TOLERANCE;
    }

    /**
     * Invoice the order of an accepted payment
     *
     * Runs under the same per-order lock as the legacy flow; the order is re-loaded once the lock is
     * held, so the customer return and the webhook cannot both invoice it.
     *
     * @param OrderInterface $order
     *
     * @return string one of the RESULT_* constants
     * @throws \Exception when the lock cannot be obtained or the invoice cannot be saved
     */
    public function invoice(OrderInterface $order): string
    {
        $lockName = 'younitedpay_order_' . (int) $order->getEntityId();
        if (!$this->lockManager->lock($lockName, self::LOCK_TIMEOUT)) {
            throw new \RuntimeException('Order ' . $order->getIncrementId() . ' is being processed');
        }

        try {
            /** @var Order $freshOrder */
            $freshOrder = $this->orderFactory->create()->load((int) $order->getEntityId());

            return $this->invoiceLocked($freshOrder);
        } finally {
            $this->lockManager->unlock($lockName);
        }
    }

    /**
     * Mark the contract as cancelled, then cancel the order, or refund it offline if it was invoiced
     *
     * The status is set first so that the credit memo / cancel observers do not call the API back.
     *
     * @param OrderInterface $order
     * @param string $comment order history comment
     *
     * @return void
     * @throws \Exception when the refund or the cancellation fails
     */
    public function cancelOrRefundOrder(OrderInterface $order, string $comment)
    {
        $this->markPaymentStatus($order, Config::CREDIT_STATUS_CANCELED);

        $canCreditMemo = false;
        try {
            $canCreditMemo = $order->canCreditMemo();
        } catch (\Exception $e) {
            // Order without invoice: it is only cancelled
        }

        if ($canCreditMemo === true) {
            $this->refundOrder->execute((int) $order->getEntityId(), $this->getItemsToRefund($order));
            $order = $this->orderRepository->get((int) $order->getEntityId());
        } elseif ($this->orderManagement->cancel((int) $order->getEntityId()) === false) {
            $this->logger->warning(
                '[younited pay] order ' . $order->getIncrementId() . ' cannot be cancelled (state '
                . $order->getState() . ')'
            );
        }

        $order = $this->orderRepository->get((int) $order->getEntityId());
        $this->markPaymentStatus($order, Config::CREDIT_STATUS_CANCELED);
        $order->addStatusHistoryComment($comment)->setIsCustomerNotified(false);
        $this->orderRepository->save($order);
    }

    /**
     * Add a non-notified comment to the order history and save it
     *
     * @param OrderInterface $order
     * @param string $comment
     *
     * @return void
     */
    public function addComment(OrderInterface $order, string $comment)
    {
        $order->addStatusHistoryComment($comment)->setIsCustomerNotified(false);
        $this->orderRepository->save($order);
    }

    /**
     * Set the contract status in the payment information (not saved)
     *
     * @param OrderInterface $order
     * @param string $status
     *
     * @return void
     */
    public function markPaymentStatus(OrderInterface $order, string $status)
    {
        $payment = $order->getPayment();
        $informations = $payment->getAdditionalInformation();
        $informations['Payment Status'] = $status;
        $informations['Payment Status updated on'] = $this->date->date();
        $payment->setAdditionalInformation($informations);
    }

    /**
     * Invoice an order re-loaded under the lock
     *
     * @param Order $order
     *
     * @return string
     * @throws \Exception
     */
    private function invoiceLocked(Order $order): string
    {
        if (!$this->orderGuard->isAwaitingPayment($order)) {
            if ($order->getState() === Order::STATE_PROCESSING) {
                return self::RESULT_ALREADY_PROCESSED;
            }
            $this->logger->critical(
                '[younited pay] accepted payment for order ' . $order->getIncrementId()
                . ' which is not awaiting payment (state ' . $order->getState() . ')'
            );
            return self::RESULT_NOT_AWAITING_PAYMENT;
        }

        $orderStatus = $this->scopeConfig->getValue(
            Config::XML_PATH_ORDER_STATUS_PROCESSING,
            ScopeInterface::SCOPE_STORE,
            $order->getStoreId()
        );

        // Accepted by Younited: the payment is now waiting for its execution
        $this->markPaymentStatus($order, Config::CREDIT_STATUS_CONFIRMED);
        $order->setState(Order::STATE_PROCESSING)->setStatus($orderStatus);

        $automaticInvoice = $this->scopeConfig->getValue(
            Config::XML_PATH_INVOICE_MODE,
            ScopeInterface::SCOPE_STORE,
            $order->getStoreId()
        ) !== Config::INVOICE_MODE_MANUAL;

        if (!$order->canInvoice() || !$automaticInvoice) {
            if (!$automaticInvoice) {
                $order->addStatusHistoryComment(__('Younited Pay payment accepted. The invoice is to be created manually.'))
                    ->setIsCustomerNotified(false);
            }
            $this->orderRepository->save($order);
            if (!$automaticInvoice) {
                $this->sendOrderConfirmation($order);
            }
            return self::RESULT_INVOICED;
        }

        $invoice = $this->invoiceService->prepareInvoice($order);
        $invoice->register();
        if ($invoice->canCapture()) {
            $invoice->capture();
        }
        // Invoice and order are persisted in a single DB transaction
        $this->transactionFactory->create()
            ->addObject($invoice)
            ->addObject($invoice->getOrder())
            ->save();

        // The invoice number is only known once it is saved
        $order->addStatusHistoryComment(
            __('Younited Pay payment accepted. Invoice creation #%1.', $invoice->getIncrementId())
        )->setIsCustomerNotified(true);
        $this->orderRepository->save($order);

        try {
            $this->invoiceSender->send($invoice);
        } catch (\Exception $e) {
            $this->logger->critical(
                '[younited pay] cannot send invoice email for order ' . $order->getIncrementId(),
                ['exception' => $e]
            );
        }

        return self::RESULT_INVOICED;
    }

    /**
     * Send the order confirmation email when it was not sent at checkout
     *
     * Used when no invoice (and so no invoice email) is created for the accepted payment.
     *
     * @param \Magento\Sales\Model\Order $order
     *
     * @return void
     */
    private function sendOrderConfirmation($order)
    {
        if ($order->getEmailSent()) {
            return;
        }
        try {
            $this->orderSender->send($order);
        } catch (\Exception $e) {
            $this->logger->critical(
                '[younited pay] cannot send order confirmation email for order ' . $order->getIncrementId(),
                ['exception' => $e]
            );
        }
    }

    /**
     * Credit memo items: remaining invoiced quantity of parent items only
     *
     * @param OrderInterface $order
     *
     * @return \Magento\Sales\Api\Data\CreditmemoItemCreationInterface[]
     */
    private function getItemsToRefund(OrderInterface $order)
    {
        $itemsToRefund = [];
        foreach ($order->getItems() as $item) {
            if ($item->getParentItemId()) {
                continue;
            }
            $qty = (float) $item->getQtyInvoiced() - (float) $item->getQtyRefunded();
            if ($qty <= 0) {
                continue;
            }
            $creditmemoItem = $this->itemCreationFactory->create();
            $creditmemoItem->setQty($qty)->setOrderItemId($item->getItemId());
            $itemsToRefund[] = $creditmemoItem;
        }

        return $itemsToRefund;
    }
}
