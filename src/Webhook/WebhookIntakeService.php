<?php declare(strict_types=1);

namespace TlyPay\Webhook;

use DomainException;
use InvalidArgumentException;
use RuntimeException;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Uuid\Uuid;
use TlyPay\Connection\SalesChannelScope;
use TlyPay\Connection\StoreBindingRepository;
use TlyPay\Connection\StoreView;
use TlyPay\Payment\PaymentRecovery;

/**
 * Verifies one exact Sales Channel callback before its durable Event write. After the route,
 * signature and timestamp checks, a connection check (`endpoint.ping`) naming this Sales Channel's
 * Endpoint is answered without touching the Event Inbox, and a signed event type this version does
 * not know is acknowledged and ignored, so a newer sender never counts against this shop.
 */
final readonly class WebhookIntakeService
{
    public function __construct(
        private StoreBindingRepository $bindings,
        private SalesChannelScope $scope,
        private EventInbox $inbox,
        private PaymentRecovery $recovery,
        private ConnectionCheck $check,
        private int $timestampToleranceSecs
    ) {
        if ($timestampToleranceSecs < 1 || $timestampToleranceSecs > 3600) {
            throw new InvalidArgumentException('Invalid Webhook timestamp tolerance');
        }
    }

    public function ready(string $salesChannelId, string $selector,
        string $requestUrl, Context $context): void
    {
        $this->route($salesChannelId, $selector, $requestUrl, $context);
    }

    /**
     * @return array<string, mixed>|ConnectionCheckAnswer|null the stored Event, the answer to a
     *   connection check, or null when the verified Event belongs to no local Payment or has a type
     *   this version ignores
     */
    public function receive(string $salesChannelId, string $selector, string $requestUrl, string $raw,
        string $eventId, string $timestamp, string $signature, Context $context,
        int $nowSecs): array|ConnectionCheckAnswer|null
    {
        [$binding, $store] = $this->route($salesChannelId, $selector, $requestUrl, $context);
        if ($binding['endpoint_id'] === '') {
            throw new RuntimeException('Webhook Endpoint is unavailable');
        }
        $secrets = [$binding['webhook_secret']];
        if ($binding['pending_webhook_secret'] !== '') {
            $secrets[] = $binding['pending_webhook_secret'];
        }
        $secret = SignedEvent::authenticate($raw, $eventId, $timestamp, $signature,
            $secrets, $nowSecs, $this->timestampToleranceSecs);
        $type = SignedEvent::type($raw);
        if ($type === SignedEvent::ENDPOINT_PING) {
            if (!hash_equals($binding['endpoint_id'], SignedEvent::ping($raw, $eventId))) {
                throw new DomainException('Connection check names another Webhook Endpoint');
            }
            return $this->check->answer($eventId, $timestamp, $secret);
        }
        if ($type !== null && $type !== SignedEvent::PAYMENT_UPDATED) {
            return null;
        }
        $event = SignedEvent::parse($raw, $eventId);
        return $this->inbox->receive($salesChannelId, $store, $event, $raw,
            fn (string $orderRef, string $paymentId): bool => $this->recovery->recoverOrder(
                $binding, $salesChannelId, $orderRef, $paymentId));
    }

    /** @return array{0: array<string, mixed>, 1: StoreView} */
    private function route(string $salesChannelId, string $selector,
        string $requestUrl, Context $context): array
    {
        if (!Uuid::isValid($salesChannelId) || preg_match('/\A[0-9a-f]{32}\z/D', $selector) !== 1) {
            throw new InvalidArgumentException('Invalid Webhook Sales Channel route');
        }
        $binding = $this->bindings->get($salesChannelId, $context);
        if ($binding === null || !hash_equals($binding['webhook_selector'], $selector)) {
            throw new InvalidArgumentException('Webhook Sales Channel binding is unavailable');
        }
        $selected = $this->scope->resolve($salesChannelId, $binding['domain_id'], $context);
        // Not the Sales Channel currency: Payments created before a currency change keep theirs.
        $store = StoreView::bound($binding, $selected['url']);
        $expected = $binding['endpoint_id'] !== '' ? $binding['endpoint_url']
            : rtrim($selected['url'], '/') . '/tly-pay/webhook/' . $salesChannelId . '/' . $selector;
        if ($requestUrl !== $expected) {
            throw new InvalidArgumentException('Webhook route differs from selected Sales Channel domain');
        }
        return [$binding, $store];
    }
}
