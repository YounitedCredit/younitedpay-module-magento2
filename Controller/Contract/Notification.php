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

namespace YounitedCredit\YounitedPay\Controller\Contract;

use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use YounitedCredit\YounitedPay\Helper\Config;
use YounitedCredit\YounitedPay\Helper\Maturity;
use YounitedCredit\YounitedPay\Helper\YounitedClient;
use YounitedCredit\YounitedPay\Model\Logger\YounitedLogger;
use YounitedCredit\YounitedPay\Model\OrderGuard;
use YounitedCredit\YounitedPay\Model\V2\OrderProcessor;
use YounitedCredit\YounitedPay\Model\V2\PaymentApi;

/**
 * Webhook notifications of the Younited Pay payments API (2025-01-01)
 *
 * The legacy contract webhooks (success?order=, webhook?action=) are kept for contracts
 * created before the migration.
 */
class Notification extends Action implements HttpPostActionInterface, CsrfAwareActionInterface
{
    public const EVENT_PAYMENT_CREATED = 'payment.created';
    public const EVENT_PAYMENT_UPDATED = 'payment.updated';
    public const EVENT_REFUND_CREATED = 'refund.created';
    public const EVENT_CUSTOMER_WITHDRAWAL = 'personal-loan.customer-withdrawal';

    /**
     * @var JsonFactory
     */
    private $resultJsonFactory;

    /**
     * @var OrderRepositoryInterface
     */
    private $orderRepository;

    /**
     * @var Maturity
     */
    private $maturityHelper;

    /**
     * @var YounitedClient
     */
    private $client;

    /**
     * @var OrderGuard
     */
    private $orderGuard;

    /**
     * @var PaymentApi
     */
    private $paymentApi;

    /**
     * @var OrderProcessor
     */
    private $orderProcessor;

    /**
     * @var YounitedLogger
     */
    private $logger;

    /**
     * @param Context $context
     * @param JsonFactory $resultJsonFactory
     * @param OrderRepositoryInterface $orderRepository
     * @param Maturity $maturityHelper
     * @param YounitedClient $client
     * @param OrderGuard $orderGuard
     * @param PaymentApi $paymentApi
     * @param OrderProcessor $orderProcessor
     * @param YounitedLogger $logger
     */
    public function __construct(
        Context $context,
        JsonFactory $resultJsonFactory,
        OrderRepositoryInterface $orderRepository,
        Maturity $maturityHelper,
        YounitedClient $client,
        OrderGuard $orderGuard,
        PaymentApi $paymentApi,
        OrderProcessor $orderProcessor,
        YounitedLogger $logger
    ) {
        parent::__construct($context);
        $this->resultJsonFactory = $resultJsonFactory;
        $this->orderRepository = $orderRepository;
        $this->maturityHelper = $maturityHelper;
        $this->client = $client;
        $this->orderGuard = $orderGuard;
        $this->paymentApi = $paymentApi;
        $this->orderProcessor = $orderProcessor;
        $this->logger = $logger;
    }

