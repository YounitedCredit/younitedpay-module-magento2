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

use Magento\Customer\Api\AccountManagementInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\DB\Transaction;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\Order\Email\Sender\InvoiceSender;
use Magento\Sales\Model\Order\Email\Sender\OrderSender;
use Magento\Sales\Model\Service\InvoiceService;
use YounitedCredit\YounitedPay\Helper\Config;
use YounitedCredit\YounitedPay\Helper\YounitedClient;
use YounitedCredit\YounitedPay\Model\OrderGuard;
use YounitedCredit\YounitedPay\Model\ReturnToken;
use YounitedCredit\YounitedPay\Model\V2\PaymentApi;
use YounitedPaySDK\Model\LoadContract;
use YounitedPaySDK\Request\LoadContractRequest;
use YounitedPaySDK\Response\AbstractResponse;

class Success extends \Magento\Checkout\Controller\Onepage implements \Magento\Framework\App\CsrfAwareActionInterface
{
    /**
     * @var \Magento\Sales\Api\OrderRepositoryInterface
     */
    protected $orderRepository;

    /**
     * @var InvoiceService
     */
    protected $invoiceService;

    /**
     * @var Transaction
     */
    protected $transaction;

    /**
     * @var InvoiceSender
     */
    protected $invoiceSender;

    /**
     * @var \YounitedCredit\YounitedPay\Model\Logger\YounitedLogger
     */
    protected $logger;

    /**
     * @var \YounitedCredit\YounitedPay\Helper\Maturity
     */
    protected $maturityHelper;

    /**
     * @var \Magento\Quote\Api\CartRepositoryInterface
     */
    protected $cartRepository;

    /**
     * @var \Magento\Sales\Api\OrderManagementInterface
     */
    protected $orderManagement;

    /**
     * @var YounitedClient
     */
    private $client;

    /**
     * @var OrderGuard
     */
    private $orderGuard;

    /**
     * @var ReturnToken
     */
    private $returnToken;

    /**
     * @var LockManagerInterface
     */
    private $lockManager;

    /**
     * @var OrderFactory
     */
    private $orderFactory;

    /**
     * @var OrderSender
     */
    private $orderSender;

    /**
     * Set by isContractConfirmed() when the contract does not match the order
     *
     * @var bool
     */
    private $contractMismatch = false;

    /**
     * Seconds to wait for the order lock held by a concurrent request
     */
    private const LOCK_TIMEOUT = 10;

