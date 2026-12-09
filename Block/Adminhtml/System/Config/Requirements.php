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

namespace YounitedCredit\YounitedPay\Block\Adminhtml\System\Config;

use Magento\Framework\App\ObjectManager;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\View\Helper\SecureHtmlRenderer;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Store\Model\ScopeInterface;
use YounitedCredit\YounitedPay\Helper\Config;
Use YounitedCredit\YounitedPay\Helper\YounitedClient;
use YounitedPaySDK\Model\NewAPI\Request\GetOffers;
use YounitedPaySDK\Request\NewAPI\GetOffersRequest;

class Requirements extends \Magento\Config\Block\System\Config\Form\Field
{
    /**
     * @var SecureHtmlRenderer
     */
    private $secureRenderer;

    /**
     * @var EncryptorInterface
     */
    private $encryptor;

    /**
     * @var YounitedClient
     */
    private $client;

    /**
     * @param Context $context
     * @param array $data
     * @param YounitedClient $client
     * @param SecureHtmlRenderer|null $secureRenderer
     */
    public function __construct(
        Context $context,
        YounitedClient $client,
        EncryptorInterface $encryptor,
        array $data = [],
        ?SecureHtmlRenderer $secureRenderer = null
    ) {
        parent::__construct($context, $data);
        $this->client = $client;
        $this->secureRenderer = $secureRenderer ?? ObjectManager::getInstance()->get(SecureHtmlRenderer::class);
        $this->encryptor = $encryptor;
    }

    /**
     * Render method
     *
     * @param \Magento\Framework\Data\Form\Element\AbstractElement $element
     *
     * @return string
     */
    public function render(\Magento\Framework\Data\Form\Element\AbstractElement $element)
    {
        $html = '<div class="config-additional-comment-title">' . $element->getLabel() . '</div>';
        $html .= '<div class="config-additional-comment-content">' . $element->getComment() . '</div>';
        return $this->decorateRowHtml($element, $html);
    }

    /**
     * Highest TLS version cURL can negotiate, read locally (no outbound call)
     *
     * @param array $curlInfo result of curl_version()
     *
     * @return float
     */
    private function getLocalTlsVersion(array $curlInfo)
    {
        $hasSsl = isset($curlInfo['features']) && defined('CURL_VERSION_SSL')
            && ($curlInfo['features'] & CURL_VERSION_SSL);
        if (!$hasSsl || empty($curlInfo['ssl_version'])) {
            return 0.0;
        }
        if (defined('CURL_SSLVERSION_TLSv1_3')) {
            return 1.3;
        }

        return defined('CURL_SSLVERSION_TLSv1_2') ? 1.2 : 0.0;
    }

    /**
     * Decorate HTML row
     *
     * @param \Magento\Framework\Data\Form\Element\AbstractElement $element
     * @param string $html
     *
     * @return string
     */
    private function decorateRowHtml(\Magento\Framework\Data\Form\Element\AbstractElement $element, $html)
    {
        $format = '<div id="row_%s" class="col3-config-blocks last"><div class="config-younited-comment">%s</div>';

        $isValid = 'invalid';
        $curl_version = 'Not installed';
        $ssl_version = '';
        $tls_version = 0;
        if (function_exists('curl_version')) {
            $isValid = 'valid';
            $curl_info = curl_version();
            $curl_version = 'version v' . $curl_info['version'];
            $ssl_version = $curl_info['ssl_version'];
            $tls_version = $this->getLocalTlsVersion($curl_info);
        }

        $format .= '<div class="config-younited-server"><span class="' . $isValid . '"></span> CURL - '
            . $curl_version . ' ' . $ssl_version . '</div>';

        /**
         * @see https://stackoverflow.com/questions/27904854/verify-if-curl-is-using-tls
         */
        $isValid = 'invalid';
        $isEnabled = 'Not enabled';
        $https = $this->_request->getServer('HTTPS');
        if ($https && $https != 'off' && $tls_version >= 1.2) {
            $isValid = 'valid';
            $isEnabled = 'Enabled';
        }
        $format .= '<div class="config-younited-server"><span class="' . $isValid . '"></span> SSL & TLS1.2 - '
            . $isEnabled . ' on all the shop</div>';

        try {
            $isValid = $this->isApiConnected() ? 'valid' : 'invalid';
            $format .= '<div class="config-younited-server"><span class="' . $isValid
                . '"></span> Connected to Younited API</div>';
        } catch (\Exception $e) {
            // Exception details are not printed in the page
            $format .= '<div class="config-younited-server">Please Check SDK installation.</div>';
        }

        $isValid = $this->isWebhookConnected() ? 'valid' : 'invalid';
        $format .= '<div class="config-younited-server"><span class="' . $isValid . '"></span> WebHook contacted</div>';

        if ($this->getRequest()->getParam('store')) {
            $mode = $this->_scopeConfig->getValue(
                Config::XML_PATH_API_DEV_MODE,
                ScopeInterface::SCOPE_STORE,
                $this->getRequest()->getParam('store')
            );
        } else {
            if ($this->getRequest()->getParam('website')) {
                $mode = $this->_scopeConfig->getValue(
                    Config::XML_PATH_API_DEV_MODE,
                    ScopeInterface::SCOPE_WEBSITE,
                    $this->getRequest()->getParam('website')
                );
            } else {
                $mode = $this->_scopeConfig->getValue("younited_setup/general/mode");
            }
        }
        $isValid = $mode == 'prod' ? 'valid' : 'invalid';
        $format .= '<div class="config-younited-server"><span class="' . $isValid
            . '"></span> Production enviroment</div>';

        $format .= '</div>';

        return sprintf(
            $format,
            $element->getHtmlId(),
            $html
        );
    }