    /**
     * Execute method
     *
     * @return \Magento\Framework\Controller\Result\Json
     */
    public function execute()
    {
        // Every refusal before the signature is verified returns the same response
        try {
            $order = $this->orderRepository->get((int) $this->getRequest()->getParam('order'));
        } catch (\Exception $e) {
            $this->logger->warning('[younited pay] notification refused - unknown order');
            return $this->rejectWebhook();
        }

        $credentials = $this->maturityHelper->getApiCredentials($order->getStoreId());
        $webHookSecret = $credentials['webHookSecret'] ?? null;
        if (empty($webHookSecret)) {
            $this->logger->warning(
                '[younited pay] notification refused - no webhook secret configured for store ' . $order->getStoreId()
            );
            return $this->rejectWebhook();
        }

        $this->client->setCredential('', $webHookSecret);
        $response = $this->client->retrieveCallbackResponse(false);
        if ($response->getStatusCode() === 401) {
            $this->logger->warning('[younited pay] notification refused - invalid signature');
            return $this->rejectWebhook();
        }

        $event = json_decode((string) $response->getBody(), true);
        if (!is_array($event) || empty($event['type']) || !isset($event['data']) || !is_array($event['data'])) {
            return $this->returnResponse(400, false, 'Webhook content is not valid');
        }

        $incrementId = $order->getIncrementId();
        if (!$this->orderGuard->isYounitedOrder($order)) {
            $this->logger->critical('[younited pay] notification refused for order ' . $incrementId . ' (not a Younited order)');
            return $this->returnResponse(400, false, 'Order cannot be processed');
        }

        $informations = $order->getPayment()->getAdditionalInformation();
        $paymentId = (string) ($informations['Payment ID'] ?? '');
        if ($paymentId === '' || !PaymentApi::isV2Payment($informations)) {
            $this->logger->critical('[younited pay] notification for order ' . $incrementId . ' without payment');
            return $this->returnResponse(400, false, 'Order cannot be processed');
        }

        // The notification must be about the payment currently attached to the order
        $eventPaymentId = (string) ($event['data']['paymentId'] ?? '');
        if ($eventPaymentId !== $paymentId) {
            $this->logger->critical(sprintf(
                '[younited pay] notification for order %s refers to payment %s, order payment is %s',
                $incrementId,
                $eventPaymentId,
                $paymentId
            ));
            return $this->returnResponse(200, false, 'Payment does not match the order');
        }

        switch ((string) $event['type']) {
            case self::EVENT_PAYMENT_CREATED:
                return $this->returnResponse(200, true, 'Event ignored');
            case self::EVENT_PAYMENT_UPDATED:
                return $this->processPaymentUpdated($order, $paymentId);
            case self::EVENT_REFUND_CREATED:
                return $this->processRefundCreated($order, $paymentId);
            case self::EVENT_CUSTOMER_WITHDRAWAL:
                $this->logger->critical('[younited pay] customer withdrawal notified for order ' . $incrementId);
                $this->orderProcessor->addComment(
                    $order,
                    (string) __('Younited Pay: the customer withdrew from the loan of payment %1. Check the payment'
                        . ' in the Younited Pay back office.', $paymentId)
                );
                return $this->returnResponse(200, true, 'Withdrawal recorded');
            default:
                return $this->returnResponse(400, false, 'Webhook event is not handled');
        }
    }

    /**
     * Payment status changed: the status is re-loaded from the API, never taken from the notification
     *
     * @param Order $order
     * @param string $paymentId
     *
     * @return \Magento\Framework\Controller\Result\Json
     */
    private function processPaymentUpdated($order, string $paymentId)
    {
        $incrementId = $order->getIncrementId();
        $payment = $this->paymentApi->getPayment($paymentId, $order->getStoreId());
        if ($payment === null) {
            $this->logger->critical('[younited pay] cannot load payment of order ' . $incrementId);
            // Non-2xx so that Younited retries the notification
            return $this->returnResponse(500, false, 'Cannot load payment');
        }

        $status = (string) $payment['status'];
        if (in_array($status, PaymentApi::PAID_STATUSES, true)) {
            return $this->processPaymentPaid($order, $payment);
        }

        if ($status === PaymentApi::STATUS_CANCELLED) {
            $informations = $order->getPayment()->getAdditionalInformation();
            if (($informations['Payment Status'] ?? null) === Config::CREDIT_STATUS_CANCELED) {
                return $this->returnResponse(200, true, 'Payment already cancelled');
            }
            try {
                $this->orderProcessor->cancelOrRefundOrder(
                    $order,
                    (string) __('Younited Pay payment %1 cancelled.', $paymentId)
                );
            } catch (\Exception $e) {
                $this->logger->critical(
                    '[younited pay] cancel / refund failed for order ' . $incrementId,
                    ['exception' => $e]
                );
                return $this->returnResponse(500, false, 'Cancel failed');
            }
            return $this->returnResponse(200, true, 'Order cancelled');
        }

        if ($status === PaymentApi::STATUS_FAILED) {
            if ($order->getState() === Order::STATE_CANCELED) {
                return $this->returnResponse(200, true, 'Order already cancelled');
            }
            if (!$this->orderGuard->isAwaitingPayment($order)) {
                $this->logger->critical(
                    '[younited pay] failed payment notified for order ' . $incrementId
                    . ' which is not awaiting payment (state ' . $order->getState() . ')'
                );
                return $this->returnResponse(200, false, 'Order is not awaiting payment');
            }
            try {
                $this->orderProcessor->cancelOrRefundOrder(
                    $order,
                    (string) __('Younited Pay payment %1 refused.', $paymentId)
                );
            } catch (\Exception $e) {
                $this->logger->critical('[younited pay] cancel failed for order ' . $incrementId, ['exception' => $e]);
                return $this->returnResponse(500, false, 'Cancel failed');
            }
            return $this->returnResponse(200, true, 'Order cancelled');
        }

        return $this->returnResponse(200, true, 'Payment pending');
    }

