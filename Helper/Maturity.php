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

namespace YounitedCredit\YounitedPay\Helper;

use Magento\Framework\App\ObjectManager;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Locale\Resolver;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;
Use YounitedCredit\YounitedPay\Helper\YounitedClient;
use YounitedCredit\YounitedPay\Model\YounitedCacheHandler;
use YounitedPaySDK\Model\NewAPI\Request\GetOffers;
use YounitedPaySDK\Model\NewAPI\Request\GetPayment;
use YounitedPaySDK\Request\NewAPI\GetPaymentOptionsRequest;
use YounitedPaySDK\Request\NewAPI\GetPaymentRequest;

class Maturity
{
    /**
     * Core store config
     *
     * @var \Magento\Framework\App\Config\ScopeConfigInterface
     */
    protected $scopeConfig;

    /**
     * @var \Magento\Framework\Math\Random
     */
    protected $mathRandom;

    /**
     * @var Json
     */
    protected $serializer;

    /**
     * @var \Magento\Store\Model\StoreManagerInterface
     */
    protected $storeManager;

    /**
     * @var \YounitedCredit\YounitedPay\Model\Logger\YounitedLogger
     */
    protected $logger;

    /**
     * @var \Magento\Store\Model\Store
     */
    protected $store;

    /**
     * @var YounitedCacheHandler
     */
    protected $cacheHandler;

    /**
     * @var bool
     */
    protected $debugAPI = false;

    /**
     * @var array
     */
    protected $maturityCache = [];

    /**
     * @var \Magento\Framework\Locale\Resolver
     */
    protected $localeResolver;

    /**
     * @var YounitedClient
     */
    private $client;

    /**
     * Maturity constructor.
     *
     * @param \Magento\Framework\App\Config\ScopeConfigInterface $scopeConfig
     * @param \Magento\Framework\Math\Random $mathRandom
     * @param \Magento\Store\Model\StoreManagerInterface $storeManager
     * @param \YounitedCredit\YounitedPay\Model\Logger\YounitedLogger $logger
     * @param YounitedCacheHandler $cacheHandler
     * @param \Magento\Framework\Locale\Resolver $localeResolver
     * @param YounitedClient $client
     * @param Json|null $serializer
     */
    public function __construct(
        \Magento\Framework\App\Config\ScopeConfigInterface $scopeConfig,
        \Magento\Framework\Math\Random $mathRandom,
        \Magento\Store\Model\StoreManagerInterface $storeManager,
        \YounitedCredit\YounitedPay\Model\Logger\YounitedLogger $logger,
        YounitedCacheHandler $cacheHandler,
        Resolver $localeResolver,
        YounitedClient $client,
        ?Json $serializer = null
    ) {
        $this->scopeConfig = $scopeConfig;
        $this->mathRandom = $mathRandom;
        $this->storeManager = $storeManager;
        $this->client = $client;
        $this->logger = $logger;
        $this->cacheHandler = $cacheHandler;
        $this->localeResolver = $localeResolver;
        $this->serializer = $serializer ?: ObjectManager::getInstance()->get(Json::class);
        $this->debugAPI = (bool) $this->scopeConfig->getValue(Config::XML_PATH_API_DEBUG, ScopeInterface::SCOPE_STORE);
    }

    /**
     * Retrieve fixed amount value
     *
     * @param int|float|string|null $amount
     *
     * @return float|null
     */
    public function fixAmount($amount)
    {
        return !empty($amount) ? (float)$amount : null;
    }

    /**
     * Generate a storable representation of a value
     *
     * @param int|float|string|array $value
     *
     * @return string
     */
    protected function serializeValue($value)
    {
        if (is_numeric($value)) {
            $data = (float)$value;
            return (string)$data;
        } elseif (is_array($value)) {
            $data = [];
            foreach ($value as $installment => $amount) {
                if (!array_key_exists($installment, $data)) {
                    $data[$installment] = [
                        'min' => $this->fixAmount($amount['min']),
                        'max' => $this->fixAmount($amount['max'])
                    ];
                }
            }
            if (count($data) == 1 && array_key_exists($this->getDefaultMaturity(), $data)) {
                return (string)$data[$this->getDefaultMaturity()];
            }
            return $this->serializer->serialize($data);
        } else {
            return $value;
        }
    }

