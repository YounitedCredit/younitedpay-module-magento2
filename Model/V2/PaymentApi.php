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

use YounitedCredit\YounitedPay\Helper\Maturity;
use YounitedCredit\YounitedPay\Helper\YounitedClient;
use YounitedCredit\YounitedPay\Model\Logger\YounitedLogger;
use YounitedPaySDK\Model\AbstractModel;
use YounitedPaySDK\Model\NewAPI\Request\CancelPayment;
use YounitedPaySDK\Model\NewAPI\Request\ExecutePayment;
use YounitedPaySDK\Model\NewAPI\Request\GetPayment;
use YounitedPaySDK\Model\NewAPI\Request\RefundPayment;
use YounitedPaySDK\Request\AbstractRequest;
use YounitedPaySDK\Request\NewAPI\CancelPaymentRequest;
use YounitedPaySDK\Request\NewAPI\ExecutePaymentRequest;
use YounitedPaySDK\Request\NewAPI\GetPaymentRequest;
use YounitedPaySDK\Request\NewAPI\RefundPaymentRequest;

/**
 * Younited Pay payments API (version 2025-01-01): read, execute, cancel and refund a payment
 */
class PaymentApi
{
    public const API_VERSION = '2025-01-01';

    public const STATUS_INITIALIZED = 'Initialized';
    public const STATUS_APPROVED = 'Approved';
    public const STATUS_ACCEPTED = 'Accepted';
    public const STATUS_EXECUTED = 'Executed';
    public const STATUS_CANCELLED = 'Cancelled';
    public const STATUS_FAILED = 'Failed';

    /**
     * Payment granted by Younited: the order can be invoiced
     */
    public const PAID_STATUSES = [self::STATUS_ACCEPTED, self::STATUS_EXECUTED];

    /**
     * Customer journey not finished yet
     */
    public const PENDING_STATUSES = [self::STATUS_INITIALIZED, self::STATUS_APPROVED];

    /**
     * Payment refused or cancelled
     */
    public const REFUSED_STATUSES = [self::STATUS_CANCELLED, self::STATUS_FAILED];

    /**
     * HTTP codes of a successful execute / cancel / refund
     */
    private const SUCCESS_CODES = [200, 201, 204];

    /**
     * @var Maturity
     */
    private $maturityHelper;

    /**
     * @var YounitedClient
     */
    private $client;

    /**
     * @var YounitedLogger
     */
    private $logger;

    /**
     * @param Maturity $maturityHelper
     * @param YounitedClient $client
     * @param YounitedLogger $logger
     */
    public function __construct(
        Maturity $maturityHelper,
        YounitedClient $client,
        YounitedLogger $logger
    ) {
        $this->maturityHelper = $maturityHelper;
        $this->client = $client;
        $this->logger = $logger;
    }

    /**
     * Whether the payment information was created with this API (otherwise: legacy contract)
     *
     * @param array|null $informations payment additional information
     *
     * @return bool
     */
    public static function isV2Payment($informations): bool
    {
        if (!is_array($informations)) {
            return false;
        }

        return ($informations['API Version'] ?? null) === self::API_VERSION
            || array_key_exists('Contract Reference', $informations);
    }

    /**
     * Load a payment
     *
     * @param string $paymentId
     * @param int|string $storeId
     *
     * @return array|null payment data (id, status, amount, refundedAmount, isRefunded...), null on error
     */
    public function getPayment(string $paymentId, $storeId)
    {
        $response = $this->send((new GetPayment())->setId($paymentId), new GetPaymentRequest(), $storeId, [200]);
        if ($response === null) {
            return null;
        }

        $payment = json_decode((string) $response->getBody(), true);
        if (!is_array($payment) || !isset($payment['status'])) {
            $this->logger->warning('[younited pay] GetPayment ' . $paymentId . ' - unexpected response');
            return null;
        }

        return $payment;
    }

    /**
     * Execute an accepted payment (funds are released to the merchant)
     *
     * @param string $paymentId
     * @param int|string $storeId
     *
     * @return bool
     */
    public function execute(string $paymentId, $storeId): bool
    {
        return $this->send((new ExecutePayment())->setId($paymentId), new ExecutePaymentRequest(), $storeId) !== null;
    }

    /**
     * Cancel a payment that is not executed
     *
     * @param string $paymentId
     * @param int|string $storeId
     *
     * @return bool
     */
    public function cancel(string $paymentId, $storeId): bool
    {
        return $this->send((new CancelPayment())->setId($paymentId), new CancelPaymentRequest(), $storeId) !== null;
    }

    /**
     * Refund (part of) an executed payment
     *
     * @param string $paymentId
     * @param float $amount
     * @param string $idempotencyKey same key for a retry of the same refund, unique otherwise
     * @param int|string $storeId
     *
     * @return bool
     */
    public function refund(string $paymentId, float $amount, string $idempotencyKey, $storeId): bool
    {
        $body = (new RefundPayment())
            ->setPaymentId($paymentId)
            ->setAmount(round($amount, 2))
            ->setIdempotencyKey($idempotencyKey);

        return $this->send($body, new RefundPaymentRequest(), $storeId) !== null;
    }

    /**
     * Send a request with the credentials of the store
     *
     * @param AbstractModel $body
     * @param AbstractRequest $request
     * @param int|string $storeId
     * @param int[] $successCodes
     *
     * @return \YounitedPaySDK\Response\AbstractResponse|null null on error
     */
    private function send(AbstractModel $body, AbstractRequest $request, $storeId, array $successCodes = self::SUCCESS_CODES)
    {
        $name = (new \ReflectionClass($request))->getShortName();
        try {
            $credentials = $this->maturityHelper->getApiCredentials($storeId);
            if ($credentials === false) {
                return null;
            }
            if ($credentials['mode'] === 'dev') {
                $request = $request->enableSandbox();
            }
            $request = $request->setModel($body);

            $response = $this->client
                ->setCredential($credentials['clientId'], $credentials['clientSecret'])
                ->sendRequest($request);
        } catch (\Exception $e) {
            $this->logger->critical('[younited pay] ' . $name . ' error', ['exception' => $e]);
            return null;
        }

        if (!in_array((int) $response->getStatusCode(), $successCodes, true)) {
            $this->logger->warning('[younited pay] ' . $name . ' failed - status code: ' . $response->getStatusCode());
            return null;
        }

        return $response;
    }
}
