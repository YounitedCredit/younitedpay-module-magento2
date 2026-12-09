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

use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Sales\Api\Data\OrderInterface;

/**
 * Per-order token added to the customer return URLs (success / failed / canceled).
 *
 * The return controllers only act on the order when the token of the URL matches the order
 * of the checkout session, so a link opened from another site cannot drive the order.
 */
class ReturnToken
{
    /**
     * URL parameter name
     */
    public const PARAM = 'token';

    /**
     * @var EncryptorInterface
     */
    private $encryptor;

    /**
     * @param EncryptorInterface $encryptor
     */
    public function __construct(EncryptorInterface $encryptor)
    {
        $this->encryptor = $encryptor;
    }

    /**
     * Token for the order (HMAC keyed with the Magento crypt key)
     *
     * @param OrderInterface $order
     *
     * @return string
     */
    public function generate(OrderInterface $order): string
    {
        return $this->encryptor->hash(
            implode('|', ['younitedpay-return', (int) $order->getEntityId(), (string) $order->getIncrementId()])
        );
    }

    /**
     * Whether the token matches the order (constant-time compare)
     *
     * @param OrderInterface $order
     * @param mixed $token
     *
     * @return bool
     */
    public function isValid(OrderInterface $order, $token): bool
    {
        if (!is_string($token) || $token === '') {
            return false;
        }

        return hash_equals($this->generate($order), $token);
    }
}
