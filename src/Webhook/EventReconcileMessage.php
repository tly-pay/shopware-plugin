<?php declare(strict_types=1);

namespace TlyPay\Webhook;

use Shopware\Core\Framework\MessageQueue\AsyncMessageInterface;

/** Carries only a durable inbox row ID to Shopware's async transport. */
final readonly class EventReconcileMessage implements AsyncMessageInterface
{
    public function __construct(public string $eventId)
    {
    }
}
