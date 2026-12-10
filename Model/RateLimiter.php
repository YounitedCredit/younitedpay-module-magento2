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

use Magento\Framework\App\CacheInterface;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;
use Magento\Framework\Lock\LockManagerInterface;

/**
 * Fixed-window request counter per client IP, stored in the Magento cache.
 *
 * The counter is updated under a per-client lock, so parallel requests cannot overwrite each
 * other's count. Edge / WAF rate limiting remains recommended.
 */
class RateLimiter
{
    /**
     * Window length in seconds
     */
    private const WINDOW = 60;

    /**
     * Seconds to wait for the counter lock
     */
    private const LOCK_TIMEOUT = 3;

    /**
     * @var CacheInterface
     */
    private $cache;

    /**
     * @var RemoteAddress
     */
    private $remoteAddress;

    /**
     * @var LockManagerInterface
     */
    private $lockManager;

    /**
     * @param CacheInterface $cache
     * @param RemoteAddress $remoteAddress
     * @param LockManagerInterface $lockManager
     */
    public function __construct(
        CacheInterface $cache,
        RemoteAddress $remoteAddress,
        LockManagerInterface $lockManager
    ) {
        $this->cache = $cache;
        $this->remoteAddress = $remoteAddress;
        $this->lockManager = $lockManager;
    }

    /**
     * Count a request for the current client and tell whether it is still within the limit
     *
     * @param string $bucket name of the protected action
     * @param int $limit maximum requests per client and per window
     *
     * @return bool
     */
    public function isAllowed(string $bucket, int $limit): bool
    {
        $ip = (string) $this->remoteAddress->getRemoteAddress();
        if ($ip === '') {
            return true;
        }

        $window = (int) floor(time() / self::WINDOW);
        $key = 'younitedpay_rl_' . $bucket . '_' . hash('sha256', $ip) . '_' . $window;

        // Too many parallel requests from the same client to even count them: refused
        if (!$this->lockManager->lock($key, self::LOCK_TIMEOUT)) {
            return false;
        }
        try {
            $count = (int) $this->cache->load($key) + 1;
            $this->cache->save((string) $count, $key, [], self::WINDOW * 2);
        } finally {
            $this->lockManager->unlock($key);
        }

        return $count <= $limit;
    }
}
