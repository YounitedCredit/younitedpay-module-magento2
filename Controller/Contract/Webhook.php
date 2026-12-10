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
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use YounitedCredit\YounitedPay\Helper\Config;
use YounitedCredit\YounitedPay\Helper\YounitedClient;
use YounitedCredit\YounitedPay\Model\OrderGuard;
use YounitedCredit\YounitedPay\Model\V2\PaymentApi;
use YounitedPaySDK\Model\LoadContract;
use YounitedPaySDK\Request\LoadContractRequest;
use YounitedPaySDK\Response\AbstractResponse;

class Webhook extends Action implements \Magento\Framework\App\CsrfAwareActionInterface
{
    /**
     * @var \YounitedCredit\YounitedPay\Helper\Maturity
     */
    protected $maturityHelper;

    /**
     * @var \YounitedCredit\YounitedPay\Model\Logger\YounitedLogger
     */
    protected $logger;

    /**
     * @var JsonFactory
     */
    private $resultJsonFactory;

    /**
     * @var \Magento\Sales\Model\RefundOrder
     */
    protected $refundOrder;

    /**
     * @var \Magento\Sales\Model\Order\Creditmemo\ItemCreationFactory
     */
    protected $itemCreationFactory;

    /**
     * @var \Magento\Sales\Api\OrderRepositoryInterface
     */
    protected $orderRepository;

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
     * @var \Magento\Framework\Stdlib\DateTime\DateTime
     */
    private $date;

    /**
     * Webhook actions registered on contract initialisation
     */
    private const HANDLED_ACTIONS = ['cancel', 'withdrawn'];

    /**
     * Contract statuses for which the order must be cancelled / refunded
     */
    private const TERMINAL_CONTRACT_STATUSES = ['CANCELED', 'WITHDRAWN'];

    /**
     * Webhook constructor.
     *
     * @param JsonFactory $resultJsonFactory
     * @param \YounitedCredit\YounitedPay\Helper\Maturity $maturityHelper
     * @param \Magento\Sales\Api\OrderRepositoryInterface $orderRepository
     * @param \Magento\Sales\Model\RefundOrder $refundOrder
     * @param \Magento\Sales\Model\Order\Creditmemo\ItemCreationFactory $itemCreationFactory
     * @param \YounitedCredit\YounitedPay\Model\Logger\YounitedLogger $logger
     * @param \Magento\Framework\App\Action\Context $context
     * @param \Magento\Sales\Api\OrderManagementInterface $orderManagement
     * @param \YounitedCredit\YounitedPay\Model\Logger\YounitedLogger $logger
     * @param YounitedClient $client
     * @param OrderGuard $orderGuard
     * @param \Magento\Framework\Stdlib\DateTime\DateTime $date
     */
    public function __construct(
        JsonFactory $resultJsonFactory,
        \YounitedCredit\YounitedPay\Helper\Maturity $maturityHelper,
        \Magento\Sales\Api\OrderRepositoryInterface $orderRepository,
        \Magento\Sales\Model\RefundOrder $refundOrder,
        \Magento\Sales\Model\Order\Creditmemo\ItemCreationFactory $itemCreationFactory,
        \Magento\Framework\App\Action\Context $context,
        \Magento\Sales\Api\OrderManagementInterface $orderManagement,
        \YounitedCredit\YounitedPay\Model\Logger\YounitedLogger $logger,
        YounitedClient $client,
        OrderGuard $orderGuard,
        \Magento\Framework\Stdlib\DateTime\DateTime $date
    ) {
        $this->orderGuard = $orderGuard;
        $this->date = $date;
        $this->resultJsonFactory = $resultJsonFactory;
        $this->maturityHelper = $maturityHelper;
        $this->orderRepository = $orderRepository;
        $this->refundOrder = $refundOrder;
        $this->itemCreationFactory = $itemCreationFactory;
        $this->client = $client;
        $this->orderManagement = $orderManagement;
        $this->logger = $logger;
        parent::__construct($context);
    }

