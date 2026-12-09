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

namespace YounitedCredit\YounitedPay\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;
use Magento\Store\Model\ScopeInterface;
use YounitedCredit\YounitedPay\Helper\Config;

/**
 * Optional IP whitelist restricting Younited Pay to some visitors (e.g. while testing in production).
 *
 * The client IP is resolved by Magento's RemoteAddress, which only trusts forwarded headers that
 * are configured as such (trusted proxies), so the whitelist cannot be bypassed with a forged header.
 */
class IpWhitelist
{
    /**
     * @var ScopeConfigInterface
     */
    private $scopeConfig;

    /**
     * @var RemoteAddress
     */
    private $remoteAddress;

    /**
     * @param ScopeConfigInterface $scopeConfig
     * @param RemoteAddress $remoteAddress
     */
    public function __construct(
        ScopeConfigInterface $scopeConfig,
        RemoteAddress $remoteAddress
    ) {
        $this->scopeConfig = $scopeConfig;
        $this->remoteAddress = $remoteAddress;
    }

    /**
     * Whether the current visitor may see and use Younited Pay
     *
     * @param int|string|null $store
     *
     * @return bool
     */
    public function isAllowed($store = null): bool
    {
        if (!$this->scopeConfig->isSetFlag(Config::XML_PATH_IS_IP_WHITELIST, ScopeInterface::SCOPE_STORE, $store)) {
            return true;
        }

        $allowedIps = array_filter(array_map(
            'trim',
            explode(',', (string) $this->scopeConfig->getValue(
                Config::XML_PATH_IP_WHITELIST,
                ScopeInterface::SCOPE_STORE,
                $store
            ))
        ));
        $ip = (string) $this->remoteAddress->getRemoteAddress();

        return $ip !== '' && in_array($ip, $allowedIps, true);
    }
}
