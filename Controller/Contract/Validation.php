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

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Checkout\Model\Session\SuccessValidator;
use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use YounitedCredit\YounitedPay\Model\Logger\YounitedLogger;
use YounitedCredit\YounitedPay\Model\OrderGuard;
use YounitedCredit\YounitedPay\Model\ReturnToken;
use YounitedCredit\YounitedPay\Model\V2\OrderProcessor;
use YounitedCredit\YounitedPay\Model\V2\PaymentApi;

/**
 * Customer return from Younited Pay (payments API 2025-01-01)
 *
 * The payment status is always read from the API; the order is only driven when the return URL
 * token matches the order of the checkout session.
 */
class Validation extends Action implements HttpGetActionInterface
{
    /**
     * @var CheckoutSession
     */
    private $checkoutSession;

    /**
     * @var SuccessValidator
     */
    private $successValidator;

    /**
     * @var OrderRepositoryInterface
     */
    private $orderRepository;

    /**
     * @var CartRepositoryInterface
     */
    private $cartRepository;

    /**
     * @var OrderGuard
     */
    private $orderGuard;

    /**
     * @var ReturnToken
     */
    private $returnToken;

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
     * @param CheckoutSession $checkoutSession
     * @param SuccessValidator $successValidator
     * @param OrderRepositoryInterface $orderRepository
     * @param CartRepositoryInterface $cartRepository
     * @param OrderGuard $orderGuard
     * @param ReturnToken $returnToken
     * @param PaymentApi $paymentApi
     * @param OrderProcessor $orderProcessor
     * @param YounitedLogger $logger
     */
    public function __construct(
        Context $context,
        CheckoutSession $checkoutSession,
        SuccessValidator $successValidator,
        OrderRepositoryInterface $orderRepository,
        CartRepositoryInterface $cartRepository,
        OrderGuard $orderGuard,
        ReturnToken $returnToken,
        PaymentApi $paymentApi,
        OrderProcessor $orderProcessor,
        YounitedLogger $logger
    ) {
        parent::__construct($context);
        $this->checkoutSession = $checkoutSession;
        $this->successValidator = $successValidator;
        $this->orderRepository = $orderRepository;
        $this->cartRepository = $cartRepository;
        $this->orderGuard = $orderGuard;
        $this->returnToken = $returnToken;
        $this->paymentApi = $paymentApi;
        $this->orderProcessor = $orderProcessor;
        $this->logger = $logger;
    }

    /**
     * Execute method
     *
     * @return \Magento\Framework\Controller\Result\Redirect
     */
    public function execute()
    {
        if (!$this->successValidator->isValid()) {
            return $this->redirect('checkout/cart');
        }

        $orderId = (int) $this->checkoutSession->getLastOrderId();
        if ($orderId !== (int) $this->getRequest()->getParam('order')) {
            $this->logger->warning('[younited pay] validation URL refused (order is not the checkout session order)');
            return $this->redirect('checkout/cart');
        }

        try {
            $order = $this->orderRepository->get($orderId);
        } catch (\Exception $e) {
            return $this->redirect('checkout/cart');
        }
        $incrementId = $order->getIncrementId();

        $informations = $order->getPayment() ? $order->getPayment()->getAdditionalInformation() : [];
        if (!$this->orderGuard->isYounitedOrder($order) || !PaymentApi::isV2Payment($informations)
            || empty($informations['Payment ID'])
        ) {
            $this->logger->warning('[younited pay] validation URL refused for order ' . $incrementId);
            return $this->redirect('checkout/cart');
        }

        // Only a return URL issued for this order may drive it
        if (!$this->returnToken->isValid($order, $this->getRequest()->getParam(ReturnToken::PARAM))) {
            $this->logger->warning(
                '[younited pay] validation URL refused for order ' . $incrementId . ' (invalid return token)'
            );
            return $this->redirect('checkout/cart');
        }

        if (!$this->orderGuard->isAwaitingPayment($order)) {
            // The notification may already have processed the order
            if ($order->getState() === Order::STATE_PROCESSING) {
                return $this->redirect('checkout/onepage/success');
            }
            return $this->redirect('checkout/cart');
        }

        $payment = $this->paymentApi->getPayment((string) $informations['Payment ID'], $order->getStoreId());
        if ($payment === null) {
            // The notification will update the order once the API answers
            return $this->pendingPayment();
        }

        $status = (string) $payment['status'];
        if (in_array($status, PaymentApi::PAID_STATUSES, true)) {
            return $this->paymentPaid($order, $payment);
        }
        if (in_array($status, PaymentApi::REFUSED_STATUSES, true)) {
            return $this->paymentRefused($order, $status);
        }
        if (in_array($status, PaymentApi::PENDING_STATUSES, true)) {
            return $this->pendingPayment();
        }

        $this->logger->warning('[younited pay] validation for order ' . $incrementId . ' - unknown status ' . $status);
        return $this->pendingPayment();
    }