    /**
     * Create a value from a storable representation
     *
     * @param int|float|string $value
     *
     * @return array
     */
    protected function unserializeValue($value)
    {
        if (is_numeric($value)) {
            return [$this->getDefaultMaturity() => $this->fixAmount($value)];
        } elseif (is_string($value) && !empty($value)) {
            return $this->serializer->unserialize($value);
        } else {
            return [];
        }
    }

    /**
     * Check whether value is in form retrieved by _encodeArrayFieldValue()
     *
     * @param string|array $value
     *
     * @return bool
     */
    protected function isEncodedArrayFieldValue($value)
    {
        if (!is_array($value)) {
            return false;
        }
        unset($value['__empty']);
        foreach ($value as $row) {
            if (!is_array($row)
                || !array_key_exists('installments', $row)
                || !array_key_exists('min_amount', $row)
                || !array_key_exists('max_amount', $row)
            ) {
                return false;
            }
        }
        return true;
    }

    /**
     * Encode value to be used in \Magento\Config\Block\System\Config\Form\Field\FieldArray\AbstractFieldArray
     *
     * @param array $value
     *
     * @return array
     */
    protected function encodeArrayFieldValue(array $value)
    {
        $result = [];

        foreach ($value as $installment => $amount) {
            $resultId = $this->mathRandom->getUniqueHash('_');
            $result[$resultId] = [
                'installments' => $installment,
                'min_amount' => $this->fixAmount($amount['min']),
                'max_amount' => $this->fixAmount($amount['max'])
            ];
        }
        return $result;
    }

    /**
     * Decode value from used in \Magento\Config\Block\System\Config\Form\Field\FieldArray\AbstractFieldArray
     *
     * @param array $value
     *
     * @return array
     */
    protected function decodeArrayFieldValue(array $value)
    {
        $result = [];
        unset($value['__empty']);
        foreach ($value as $row) {
            if (!is_array($row)
                || !array_key_exists('installments', $row)
                || !array_key_exists('min_amount', $row)
                || !array_key_exists('max_amount', $row)
            ) {
                continue;
            }
            $installment = $row['installments'];
            $minAmount = $this->fixAmount($row['min_amount']);
            $maxAmount = $this->fixAmount($row['max_amount']);

            $result[$installment] = ['min' => $minAmount, 'max' => $maxAmount];
        }
        return $result;
    }

    /**
     * Retrieve value from config
     *
     * @param float|string $productPrice
     * @param null|string|bool|int|Store $store
     *
     * @return array|null
     */
    public function getConfigValue($productPrice, $store)
    {
        $cacheKey = (string) $store;
        if (!isset($this->maturityCache[$cacheKey])) {
            $value = $this->scopeConfig->getValue(
                \YounitedCredit\YounitedPay\Helper\Config::XML_PATH_MATURITIES,
                \Magento\Store\Model\ScopeInterface::SCOPE_STORE,
                $store
            );
            $value = $this->unserializeValue($value);
            if ($this->isEncodedArrayFieldValue($value)) {
                $value = $this->decodeArrayFieldValue($value);
            }
            $this->maturityCache[$cacheKey] = is_array($value) ? $value : [];
        }

        // The configuration is cached per store; the amount filter is applied on every call
        $result = [];
        foreach ($this->maturityCache[$cacheKey] as $installment => $amount) {
            $amount['min'] = $this->fixAmount($amount['min']);
            $amount['max'] = $this->fixAmount($amount['max']);
            if ($productPrice < $amount['min'] || $productPrice > $amount['max']) {
                continue;
            }
            $result[$installment] = [
                'min' => $amount['min'],
                'max' => $amount['max']
            ];
        }

        return $result;
    }

    /**
     * Make value readable by \Magento\Config\Block\System\Config\Form\Field\FieldArray\AbstractFieldArray
     *
     * @param string|array $value
     *
     * @return array
     */
    public function makeArrayFieldValue($value)
    {
        $value = $this->unserializeValue($value);
        if (!$this->isEncodedArrayFieldValue($value)) {
            $value = $this->encodeArrayFieldValue($value);
        }

        return $value;
    }

    /**
     * Make value ready for store
     *
     * @param string|array $value
     *
     * @return string
     */
    public function makeStorableArrayFieldValue($value)
    {
        if ($this->isEncodedArrayFieldValue($value)) {
            $value = $this->decodeArrayFieldValue($value);
        }

        $value = $this->serializeValue($value);
        return $value;
    }

