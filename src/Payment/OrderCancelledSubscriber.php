<?php declare(strict_types=1);

namespace TlyPay\Payment;

use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Order\Event\OrderStateMachineStateChangeEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Throwable;

/**
 * A cancelled order must not stay payable. When Shopware moves an order to `cancelled` (Administration,
 * customer account or flow), an order with a TLY Pay Payment that may still be open is queued for
 * `OrderCancelledHandler`, outside the state transition and its database transaction. A failure is
 * logged and never blocks the cancellation.
 */
final readonly class OrderCancelledSubscriber implements EventSubscriberInterface
{
    public const EVENT = 'state_enter.order.state.cancelled';

    public function __construct(
        private PaymentIntentRepository $intents,
        private MessageBusInterface $bus,
        private LoggerInterface $logger
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [self::EVENT => 'onCancelled'];
    }

    public function onCancelled(OrderStateMachineStateChangeEvent $event): void
    {
        $orderId = $event->getOrderId();
        try {
            if ($this->intents->openForOrder($orderId) !== []) {
                $this->bus->dispatch(new OrderCancelledMessage($orderId));
            }
        } catch (Throwable $e) {
            $this->logger->error('TLY Pay Payment of a cancelled order could not be queued for cancellation', [
                'order_id' => $orderId, 'error' => $e::class,
            ]);
        }
    }
}