    /**
     * Accepted / executed payment: invoice the order
     *
     * @param Order $order
     * @param array $payment
     *
     * @return \Magento\Framework\Controller\Result\Redirect
     */
    private function paymentPaid($order, array $payment)
    {
        if (!$this->orderProcessor->amountMatches($order, $payment)) {
            // Needs a manual check: the order is neither invoiced nor cancelled
            $this->logger->critical('[younited pay] payment amount does not match order ' . $order->getIncrementId());
            $this->messageManager->addErrorMessage(__('Payment not confirmed - cannot validate order'));
            return $this->redirect('checkout/cart');
        }

        try {
            $this->orderProcessor->invoice($order);
        } catch (\Exception $e) {
            // The payment is accepted: the notification will retry the order processing
            $this->logger->critical(
                '[younited pay] invoicing failed for order ' . $order->getIncrementId(),
                ['exception' => $e]
            );
            return $this->pendingPayment();
        }

        return $this->redirect('checkout/onepage/success');
    }

    /**
     * Refused or cancelled payment: cancel the order and give the customer their cart back
     *
     * @param Order $order
     * @param string $status
     *
     * @return \Magento\Framework\Controller\Result\Redirect
     */
    private function paymentRefused($order, string $status)
    {
        $this->messageManager->addErrorMessage(
            $status === PaymentApi::STATUS_CANCELLED
                ? __('You have cancelled the payment.')
                : __('Payment refused, or error occurs during validation. Please try again.')
        );

        try {
            $quote = $this->cartRepository->get($order->getQuoteId());
            $quote->setIsActive(true);
            $this->cartRepository->save($quote);
            $this->checkoutSession->replaceQuote($quote)->unsLastRealOrderId();
        } catch (\Exception $e) {
            $this->logger->warning('[younited pay] cannot restore the cart of order ' . $order->getIncrementId());
        }

        try {
            $this->orderProcessor->cancelOrRefundOrder(
                $order,
                (string) __('Younited Pay payment %1 (%2).', $order->getPayment()->getAdditionalInformation('Payment ID'), $status)
            );
        } catch (\Exception $e) {
            $this->logger->critical(
                '[younited pay] cannot cancel order ' . $order->getIncrementId(),
                ['exception' => $e]
            );
        }

        return $this->redirect('checkout/cart');
    }

    /**
     * Payment not decided yet: the notification will update the order
     *
     * @return \Magento\Framework\Controller\Result\Redirect
     */
    private function pendingPayment()
    {
        $this->messageManager->addNoticeMessage(
            __('Your payment is being confirmed. You will be notified once your order is validated.')
        );

        return $this->redirect('checkout/onepage/success');
    }

    /**
     * @param string $path
     *
     * @return \Magento\Framework\Controller\Result\Redirect
     */
    private function redirect(string $path)
    {
        return $this->resultRedirectFactory->create()->setPath($path);
    }
}
