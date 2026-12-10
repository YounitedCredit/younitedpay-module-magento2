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

use Magento\Framework\App\Cache\TypeListInterface;
use YounitedCredit\YounitedPay\Model\Cache\YounitedCache;
use YounitedCredit\YounitedPay\Model\Logger\YounitedLogger;

class ObserverConfig
{
    /**
     * @var TypeListInterface
     */
    protected $cacheTypeList;

    /**
     * @var YounitedLogger
     */
    private $logger;

    /**
     * @param TypeListInterface $cacheTypeList
     * @param YounitedLogger $logger
     */
    public function __construct(
        TypeListInterface $cacheTypeList,
        YounitedLogger $logger
    ) {
        $this->cacheTypeList = $cacheTypeList;
        $this->logger = $logger;
    }

    /**
     * Clean the Younited Pay cache once the module configuration is saved
     *
     * Secret fields keep their stored value through the Encrypted backend model when
     * the obscured placeholder is submitted, so nothing has to be filtered here.
     *
     * @param \Magento\Config\Model\Config $subject
     * @param \Closure $proceed
     *
     * @return mixed
     */
    public function aroundSave(
        \Magento\Config\Model\Config $subject,
        \Closure $proceed
    ) {
        $section = $subject->getSection();

        if ($section !== 'younited_setup') {
            return $proceed();
        }

        $result = $proceed();

        // Only the module cache depends on this configuration (offers, tokens)
        $this->logger->log('Clearing Younited Pay cache after configuration save.');
        $this->cacheTypeList->cleanType(strtolower(YounitedCache::CACHE_TAG));

        return $result;
    }
}