    /**
     * Success constructor.
     *
     * @param Context $context
     * @param \Magento\Customer\Model\Session $customerSession
     * @param CustomerRepositoryInterface $customerRepository
     * @param AccountManagementInterface $accountManagement
     * @param \Magento\Framework\Registry $coreRegistry
     * @param \Magento\Framework\Translate\InlineInterface $translateInline
     * @param \Magento\Framework\Data\Form\FormKey\Validator $formKeyValidator
     * @param \Magento\Framework\App\Config\ScopeConfigInterface $scopeConfig
     * @param \Magento\Framework\View\LayoutFactory $layoutFactory
     * @param \Magento\Quote\Api\CartRepositoryInterface $quoteRepository
     * @param \Magento\Framework\View\Result\PageFactory $resultPageFactory
     * @param \Magento\Framework\View\Result\LayoutFactory $resultLayoutFactory
     * @param \Magento\Framework\Controller\Result\RawFactory $resultRawFactory
     * @param \Magento\Framework\Controller\Result\JsonFactory $resultJsonFactory
     * @param \Magento\Sales\Api\OrderRepositoryInterface $orderRepository
     * @param InvoiceService $invoiceService
     * @param InvoiceSender $invoiceSender
     * @param Transaction $transaction
     * @param \YounitedCredit\YounitedPay\Model\Logger\YounitedLogger $logger
     * @param \YounitedCredit\YounitedPay\Helper\Maturity $maturityHelper
     * @param \Magento\Sales\Api\OrderManagementInterface $orderManagement
     * @param \Magento\Quote\Api\CartRepositoryInterface $cartRepository
     * @param YounitedClient $client
     * @param OrderGuard $orderGuard
     * @param ReturnToken $returnToken
     * @param LockManagerInterface $lockManager
     * @param OrderFactory $orderFactory
     * @param OrderSender $orderSender
     */
    public function __construct(
        Context $context,
        \Magento\Customer\Model\Session $customerSession,
        CustomerRepositoryInterface $customerRepository,
        AccountManagementInterface $accountManagement,
        \Magento\Framework\Registry $coreRegistry,
        \Magento\Framework\Translate\InlineInterface $translateInline,
        \Magento\Framework\Data\Form\FormKey\Validator $formKeyValidator,
        \Magento\Framework\App\Config\ScopeConfigInterface $scopeConfig,
        \Magento\Framework\View\LayoutFactory $layoutFactory,
        \Magento\Quote\Api\CartRepositoryInterface $quoteRepository,
        \Magento\Framework\View\Result\PageFactory $resultPageFactory,
        \Magento\Framework\View\Result\LayoutFactory $resultLayoutFactory,
        \Magento\Framework\Controller\Result\RawFactory $resultRawFactory,
        \Magento\Framework\Controller\Result\JsonFactory $resultJsonFactory,
        \Magento\Sales\Api\OrderRepositoryInterface $orderRepository,
        InvoiceService $invoiceService,
        InvoiceSender $invoiceSender,
        Transaction $transaction,
        \YounitedCredit\YounitedPay\Model\Logger\YounitedLogger $logger,
        \YounitedCredit\YounitedPay\Helper\Maturity $maturityHelper,
        \Magento\Sales\Api\OrderManagementInterface $orderManagement,
        \Magento\Quote\Api\CartRepositoryInterface $cartRepository,
        YounitedClient $client,
        OrderGuard $orderGuard,
        ReturnToken $returnToken,
        LockManagerInterface $lockManager,
        OrderFactory $orderFactory,
        OrderSender $orderSender
    ) {
        $this->orderSender = $orderSender;
        $this->lockManager = $lockManager;
        $this->orderFactory = $orderFactory;
        $this->orderGuard = $orderGuard;
        $this->returnToken = $returnToken;
        $this->orderRepository = $orderRepository;
        $this->invoiceService = $invoiceService;
        $this->transaction = $transaction;
        $this->invoiceSender = $invoiceSender;
        $this->cartRepository = $cartRepository;
        $this->client = $client;
        $this->logger = $logger;
        $this->maturityHelper = $maturityHelper;
        $this->orderManagement = $orderManagement;

        parent::__construct(
            $context,
            $customerSession,
            $customerRepository,
            $accountManagement,
            $coreRegistry,
            $translateInline,
            $formKeyValidator,
            $scopeConfig,
            $layoutFactory,
            $quoteRepository,
            $resultPageFactory,
            $resultLayoutFactory,
            $resultRawFactory,
            $resultJsonFactory
        );
    }