    /**
     * Get current Store
     *
     * @return \Magento\Store\Api\Data\StoreInterface|Store
     * @throws \Magento\Framework\Exception\NoSuchEntityException
     */
    public function getStore()
    {
        if (!$this->store) {
            $this->store = $this->storeManager->getStore();
        }

        return $this->store;
    }

    /**
     * Get Api Credentials
     *
     * @param false|int $storeId
     * @param false|int $website
     *
     * @return array|false
     * @throws LocalizedException
     * @throws \Magento\Framework\Exception\NoSuchEntityException
     */
    public function getApiCredentials($storeId = false, $website = false)
    {
        if ($storeId === false) {
            $storeId = $this->getStore()->getId();
        }

        $scope = ScopeInterface::SCOPE_STORE;
        if ($website) {
            $scope = ScopeInterface::SCOPE_WEBSITE;
        }
        $mode = $this->getConfig(Config::XML_PATH_API_DEV_MODE, $storeId, $scope);
        $production = $mode != 'dev' ? '_production' : '';
        $clientId = $this->getConfig(
            Config::XML_PATH_API_CLIENT_ID . $production,
            $storeId,
            $scope
        );
        $clientSecret = $this->getConfig(
            Config::XML_PATH_API_CLIENT_SECRET . $production,
            $storeId,
            $scope
        );
        $webHookSecret = $this->getConfig(
            Config::XML_PATH_API_SECRET_WEBHOOK . $production,
            $storeId,
            $scope
        );

        $shopCode = $this->getConfig(
            Config::XML_PATH_API_SHOP_CODE . $production,
            $storeId,
            $scope
        );

        if (!$clientId || !$clientSecret) {
            $this->logger->warning(__('Please check your Magento configuration client_id'
                . ' and client_secret to enable Younited Credit.'));

            return false;
        }

        return [
            'mode' => $mode,
            'clientId' => $clientId,
            'clientSecret' => $clientSecret,
            'webHookSecret' => $webHookSecret,
            'shopCode' => $shopCode,
        ];
    }

