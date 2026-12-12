<?php declare(strict_types=1);

namespace TlyPay\Webhook;

use RuntimeException;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use TlyPay\Connection\ApiError;
use TlyPay\Connection\PublicApiClient;
use TlyPay\Connection\SalesChannelScope;
use TlyPay\Connection\StoreBindingRepository;
use TlyPay\Connection\StoreView;

/**
 * Rechecks one inbox Payment against its exact Sales Channel and Public API authority. The Payment is
 * compared with its frozen intent (TLY Store, order number, currency, amount and precision) and read
 * with the connection of that same Store, never with the Store's or Sales Channel's current currency:
 * a Store may change its pricing currency, and its earlier Payments keep the one they were created in.
 */
final readonly class PaymentAuthorityService
{
    public function __construct(
        private StoreBindingRepository $bindings,
        private SalesChannelScope $scope,
        private HttpClientInterface $http,
        private int $timeoutSecs,
        private int $maxResponseBytes
    ) {
    }

    /** @param array<string, mixed> $intent @return array<string, mixed> */
    public function read(array $intent, string $signedStatus, int $signedVersion,
        Context $context): array
    {
        if ($signedVersion < 1 || !in_array($signedStatus, [
            'open', 'partially_paid', 'paid', 'overpaid', 'expired', 'cancelled', 'review_required',
        ], true)) {
            throw new RuntimeException('Invalid signed Payment authority request');
        }
        $payment = $this->readCurrent($intent, $context);
        if ($payment['status_version'] < $signedVersion
            || ($payment['status_version'] === $signedVersion
                && $payment['status'] !== $signedStatus
                && !($signedStatus === 'open' && $payment['status'] === 'expired'))) {
            throw new RuntimeException('Public API Payment differs from the signed OrderTransaction');
        }
        return $payment;
    }

    /** @param array<string, mixed> $intent @return array<string, mixed> */
    public function readCurrent(array $intent, Context $context): array
    {
        $channelId = $intent['sales_channel_id'] ?? null;
        $domainId = $intent['profile_ref'] ?? null;
        $txId = $intent['order_transaction_id'] ?? null;
        $paymentId = $intent['payment_id'] ?? null;
        if (!is_string($channelId) || !Uuid::isValid($channelId)
            || !is_string($domainId) || !Uuid::isValid($domainId)
            || !is_string($txId) || !Uuid::isValid($txId)
            || !is_string($paymentId) || preg_match('/\Ac[a-z0-9]{20}o\z/D', $paymentId) !== 1
            || !is_string($intent['order_ref'] ?? null)
            || !is_string($intent['tly_store_id'] ?? null)
            || !is_string($intent['source_currency'] ?? null)
            || !is_string($intent['source_amount'] ?? null)
            || !is_int($intent['source_decimals'] ?? null)
            || !is_string($intent['checkout_origin'] ?? null)) {
            throw new RuntimeException('Invalid Shopware Payment authority request');
        }
        $binding = $this->bindings->get($channelId, $context);
        if ($binding === null || $binding['domain_id'] !== $domainId || $binding['endpoint_id'] === '') {
            throw new ApiError('store_unavailable', true, 0, null, 'Sales Channel Webhook binding is unavailable');
        }
        if ($binding['store_id'] !== $intent['tly_store_id'] || ($binding['last_err'] ?? '') === 'store_identity_mismatch') {
            throw new ApiError('store_unavailable', true, 0, null, 'Sales Channel differs from the frozen Payment');
        }
        $selected = $this->scope->resolve($channelId, $domainId, $context);
        $store = StoreView::bound($binding, $selected['url']);
        $callback = rtrim($selected['url'], '/') . '/tly-pay/webhook/'
            . $channelId . '/' . $binding['webhook_selector'];
        if ($binding['endpoint_url'] !== $callback
            || $store->checkoutOrigin($selected['url']) !== $intent['checkout_origin']) {
            throw new RuntimeException('Sales Channel differs from the frozen Payment');
        }
        // The API Key reads only Payments of its own Store, the one the intent was created with.
        $api = new PublicApiClient($this->http, $binding['api_origin'], $binding['api_key'],
            $this->timeoutSecs, $this->maxResponseBytes);
        $payment = $api->getPayment($paymentId);
        $source = $payment['source_amount'];
        if ($payment['order_ref'] !== $intent['order_ref'] || $source['kind'] !== 'fiat'
            || $source['currency'] !== $intent['source_currency']
            || $source['amount_raw'] !== $intent['source_amount']
            || $source['decimals'] !== $intent['source_decimals']) {
            throw new RuntimeException('Public API Payment differs from the frozen OrderTransaction');
        }
        return $payment;
    }
}