    /**
     * Execute method
     *
     * @return \Magento\Framework\App\ResponseInterface|\Magento\Framework\Controller\Result\Redirect|\Magento\Framework\Controller\ResultInterface
     *
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    public function execute()
    {
        $orderId = $this->getRequest()->getParam('order', false);
        if ($orderId !== false) {
            return $this->executeWebhook($orderId);
        }

        // User redirect case - we check contract and if not confirmed we cancel order and redirect to cart with error message
        $session = $this->getOnepage()->getCheckout();
        if (!$this->_objectManager->get(\Magento\Checkout\Model\Session\SuccessValidator::class)->isValid()) {
            return $this->resultRedirectFactory->create()->setPath('checkout/cart');
        }

        $orderId = $session->getLastOrderId();
        $order = $this->orderRepository->get($orderId);

        if (!$this->orderGuard->isYounitedOrder($order)
            || PaymentApi::isV2Payment($order->getPayment()->getAdditionalInformation())
        ) {
            // Payments created with the payments API return through younited/contract/validation
            $this->logger->warning(
                '[younited pay] success URL refused for order ' . $order->getIncrementId() . ' (not a legacy Younited order)'
            );
            return $this->resultRedirectFactory->create()->setPath('checkout/cart');
        }

        // Only a return URL issued for this order may drive it
        if (!$this->returnToken->isValid($order, $this->getRequest()->getParam(ReturnToken::PARAM))) {
            $this->logger->warning(
                '[younited pay] success URL refused for order ' . $order->getIncrementId() . ' (invalid return token)'
            );
            return $this->resultRedirectFactory->create()->setPath('checkout/cart');
        }

        if (!$this->orderGuard->isAwaitingPayment($order)) {
            // The granted webhook may already have processed the order
            if ($order->getState() === \Magento\Sales\Model\Order::STATE_PROCESSING) {
                return $this->resultRedirectFactory->create()->setPath('checkout/onepage/success');
            }
            $this->logger->warning(
                '[younited pay] success URL refused for order ' . $order->getIncrementId()
                . ' (state ' . $order->getState() . ')'
            );
            return $this->resultRedirectFactory->create()->setPath('checkout/cart');
        }

        if ($this->isContractConfirmed($order) === true) {
            try {
                return $this->executeOrderLocked($order);
            } catch (\Exception $e) {
                // The contract is granted: the granted webhook will retry the order processing
                $this->logger->critical(
                    '[younited pay] executeOrder failed for order ' . $order->getIncrementId(),
                    ['exception' => $e]
                );
                $this->messageManager->addNoticeMessage(
                    __('Your payment is being confirmed. You will be notified once your order is validated.')
                );
                return $this->resultRedirectFactory->create()->setPath('checkout/onepage/success');
            }
        }

        if ($this->contractMismatch) {
            // Needs a manual check: the order is neither invoiced nor cancelled
            $this->messageManager->addErrorMessage(__('Payment not confirmed - cannot validate order'));
            return $this->resultRedirectFactory->create()->setPath('checkout/cart');
        }

        // Contract is not confirmed, we cancel the order and redirect to cart with error message
        $this->logger->warning(
            '[younited pay] success URL refused for order ' . $order->getIncrementId() . ' (contract not confirmed)'
        );
        $this->messageManager->addErrorMessage(__('Payment not confirmed - cannot validate order'));
        $quote = $this->cartRepository->get($order->getQuoteId());
        $quote->setIsActive(true);
        $this->cartRepository->save($quote);
        $this->getOnepage()->getCheckout()->replaceQuote($quote)->unsLastRealOrderId();

        try {
            $this->orderManagement->cancel($orderId);
        } catch (\Exception $e) {
            $this->logger->critical(
                '[younited pay] cannot cancel order ' . $order->getIncrementId(),
                ['exception' => $e]
            );
        }

        return $this->resultRedirectFactory->create()->setPath('checkout/cart');
    }

    /**
     * Granted webhook sent by Younited
     *
     * Every refusal before the signature is verified returns the same response, so the
     * endpoint does not reveal whether an order exists or how it is configured.
     *
     * @param mixed $orderId
     *
     * @return \Magento\Framework\Controller\Result\Json
     */
    protected function executeWebhook($orderId)
    {
        try {
            $order = $this->orderRepository->get((int) $orderId);
        } catch (\Exception $e) {
            $this->logger->warning('[younited pay] granted webhook refused - unknown order');
            return $this->rejectWebhook();
        }

        $credentials = $this->maturityHelper->getApiCredentials($order->getStoreId());
        $webHookSecret = $credentials['webHookSecret'] ?? null;
        if (empty($webHookSecret)) {
            $this->logger->warning(
                '[younited pay] granted webhook refused - no webhook secret configured for store ' . $order->getStoreId()
            );
            return $this->rejectWebhook();
        }

        $this->client->setCredential('', $webHookSecret);
        /** @var AbstractResponse $response */
        $response = $this->client->retrieveCallbackResponse();
        if ($response->getStatusCode() === 401) {
            $this->logger->warning('[younited pay] granted webhook refused - invalid signature');
            return $this->rejectWebhook();
        }

        if (!$this->orderGuard->isYounitedOrder($order)
            || PaymentApi::isV2Payment($order->getPayment()->getAdditionalInformation())
        ) {
            $this->logger->critical(
                '[younited pay] granted webhook refused for order ' . $order->getIncrementId() . ' (not a legacy Younited order)'
            );
            return $this->returnResponse(400, false, 'Order cannot be processed');
        }

        if (!$this->orderGuard->isAwaitingPayment($order)) {
            if ($order->getState() === \Magento\Sales\Model\Order::STATE_PROCESSING) {
                return $this->returnResponse(200, true, 'Order already processed');
            }
            // e.g. order cancelled in Magento while the contract was granted: needs a manual check
            $this->logger->critical(
                '[younited pay] granted webhook for order ' . $order->getIncrementId()
                . ' which is not awaiting payment (state ' . $order->getState() . ')'
            );
            return $this->returnResponse(200, false, 'Order is not awaiting payment');
        }

        // The webhook must be about the contract currently attached to the order
        $contractReference = (string) ($order->getPayment()->getAdditionalInformation('Payment ID') ?? '');
        $callbackReference = $this->client->getCallbackContractReference($response);
        if ($callbackReference !== null && $callbackReference !== $contractReference) {
            $this->logger->critical(sprintf(
                '[younited pay] granted webhook for order %s refers to contract %s, order contract is %s',
                $order->getIncrementId(),
                $callbackReference,
                $contractReference
            ));
            return $this->returnResponse(200, false, 'Contract does not match the order');
        }

        if ($this->isContractConfirmed($order) === false) {
            $this->logger->warning(
                '[younited pay] granted webhook for order ' . $order->getIncrementId() . ' - contract not confirmed'
            );
            return $this->returnResponse(200, true, 'Contract not confirmed');
        }

        try {
            $this->executeOrderLocked($order);
        } catch (\Exception $e) {
            $this->logger->critical(
                '[younited pay] executeOrder failed for order ' . $order->getIncrementId(),
                ['exception' => $e]
            );
            // Non-2xx so that Younited retries the webhook
            return $this->returnResponse(500, false, 'Order processing failed');
        }

        return $this->returnResponse(200, true, 'Order processed successfully');
    }

