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

namespace YounitedCredit\YounitedPay\Block\Adminhtml\Form\Field;

use Magento\Framework\View\Element\Context;
use YounitedCredit\YounitedPay\Helper\Maturity;
use YounitedCredit\YounitedPay\Helper\Config;
use YounitedCredit\YounitedPay\Helper\YounitedClient;
use YounitedCredit\YounitedPay\Model\Cache\YounitedCache;
use YounitedPaySDK\Model\NewAPI\Request\GetOffers;
use YounitedPaySDK\Request\NewAPI\GetOffersRequest;

class Maturities extends \Magento\Framework\View\Element\Html\Select
{
    /**
     * Offers change rarely, but must not stay stale for long once credentials or mode change
     */
    private const CACHE_LIFETIME = 10800;

    /**
     * Amount and maturity range used to list every maturity offered to the shop
     */
    private const OFFERS_AMOUNT = 1500;
    private const OFFERS_MATURITY_MIN = 1;
    private const OFFERS_MATURITY_MAX = 84;

    /**
     * @var Maturity
     */
    protected $maturityHelper;

    /**
     * @var string[]
     */
    private $_maturities;

    /**
     * @var YounitedClient
     */
    private $client;

    /**
     * Maturities constructor.
     *
     * @param Context $context
     * @param Maturity $maturityHelper
     * @param YounitedClient $client
     * @param array $data
     */
    public function __construct(
        Context $context,
        Maturity $maturityHelper,
        YounitedClient $client,
        array $data = []
    ) {
        parent::__construct($context, $data);
        $this->maturityHelper = $maturityHelper;
        $this->client = $client;

        $this->setData('cache_lifetime', self::CACHE_LIFETIME);
        // Cleaned with the module cache type, e.g. when the module configuration is saved
        $this->setData('cache_tags', [YounitedCache::CACHE_TAG]);
    }

    /**
     * Get cache key informative items
     *
     * Provide string array key to share specific info item with FPC placeholder
     *
     * @return string[]
     */
    public function getCacheKeyInfo()
    {
        $request = $this->getRequest();
        $key = parent::getCacheKeyInfo();
        $key[] = 'Maturities_Config';
        // The offer list depends on the configuration scope (credentials and API mode)
        $key[] = 'store_' . (int) $request->getParam('store');
        $key[] = 'website_' . (int) $request->getParam('website');
        $key[] = 'mode_' . (string) $this->getScopeMode();
        return $key;
    }

    /**
     * Retrieve allowed maturities
     *
     * @param int|null $maturity return name by customer group id
     *
     * @return array|string|null
     */
    protected function getMaturities(int|null $maturity = null)
    {
        if ($this->_maturities === null) {
            $this->_maturities = [];
            $i = 1;

            $credentials = false;
            try {
                if ($storeId = $this->getRequest()->getParam('store')) {
                    $credentials = $this->maturityHelper->getApiCredentials((int) $storeId);
                } elseif ($websiteId = $this->getRequest()->getParam('website')) {
                    $credentials = $this->maturityHelper->getApiCredentials((int) $websiteId, true);
                } else {
                    $credentials = $this->maturityHelper->getApiCredentials(0);
                }
            } catch (\Exception $e) {
                $credentials = false;
            }

            if ($credentials === false || empty($credentials['shopCode'])) {
                // The offers depend on the shop code: nothing to list until it is configured
                return [];
            }

            $client = $this->client;
            try {
                $body = (new GetOffers())
                    ->setShopCode($credentials['shopCode'])
                    ->setAmount(self::OFFERS_AMOUNT)
                    ->setMaturityRangeMin(self::OFFERS_MATURITY_MIN)
                    ->setMaturityRangeStep(1)
                    ->setMaturityRangeMax(self::OFFERS_MATURITY_MAX);

                $request = ($credentials['mode'] === 'dev')
                    ? (new GetOffersRequest())->enableSandbox()->setModel($body)
                    : (new GetOffersRequest())->setModel($body);

                $response = $client->setCredential(
                    $credentials['clientId'],
                    $credentials['clientSecret']
                )->sendRequest($request);

                if ($response->getStatusCode() == 200) {
                    foreach ($response->getModel() as $oneOffer) {
                        $val = (int) $oneOffer->getMaturityInMonths();
                        $this->_maturities[$val] = $val . 'x';
                    }
                    ksort($this->_maturities);
                }
            } catch (\Exception $e) {
                $this->_maturities = [];
            }
        }

        if ($maturity !== null) {
            return $this->_maturities[$maturity] ?? null;
        }
        return $this->_maturities;
    }

    /**
     * API mode (sandbox / production) of the configuration scope being edited
     *
     * @return string
     */
    private function getScopeMode()
    {
        $request = $this->getRequest();
        if ($storeId = (int) $request->getParam('store')) {
            return (string) $this->_scopeConfig->getValue(
                Config::XML_PATH_API_DEV_MODE,
                \Magento\Store\Model\ScopeInterface::SCOPE_STORE,
                $storeId
            );
        }
        if ($websiteId = (int) $request->getParam('website')) {
            return (string) $this->_scopeConfig->getValue(
                Config::XML_PATH_API_DEV_MODE,
                \Magento\Store\Model\ScopeInterface::SCOPE_WEBSITE,
                $websiteId
            );
        }

        return (string) $this->_scopeConfig->getValue(Config::XML_PATH_API_DEV_MODE);
    }

    /**
     * Set input name
     *
     * @param string $value
     *
     * @return $this
     */
    public function setInputName($value)
    {
        return $this->setName($value);
    }

    /**
     * Render block HTML
     *
     * @return string
     */
    public function _toHtml()
    {
        if (!$this->getOptions()) {
            foreach ($this->getMaturities() as $maturity => $maturityLabel) {
                $this->addOption($maturity, addslashes($maturityLabel)); // phpcs:ignore
            }
        }
        return parent::_toHtml();
    }
}