    /**
     * Check API connection
     */
    private function isWebhookConnected()
    {
        $storeId = $this->getRequest()->getParam('store');
        $websiteId = $this->getRequest()->getParam('website');
        if (!$storeId && !$websiteId) {
            return false;
        }

        $scope = ScopeInterface::SCOPE_STORE;
        if ($websiteId !== false && !$storeId) {
            $storeId = $websiteId;
            $scope = ScopeInterface::SCOPE_WEBSITE;
        }

        $apiMode = $this->getConfig(Config::XML_PATH_API_DEV_MODE, $storeId, $scope);
        $production = $apiMode != 'dev' ? '_production' : '';
        $webHookValue = $this->getConfig(
            Config::XML_PATH_API_SECRET_WEBHOOK . $production,
            $storeId,
            $scope
        );

        return $this->encryptor->decrypt($webHookValue);
    }

    /**
     * Check API connection
     *
     * @return bool
     */
    private function isApiConnected()
    {
        $storeId = $this->getRequest()->getParam('store');
        $websiteId = $this->getRequest()->getParam('website');
        if (!$storeId && !$websiteId) {
            return false;
        }

        $scope = ScopeInterface::SCOPE_STORE;
        if ($websiteId !== false && !$storeId) {
            $storeId = $websiteId;
            $scope = ScopeInterface::SCOPE_WEBSITE;
        }

        $apiMode = $this->getConfig(Config::XML_PATH_API_DEV_MODE, $storeId, $scope);
        $production = $apiMode != 'dev' ? '_production' : '';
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

        $shopCode = $this->getConfig(
            Config::XML_PATH_API_SHOP_CODE . $production,
            $storeId,
            $scope
        );

        if (!$clientId || !$clientSecret || !$shopCode) {
            return false;
        }

        $client = $this->client;

        try {
            // Same offers call as the maturities list of the configuration
            $body = (new GetOffers())
                ->setShopCode($shopCode)
                ->setAmount(1500)
                ->setMaturityRangeMin(1)
                ->setMaturityRangeStep(1)
                ->setMaturityRangeMax(84);

            $request = ($apiMode !== 'dev')
                ? (new GetOffersRequest())->setModel($body)
                : (new GetOffersRequest())->enableSandbox()->setModel($body);

            $response = $client->setCredential($clientId, $clientSecret)->sendRequest($request);
            return ($response->getStatusCode() === 200);
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Get config value
     *
     * @param string $path
     * @param bool|int|string $storeId
     * @param ScopeInterface $scope
     *
     * @return mixed
     */
    public function getConfig($path, $storeId = false, $scope = ScopeInterface::SCOPE_STORE)
    {
        if ($storeId === false) {
            $storeId = $this->getStore()->getId();
        }

        return $this->_scopeConfig->getValue($path, $scope, $storeId);
    }
}