    /**
     * Execute method
     *
     * @return \Magento\Framework\Controller\Result\Json
     */
    public function execute()
    {
        $action = (string) $this->getRequest()->getParam('action');
        $orderId = (int) $this->getRequest()->getParam('order');

        if (!in_array($action, self::HANDLED_ACTIONS, true)) {
            return $this->returnResponse(400, false, 'Webhook action is not handled');
        }

        // Every refusal before the signature is verified returns the same response
        try {
            $order = $this->orderRepository->get($orderId);
        } catch (\Exception $e) {
            $this->logger->warning('[younited pay] ' . $action . ' webhook refused - unknown order');
            return $this->rejectWebhook();
        }

        $credentials = $this->maturityHelper->getApiCredentials($order->getStoreId());
        $webHookSecret = $credentials['webHookSecret'] ?? null;
        if (empty($webHookSecret)) {
            $this->logger->warning(
                '[younited pay] ' . $action . ' webhook refused - no webhook secret configured for store '
                . $order->getStoreId()
            );
            return $this->rejectWebhook();
        }

        $this->client->setCredential('', $webHookSecret);
        /** @var AbstractResponse $response */
        $response = $this->client->retrieveCallbackResponse();
        if ($response->getStatusCode() === 401) {
            $this->logger->warning('[younited pay] ' . $action . ' webhook refused - invalid signature');
            return $this->rejectWebhook();
        }

        $incrementId = $order->getIncrementId();
        if (!$this->orderGuard->isYounitedOrder($order)
            || PaymentApi::isV2Payment($order->getPayment()->getAdditionalInformation())
        ) {
            // Payments created with the payments API are notified on younited/contract/notification
            $this->logger->critical(
                '[younited pay] ' . $action . ' webhook refused for order ' . $incrementId . ' (not a Younited order)'
            );
            return $this->returnResponse(400, false, 'Order cannot be processed');
        }

        $payment = $order->getPayment();
        $informations = $payment->getAdditionalInformation();
        $contractReference = $informations['Payment ID'] ?? null;
        if (empty($contractReference)) {
            $this->logger->warning('[younited pay] ' . $action . ' webhook for order ' . $incrementId . ' without contract');
            return $this->returnResponse(200, true, 'No contract for this order');
        }

        // The webhook must be about the contract currently attached to the order
        $callbackReference = $this->client->getCallbackContractReference($response);
        if ($callbackReference !== null && $callbackReference !== (string) $contractReference) {
            $this->logger->critical(sprintf(
                '[younited pay] %s webhook for order %s refers to contract %s, order contract is %s',
                $action,
                $incrementId,
                $callbackReference,
                $contractReference
            ));
            return $this->returnResponse(200, false, 'Contract does not match the order');
        }

        if (($informations['Payment Status'] ?? null) === Config::CREDIT_STATUS_CANCELED) {
            return $this->returnResponse(200, true, 'Contract already canceled');
        }

        // Never trust the callback alone: re-load the contract status from the API
        $contractStatus = $this->loadContractStatus($contractReference, $credentials);
        if ($contractStatus === null) {
            $this->logger->critical('[younited pay] cannot load contract status for order ' . $incrementId);
            return $this->returnResponse(500, false, 'Cannot load contract');
        }

        if (!in_array($contractStatus, self::TERMINAL_CONTRACT_STATUSES, true)) {
            $this->logger->warning(sprintf(
                '[younited pay] %s webhook for order %s ignored - contract status %s',
                $action,
                $incrementId,
                $contractStatus
            ));
            return $this->returnResponse(200, true, 'Contract not canceled on API response.');
        }

        // Mark the contract as canceled before any refund, so that the credit memo
        // observer does not send a cancel request for an already canceled contract.
        $informations['Payment Status'] = Config::CREDIT_STATUS_CANCELED;
        $informations['Payment Status updated on'] = $this->date->date();
        $payment->setAdditionalInformation($informations);

        $canCreditMemo = false;
        try {
            $canCreditMemo = $order->canCreditMemo();
        } catch (\Exception $e) {
            // Order without invoice: it is only cancelled
        }

        if ($canCreditMemo === true) {
            try {
                $this->refundOrder->execute($order->getEntityId(), $this->getItemsToRefund($order));
            } catch (\Exception $e) {
                $this->logger->critical(
                    '[younited pay] refund failed for order ' . $incrementId . ' after contract ' . $contractStatus,
                    ['exception' => $e]
                );
                // Non-2xx so that Younited retries the webhook
                return $this->returnResponse(500, false, 'Refund failed');
            }
            $message = 'Order refunded after contract cancellation';
        } else {
            try {
                if ($this->orderManagement->cancel($order->getEntityId()) === false) {
                    $this->logger->warning('[younited pay] order ' . $incrementId . ' cannot be cancelled (state '
                        . $order->getState() . ')');
                }
            } catch (\Exception $e) {
                $this->logger->critical(
                    '[younited pay] cancel failed for order ' . $incrementId . ' after contract ' . $contractStatus,
                    ['exception' => $e]
                );
                return $this->returnResponse(500, false, 'Cancel failed');
            }
            $message = 'Order cancelled after contract cancellation';
        }

        // Persist the contract status so that a new delivery of this webhook has no effect
        $order->addStatusHistoryComment(
            __('Younited Pay contract %1 (%2).', strtolower($contractStatus), $contractReference)
        )->setIsCustomerNotified(false);
        $this->orderRepository->save($order);

        $this->logger->info('[younited pay] ' . $message . ' ' . $incrementId);
        return $this->returnResponse(200, true, $message);
    }

    /**
     * Load the contract status from the Younited API
     *
     * @param string $contractReference
     * @param array $credentials
     *
     * @return string|null null when the contract cannot be loaded
     */
    private function loadContractStatus($contractReference, array $credentials)
    {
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
            $this->logger->critical('[younited pay] load contract error', ['exception' => $e]);
            return null;
        }

        if ($response->getStatusCode() != 200) {
            return null;
        }
        $output = json_decode((string) $response->getBody(), true);

        return isset($output['status']) ? (string) $output['status'] : null;
    }

    /**
     * Credit memo items: remaining invoiced quantity of parent items only
     *
     * @param \Magento\Sales\Api\Data\OrderInterface $order
     *
     * @return \Magento\Sales\Api\Data\CreditmemoItemCreationInterface[]
     */
    private function getItemsToRefund($order)
    {
        $itemsToRefund = [];
        /** @var \Magento\Sales\Api\Data\OrderItemInterface $item */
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