    /**
     * Payment accepted or executed: invoice the order
     *
     * @param Order $order
     * @param array $payment
     *
     * @return \Magento\Framework\Controller\Result\Json
     */
    private function processPaymentPaid($order, array $payment)
    {
        $incrementId = $order->getIncrementId();
        if (!$this->orderGuard->isAwaitingPayment($order)) {
            if ($order->getState() === Order::STATE_PROCESSING) {
                return $this->returnResponse(200, true, 'Order already processed');
            }
            // e.g. order cancelled in Magento while the payment was accepted: needs a manual check
            $this->logger->critical(
                '[younited pay] accepted payment for order ' . $incrementId
                . ' which is not awaiting payment (state ' . $order->getState() . ')'
            );
            return $this->returnResponse(200, false, 'Order is not awaiting payment');
        }

        if (!$this->orderProcessor->amountMatches($order, $payment)) {
            $this->logger->critical('[younited pay] payment amount does not match order ' . $incrementId);
            return $this->returnResponse(200, false, 'Payment does not match the order');
        }

        try {
            $this->orderProcessor->invoice($order);
        } catch (\Exception $e) {
            $this->logger->critical('[younited pay] invoicing failed for order ' . $incrementId, ['exception' => $e]);
            // Non-2xx so that Younited retries the notification
            return $this->returnResponse(500, false, 'Order processing failed');
        }

        return $this->returnResponse(200, true, 'Order processed successfully');
    }

    /**
     * Refund created on the payment
     *
     * Refunds made from Magento credit memos are notified too: nothing is done when Magento already
     * refunded at least the amount refunded by Younited. A refund made outside Magento is reported on
     * the order for a manual (offline) credit memo, never applied automatically.
     *
     * @param Order $order
     * @param string $paymentId
     *
     * @return \Magento\Framework\Controller\Result\Json
     */
    private function processRefundCreated($order, string $paymentId)
    {
        $payment = $this->paymentApi->getPayment($paymentId, $order->getStoreId());
        if ($payment === null) {
            $this->logger->critical('[younited pay] cannot load payment of order ' . $order->getIncrementId());
            return $this->returnResponse(500, false, 'Cannot load payment');
        }

        $younitedRefunded = round((float) ($payment['refundedAmount'] ?? 0), 2);
        $magentoRefunded = round((float) $order->getTotalRefunded(), 2);
        if ($younitedRefunded <= $magentoRefunded + 0.01) {
            return $this->returnResponse(200, true, 'Refund already recorded');
        }

        $this->logger->critical(sprintf(
            '[younited pay] refund on payment of order %s not recorded in Magento (Younited: %s, Magento: %s)',
            $order->getIncrementId(),
            $younitedRefunded,
            $magentoRefunded
        ));
        $this->orderProcessor->addComment(
            $order,
            (string) __(
                'Younited Pay: %1 refunded on payment %2, %3 refunded in Magento. Create an offline credit memo'
                . ' for the difference if the refund was made from the Younited Pay back office.',
                $younitedRefunded,
                $paymentId,
                $magentoRefunded
            )
        );

        return $this->returnResponse(200, true, 'Refund reported on the order');
    }

    /**
     * Uniform response for every notification refused before the signature is verified
     *
     * @return \Magento\Framework\Controller\Result\Json
     */
    private function rejectWebhook()
    {
        return $this->returnResponse(401, false, 'Webhook is not valid');
    }

    /**
     * JSON response with a real HTTP status code
     *
     * @param int $code
     * @param bool $accepted
     * @param string $message generic message (never internal details)
     *
     * @return \Magento\Framework\Controller\Result\Json
     */
    private function returnResponse(int $code, bool $accepted, string $message)
    {
        $result = $this->resultJsonFactory->create();
        $result->setHttpResponseCode($code);

        return $result->setData(['response_code' => $code, 'accepted' => $accepted, 'message' => $message]);
    }

    /**
     * @inheritdoc
     */
    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    /**
     * Server-to-server call authenticated by its HMAC signature
     *
     * @inheritdoc
     */
    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }
}
