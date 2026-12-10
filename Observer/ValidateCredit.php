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

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\DataObject;
use Magento\Framework\Event\Observer;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Sales\Api\Data\OrderPaymentInterface;
use Magento\Sales\Api\OrderPaymentRepositoryInterface;
use Magento\Store\Model\ScopeInterface;
use YounitedCredit\YounitedPay\Helper\Config;
use YounitedCredit\YounitedPay\Helper\Maturity;
use YounitedCredit\YounitedPay\Helper\YounitedClient;
use YounitedCredit\YounitedPay\Model\Logger\YounitedLogger;
use YounitedCredit\YounitedPay\Model\V2\PaymentApi;
use YounitedCredit\YounitedPay\Observer\RequestHandler;
use YounitedPaySDK\Model\ActivateContract;
use YounitedPaySDK\Model\ConfirmContract;
use YounitedPaySDK\Request\ActivateContractRequest;
use YounitedPaySDK\Request\ConfirmContractRequest;

class ValidateCredit extends RequestHandler
{
    /**
     * @var ScopeConfigInterface
     */
    protected $scopeConfig;

    /**
     * @var OrderPaymentRepositoryInterface
     */
    private $paymentRepository;

    /**
     * @var PaymentApi
     */
    private $paymentApi;

    /**
     * ValidateCredit constructor.
     *
     * @param Maturity $maturityHelper
     * @param DateTime $date
     * @param ManagerInterface $messageManager
     * @param YounitedLogger $logger
     * @param YounitedClient $client
     * @param ScopeConfigInterface $scopeConfig
     * @param OrderPaymentRepositoryInterface $paymentRepository
     * @param PaymentApi $paymentApi
     */
    public function __construct(
        Maturity $maturityHelper,
        DateTime $date,
        ManagerInterface $messageManager,
        YounitedLogger $logger,
        YounitedClient $client,
        ScopeConfigInterface $scopeConfig,
        OrderPaymentRepositoryInterface $paymentRepository,
        PaymentApi $paymentApi
    ) {
        $this->paymentApi = $paymentApi;
        parent::__construct($maturityHelper, $date, $messageManager, $logger, $client);

        $this->scopeConfig = $scopeConfig;
        $this->paymentRepository = $paymentRepository;
    }

    /**
     * Confirm / activate the contract once the order save is committed
     *
     * Runs after the DB transaction so that no remote call is made while order rows are locked.
     * A failed call leaves the contract status unchanged: the reconciliation cron retries it.
     *
     * @param Observer $observer
     *
     * @return $this
     */
    public function execute(Observer $observer)
    {
        /** @var \Magento\Sales\Model\Order $order */
        $order = $observer->getEvent()->getOrder();
        if (!$order instanceof \Magento\Sales\Model\Order || $order->getDisableYounitedCall()) {
            return $this;
        }

        try {
            $this->synchronize($order, true);
        } catch (\Exception $e) {
            $this->logger->critical(
                '[younited pay] contract update failed for order ' . $order->getIncrementId(),
                ['exception' => $e]
            );
        }

        return $this;
    }

    /**
     * Send the contract confirmation / activation the order state calls for
     *
     * @param \Magento\Sales\Model\Order $order
     * @param bool $interactive whether admin messages may be shown (false from cron)
     *
     * @return bool false when a Younited call failed
     */
    public function synchronize(\Magento\Sales\Model\Order $order, bool $interactive = false): bool
    {
        $payment = $order->getPayment();
        if (!$payment instanceof DataObject && !$payment instanceof OrderPaymentInterface) {
            return true;
        }

        if ($payment->getMethod() != 'younited') {
            return true;
        }

        $informations = $payment->getAdditionalInformation();
        if (empty($informations['Payment ID']) || !isset($informations['Payment Status'])) {
            // No Younited contract was initialised for this order: nothing to confirm or activate
            return true;
        }

        $initialInformations = $informations;
        $success = true;
        $triggerStatus = explode(',', (string) $this->scopeConfig->getValue(
            Config::XML_PATH_TRIGGER_STATUS,
            ScopeInterface::SCOPE_STORE,
            $order->getStoreId()
        ));

        if (PaymentApi::isV2Payment($informations)) {
            return $this->executePayment($order, $payment, $informations, $triggerStatus, $interactive);
        }

        if ($order->getState() == 'processing'
            && $informations['Payment Status'] == Config::CREDIT_STATUS_TO_CONFIRME) {
            $request = new ConfirmContractRequest();
            $body = new ConfirmContract();
            $body->setMerchantOrderId($order->getIncrementId());

            $result = $this->sendRequest(
                $body,
                $request,
                $informations,
                (int) $order->getStoreId(),
                Config::CREDIT_STATUS_CONFIRMED
            );
            if ($result === false) {
                $success = false;
            } else {
                $informations = $result;
            }
        }

        if ($success && in_array($order->getStatus(), $triggerStatus) &&
            ($informations['Payment Status'] ?? null) == Config::CREDIT_STATUS_CONFIRMED) {
            $request = new ActivateContractRequest();
            $body = new ActivateContract();

            $result = $this->sendRequest(
                $body,
                $request,
                $informations,
                (int) $order->getStoreId(),
                Config::CREDIT_STATUS_ACTIVATED,
                $interactive ? 'Younited Credit activation failed.' : ''
            );
            if ($result === false) {
                $success = false;
            } else {
                $informations = $result;
            }
        }

        if ($informations !== $initialInformations) {
            // The order is already saved: only the payment holding the contract status is persisted
            $payment->setAdditionalInformation($informations);
            $this->paymentRepository->save($payment);
        }

        return $success;
    }

    /**
     * Execute an accepted payment once the order reaches a trigger status
     *
     * There is no confirmation step with the payments API: an accepted payment ("Confirmed" once
     * the order is invoiced) is only executed.
     *
     * @param \Magento\Sales\Model\Order $order
     * @param OrderPaymentInterface|DataObject $payment
     * @param array $informations
     * @param string[] $triggerStatus
     * @param bool $interactive
     *
     * @return bool false when the Younited call failed
     */
    private function executePayment($order, $payment, array $informations, array $triggerStatus, bool $interactive)
    {
        if (!in_array($order->getStatus(), $triggerStatus)
            || ($informations['Payment Status'] ?? null) !== Config::CREDIT_STATUS_CONFIRMED
        ) {
            return true;
        }

        if (!$this->paymentApi->execute((string) $informations['Payment ID'], (int) $order->getStoreId())) {
            if ($interactive) {
                $this->messageManager->addErrorMessage(__('Younited Pay: the payment could not be executed.'
                    . ' It will be retried automatically.'));
            }
            return false;
        }

        $informations['Payment Status'] = Config::CREDIT_STATUS_ACTIVATED;
        $informations['Payment Status updated on'] = $this->date->date();
        $payment->setAdditionalInformation($informations);
        $this->paymentRepository->save($payment);
        if ($interactive) {
            $this->messageManager->addSuccessMessage(__('Younited Pay payment executed.'));
        }

        return true;
    }

    /**
     * Check infos
     *
     * @param string[] $informations
     *
     * @throws LocalizedException
     */
    public function checkInfos($informations)
    {
        if (!isset($informations['Payment ID']) || !isset($informations['Payment Status'])) {
            throw new LocalizedException(__('Cannot find Younited Credit payment informations.'));
        }
    }
}
