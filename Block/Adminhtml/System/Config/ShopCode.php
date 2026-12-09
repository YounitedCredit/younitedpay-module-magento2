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
use Magento\Store\Model\ScopeInterface;
use YounitedCredit\YounitedPay\Helper\Config;
use YounitedCredit\YounitedPay\Helper\YounitedClient;
use YounitedPaySDK\Request\NewAPI\ShopsRequest;

class ShopCode extends \Magento\Config\Block\System\Config\Form\Field
{
    /**
     * @var SecureHtmlRenderer
     */
    private $secureRenderer;

    /**
     * @var YounitedClient
     */
    private $client;

    /**
     * @var string
     */
    private $mode;

    /**
     * @param Context $context
     * @param array $data
     * @param YounitedClient $client
     * @param SecureHtmlRenderer|null $secureRenderer
     */
    public function __construct(
        Context $context,
        YounitedClient $client,
        array $data = [],
        ?SecureHtmlRenderer $secureRenderer = null
    ) {
        parent::__construct($context, $data);
        $this->mode = $this->getMode();
        $this->client = $client;
        $this->secureRenderer = $secureRenderer ?? ObjectManager::getInstance()->get(SecureHtmlRenderer::class);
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
        $nameNode = 'groups[general][fields][shop_code][value]';
        if (strpos($element->getHtmlId(), 'production') !== false) {
            $nameNode = 'groups[general][fields][shop_code_production][value]';
        }
        $html = '<select class="select admin__control-select" id="' . $element->getHtmlId() . '" name="' . $nameNode . '">%s</select>';
        $shopCodes = $this->getShopCodes($element->getHtmlId());
        if ($shopCodes) {
            $options = '';
            foreach ($shopCodes as $shopCode) {
                $selected = isset($shopCode['selected']) && $shopCode['selected'] ? ' selected' : '';
                $options .= '<option value="' . $shopCode['code'] . '"' . $selected . '>' . $shopCode['name'] . '</option>';
            }
            $html = sprintf($html, $options);
        } else {
            $html = sprintf($html, '');
        }
        return $this->decorateRowHtml($element, $html);
    }

    /**
     * Decorate row
     *
     * @param \Magento\Framework\Data\Form\Element\AbstractElement $element
     * @param string $html
     *
     * @return string
     */
    private function decorateRowHtml(\Magento\Framework\Data\Form\Element\AbstractElement $element, $html)
    {
        $classLine = "younitedcredit_dev";
        $modeInput = 'dev';
        $label = "Shop Code";
        if (strpos($element->getHtmlId(), 'production') !== false) {
            $classLine = "younitedcredit_prod";
            $modeInput = 'prod';
            $label .= ' (' . __('Production') . ')';
        } else {
            $label .= ' (' . __('Development') . ')';
        }
        if ($this->mode !== $modeInput) {
            $classLine .= ' hidden';
        }
        return sprintf(
            '<tr class="younitedcredit_login %s" id="row_%s"><td class="label">%s</td><td class="value">%s</td></tr>',
            $classLine,
            $element->getHtmlId(),
            $label,
            $html
        );
    }

    /**
     * Check API connection
     *
     * @return bool
     */
    private function getShopCodes($htmlId)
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

        $production = '';
        $apiMode = '';
        if (strpos($htmlId, 'production') !== false) {
            $production = '_production';
        }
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

        $currentShopCode = $this->getConfig(
            Config::XML_PATH_API_SHOP_CODE . $production,
            $storeId,
            $scope
        );

        if(empty($currentShopCode)) {
            $currentShopCode = 'none';
        }

        $shopCodes = [
            [
                'name' => __('None'),
                'code' => 'none',
                'selected' => $currentShopCode === 'none',
            ]
        ];
        // Move the current shop code to the top of the list if it exists
        if (!$clientId || !$clientSecret) {
            return $shopCodes;
        }

        $client = $this->client;

        if ($production !== '') {
            $request = new ShopsRequest();
        } else {
            $request = (new ShopsRequest())->enableSandbox();
        }

        try {
            $response = $client->setCredential($clientId, $clientSecret)->sendRequest($request);
            if ($response->getStatusCode() === 200) {
                $shopCodesResponse = $response->getModel();
                foreach ($shopCodesResponse as $oneShopCode) {
                    $shopCodes[] = [
                        'name' => $oneShopCode['name'],
                        'code' => $oneShopCode['code'],
                        'selected' => $currentShopCode === $oneShopCode['code'],
                    ];
                }
            }

            return $shopCodes;
        } catch (\Exception $e) {
            return [];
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

    /**
     * Return curent mode selected in order to hide prod / dev login of non selected mode
     *
     * @return string
     */
    private function getMode()
    {
        if ($this->getRequest()->getParam('store')) {
            return $this->_scopeConfig->getValue(
                Config::XML_PATH_API_DEV_MODE,
                ScopeInterface::SCOPE_STORE,
                $this->getRequest()->getParam('store')
            );
        } elseif ($this->getRequest()->getParam('website')) {
            return $this->_scopeConfig->getValue(
                Config::XML_PATH_API_DEV_MODE,
                ScopeInterface::SCOPE_WEBSITE,
                $this->getRequest()->getParam('website')
            );
        } else {
            return $this->_scopeConfig->getValue(Config::XML_PATH_API_DEV_MODE);
        }
    }
}