    /**
     * Invoice the order under a per-order lock
     *
     * The customer return and the granted webhook can arrive at the same time: the order is
     * re-loaded once the lock is held, so the second request sees the first one's invoice.
     *
     * @param \Magento\Sales\Api\Data\OrderInterface $order
     *
     * @return \Magento\Framework\Controller\Result\Redirect
     * @throws \RuntimeException when the order is still locked by another request
     */
    protected function executeOrderLocked($order)
    {
        $lockName = 'younitedpay_order_' . (int) $order->getEntityId();
        if (!$this->lockManager->lock($lockName, self::LOCK_TIMEOUT)) {
            throw new \RuntimeException('Order ' . $order->getIncrementId() . ' is being processed');
        }

        try {
            $freshOrder = $this->orderFactory->create()->load((int) $order->getEntityId());
            return $this->executeOrder($freshOrder);
        } finally {
            $this->lockManager->unlock($lockName);
        }
    }

    /**
     * Make the order
     *
     * @param \Magento\Sales\Api\Data\OrderInterface $order
     *
     * @return \Magento\Framework\Controller\Result\Redirect $resultRedirect
     */
    protected function executeOrder($order)
    {
        $resultRedirect = $this->resultRedirectFactory->create();

        // Only an order still waiting for its payment may be invoiced
        if (!$this->orderGuard->isAwaitingPayment($order)) {
            if ($order->getState() === \Magento\Sales\Model\Order::STATE_PROCESSING) {
                return $resultRedirect->setPath('checkout/onepage/success');
            }
            $this->logger->critical(
                '[younited pay] granted contract for order ' . $order->getIncrementId()
                . ' which is not awaiting payment (state ' . $order->getState() . ')'
            );
            return $resultRedirect->setPath('checkout/cart');
        }

        $orderState = \Magento\Sales\Model\Order::STATE_PROCESSING;
        $orderStatus = $this->scopeConfig->getValue(
            Config::XML_PATH_ORDER_STATUS_PROCESSING,
            \Magento\Store\Model\ScopeInterface::SCOPE_STORE,
            $order->getStoreId()
        );

        $automaticInvoice = $this->scopeConfig->getValue(
            Config::XML_PATH_INVOICE_MODE,
            \Magento\Store\Model\ScopeInterface::SCOPE_STORE,
            $order->getStoreId()
        ) !== Config::INVOICE_MODE_MANUAL;

        if ($order->canInvoice() && $automaticInvoice) {
            $invoice = $this->invoiceService->prepareInvoice($order);
            $invoice->register();

            if ($invoice->canCapture()) {
                $invoice->capture();
            }

            // Invoice and order are persisted in a single DB transaction
            $order->setState($orderState)->setStatus($orderStatus);

            $this->transaction
                ->addObject($invoice)
                ->addObject($invoice->getOrder())
                ->save();

            // The invoice number is only known once it is saved
            $order->addStatusHistoryComment(
                __('Customer successfully returns from Younited Pay. Invoice creation #%1.', $invoice->getIncrementId())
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
        } else {
            $order->setState($orderState)->setStatus($orderStatus);
            if (!$automaticInvoice) {
                $order->addStatusHistoryComment(__('Younited Pay payment accepted. The invoice is to be created manually.'))
                    ->setIsCustomerNotified(false);
            }
            $this->orderRepository->save($order);
            if (!$automaticInvoice) {
                $this->sendOrderConfirmation($order);
            }
        }

        return $resultRedirect->setPath('checkout/onepage/success');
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
     * Check if contract is correctly confirmed
     *
     * @param \Magento\Sales\Api\Data\OrderInterface $order
     *
     * @return bool
     */
    protected function isContractConfirmed($order)
    {
        $credentials = $this->maturityHelper->getApiCredentials($order->getStoreId());
        $informations = $order->getPayment()->getAdditionalInformation();
        $contractReference = $informations['Payment ID'] ?? null;
        if (empty($credentials) || empty($contractReference)) {
            return false;
        }

        $body = new LoadContract();
        $body->setContractReference($contractReference);
        $request = (new LoadContractRequest())->setModel($body);
        if ($credentials['mode'] === 'dev') {
            $request = $request->enableSandbox();
        }

        try {
            $response = $this->client->setCredential(
                $credentials['clientId'],
                $credentials['clientSecret']
            )->sendRequest($request);
        } catch (\Exception $e) {
            $this->logger->critical(
                '[younited pay] cannot load contract for order ' . $order->getIncrementId(),
                ['exception' => $e]
            );
            return false;
        }

        $statusOrderDone = ['GRANTED', 'CONFIRMED', 'FINANCED'];
        if ($response->getStatusCode() == 200) {
            $output = json_decode((string) $response->getBody(), true);
            if (isset($output['status']) && in_array($output['status'], $statusOrderDone, true) === true) {
                return $this->contractMatchesOrder($output, $order);
            }
        }

        return false;
    }

    /**
     * Whether the loaded contract was created for this order (amount and merchant reference)
     *
     * @param array $contract LoadContract response
     * @param \Magento\Sales\Api\Data\OrderInterface $order
     *
     * @return bool
     */
    private function contractMatchesOrder(array $contract, $order)
    {
        $incrementId = (string) $order->getIncrementId();
        $contractAmount = $contract['basket']['basketAmount'] ?? null;
        $merchantReference = $contract['merchantOrderContext']['merchantReference'] ?? null;

        if ($contractAmount === null || $merchantReference === null) {
            $this->logger->warning(
                '[younited pay] contract of order ' . $incrementId . ' has no amount or merchant reference to compare'
            );
            return true;
        }

        if (abs(round((float) $contractAmount, 2) - round((float) $order->getGrandTotal(), 2)) > 0.01) {
            $this->contractMismatch = true;
            $this->logger->critical('[younited pay] contract amount does not match order ' . $incrementId);
            return false;
        }

        if ((string) $merchantReference !== $incrementId) {
            $this->contractMismatch = true;
            $this->logger->critical('[younited pay] contract merchant reference does not match order ' . $incrementId);
            return false;
        }

        return true;
    }

    /**
     * Uniform response for every webhook refused before the signature is verified
     *
     * @return \Magento\Framework\Controller\Result\Json
     */
    protected function rejectWebhook()
    {
        return $this->returnResponse(401, false, 'Webhook is not valid');
    }

    /**
     * Return response for Webhooks
     * @param int $code - HTTP response code
     * @param bool $accepted - if the webhook is accepted or not
     * @param string $message - generic message returned in response (never internal details)
     * @return \Magento\Framework\Controller\Result\Json
     */
    protected function returnResponse($code = 200, $accepted = true, $message = '')
    {
        $resultJson = $this->resultJsonFactory->create();
        $resultJson->setHttpResponseCode((int) $code);
        return $resultJson->setData(['response_code' => $code, 'accepted' => $accepted, 'message' => $message]);
    }

    /**
     * For POST requests
     *
     * @param RequestInterface $request
     *
     * @return InvalidRequestException|null
     */
    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    /**
     * For POST requests
     *
     * @param RequestInterface $request
     *
     * @return bool|null
     */
    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }
}