    /**
     * Get installments for spécified price
     *
     * @param float $price
     * @param int|string $storeId
     *
     * @return array|null
     * @throws \Magento\Framework\Exception\NoSuchEntityException
     */
    public function getInstallments(?float $price, $storeId)
    {
        $maturities = [];
        $credentials = $this->getApiCredentials($storeId);
        if ($credentials === false) {
            return $maturities;
        }
        $storeLocale = strstr($this->localeResolver->getLocale(), '_', true) ?? 'fr_Fallback';

        if ($price === null || !is_finite((float) $price) || (float) $price <= 1) {
            return $maturities;
        }
        $price = round((float) $price, 2);

        // No API call (and no cache entry) for an amount outside every configured maturity range
        $maturityConfig = $this->getConfigValue($price, $storeId);
        if (empty($maturityConfig)) {
            return $maturities;
        }

        $cacheKey = $credentials['mode'] . '_' . $credentials['clientId'] . '_' . number_format($price, 2, '.', '');
        $cacheOffers = $this->cacheHandler->getCache($cacheKey, 'offers');
        if (empty($cacheOffers) === false) {
            $this->logger->log('Retrieving cache offers for key ' . $cacheKey);
            foreach ($cacheOffers as &$oneCacheOffer) {
                $oneCacheOffer['locale'] = $storeLocale;
            }
            return $cacheOffers;
        }

        if ($credentials === false) {
            return $maturities;
        }

        if ((float) $price < 1) {
            return $maturities;
        }

        if (empty($credentials['shopCode'])) {
            $this->logger->warning(__('Shop code is not configured for Younited Credit with shop N°' . $storeId));
            return $maturities;
        }

        $client = $this->client;
        $body = (new GetOffers())->setShopCode($credentials['shopCode'])->setAmount($price);

        $configuredMaturities = $this->getConfigValue($price, $storeId);
        $this->logger->log('Retrieving configured maturities for shop ' . $storeId . ' and price ' . $price);
        $this->logger->log('Configured maturities: ' . print_r($configuredMaturities, true));
        $maturitiesArray = array_keys($configuredMaturities);
        if (empty($maturitiesArray) === true || is_array($maturitiesArray) === false) {
            $this->logger->log(__('No maturities configured for shop ' . $storeId));
            return $maturities;
        }
        $this->logger->log(__('Setting maturity list: ' . implode(',', $maturitiesArray)));
        $body->setMaturityList(implode(',', $maturitiesArray));

        $request = ($credentials['mode'] === 'dev')
            ? (new GetPaymentOptionsRequest())->enableSandbox()->setModel($body)
            : (new GetPaymentOptionsRequest())->setModel($body);

        try {
            $response = $client->setCredential(
                $credentials['clientId'],
                $credentials['clientSecret']
            )->sendRequest($request);

            if ($response->getStatusCode() !== 200) {
                $this->logger->warning(__(
                    'Cannot contact Younited Credit API. Status code: %1 - %2.',
                    $response->getStatusCode(),
                    $response->getReasonPhrase()
                ));
                return [];
            }
        } catch (\Exception $e) {
            $this->logger->debug('Exception: ' . $e->getMessage() . $e->getFile() . ':' . $e->getLine() . $e->getTraceAsString());
            return [];
        }

        /** @var \YounitedPaySDK\Model\OfferItem $offers */
        foreach ($response->getModel() as $offers) {
            if (!isset($maturityConfig[$offers->getMaturityInMonths()])) {
                continue;
            }

            $maturity = $maturityConfig[$offers->getMaturityInMonths()];
            $maturity['requestedAmount'] = $this->formatPrice($offers->getRequestedAmount());
            $maturity['annualPercentageRate'] = $this->formatPrice($offers->getAnnualPercentageRate(), 2);
            $maturity['annualDebitRate'] = $this->formatPrice($offers->getAnnualDebitRate(), 2);
            $maturity['monthlyInstallmentAmount'] = $this->formatPrice($offers->getMonthlyInstallmentAmount());
            $maturity['creditTotalAmount'] = $this->formatPrice($offers->getCreditTotalAmount());
            $maturity['interestsTotalAmount'] = $this->formatPrice($offers->getInterestsTotalAmount());
            $maturity['locale'] = $storeLocale;

            $maturities[$offers->getMaturityInMonths()] = $maturity;
        }

        if (empty($maturities) === false) {
            $this->logger->log('Offers in cache for key ' . $cacheKey);
            $this->cacheHandler->setCache($cacheKey, 'offers', $maturities);
        } else {
            $this->logger->log('No offers to put in cache for key ' . $cacheKey);
        }

        return $maturities;
    }

    public function getApiPaymentById($paymentId, $storeId)
    {
        $credentials = $this->getApiCredentials($storeId);

        if ($credentials === false) {
            return false;
        }

        $client = $this->client;

        $body = (new GetPayment())->setId($paymentId);

        $request = ($credentials['mode'] === 'dev')
            ? (new GetPaymentRequest())->enableSandbox()->setModel($body)
            : (new GetPaymentRequest())->setModel($body);

        try {
            $response = $client->setCredential(
                $credentials['clientId'],
                $credentials['clientSecret']
            )->sendRequest($request);

            if ($response->getStatusCode() !== 200) {
                $this->logger->warning(__(
                    'Cannot contact Younited Credit API. Status code: %1 - %2.',
                    $response->getStatusCode(),
                    $response->getReasonPhrase()
                ));
                return false;
            }
        } catch (\Exception $e) {
            $this->logger->critical('[younited pay] GetPayment error', ['exception' => $e]);
            return false;
        }

        // GET /payments/{id} returns the payment itself
        $payment = json_decode((string) $response->getBody(), true);
        if (!is_array($payment) || !isset($payment['id'])) {
            return false;
        }
        $payment['apiVersion'] = $request->getApiVersion();

        return $payment;
    }

    /**
     * Get config value
     *
     * @param string $path
     * @param bool|int|string $storeId
     * @param string $scope
     *
     * @return mixed
     */
    public function getConfig($path, $storeId = false, $scope = ScopeInterface::SCOPE_STORE)
    {
        if ($storeId === false) {
            $storeId = $this->getStore()->getId();
        }

        return $this->scopeConfig->getValue($path, $scope, $storeId);
    }

    public function formatPrice($price)
    {
        return str_replace('.00', '', number_format(round($price, 2), 2, '.', ''));
    }

    /**
     * Return default maturity
     *
     * @return int
     */
    public function getDefaultMaturity()
    {
        return 1;
    }
}
