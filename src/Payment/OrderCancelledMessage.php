<?php declare(strict_types=1);

namespace TlyPay\Payment;

use Shopware\Core\Framework\MessageQueue\AsyncMessageInterface;

/** Carries the ID of an order Shopware cancelled to the async transport. */
final readonly class OrderCancelledMessage implements AsyncMessageInterface
{
    public function __construct(public string $orderId)
    {
    }
}
