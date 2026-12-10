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

use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Model\Order;
use YounitedCredit\YounitedPay\Model\Payment\Younited;

/**
 * Checks that an order may be driven through the Younited Pay flow.
 */
class OrderGuard
{
    /**
     * States in which an order is still waiting for the Younited contract to be granted.
     */
    public const AWAITING_PAYMENT_STATES = [
        Order::STATE_NEW,
        Order::STATE_PENDING_PAYMENT,
    ];

    /**
     * Whether the order was placed with the Younited Pay payment method
     *
     * @param OrderInterface|null $order
     *
     * @return bool
     */
    public function isYounitedOrder(?OrderInterface $order): bool
    {
        if ($order === null || !$order->getEntityId()) {
            return false;
        }
        $payment = $order->getPayment();

        return $payment !== null && $payment->getMethod() === Younited::CODE;
    }

    /**
     * Whether the order is still waiting for its Younited payment
     *
     * @param OrderInterface $order
     *
     * @return bool
     */
    public function isAwaitingPayment(OrderInterface $order): bool
    {
        return in_array($order->getState(), self::AWAITING_PAYMENT_STATES, true);
    }

    /**
     * Whether the order is a Younited order still waiting for its payment
     *
     * @param OrderInterface|null $order
     *
     * @return bool
     */
    public function canProcessPayment(?OrderInterface $order): bool
    {
        return $this->isYounitedOrder($order) && $this->isAwaitingPayment($order);
    }
}
