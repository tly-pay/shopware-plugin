<?php declare(strict_types=1);

namespace TlyPay\Payment;

use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;
use TlyPay\Connection\ApiError;
use TlyPay\Connection\ClientRef;
use TlyPay\Connection\PublicApiClient;

/**
 * Creates the Payment of a frozen OrderTransaction from its durable intent and recovers creating
 * intents by replaying the same Idempotency-Key and request. A lost or temporary outcome (network,
 * invalid response, 401, 403, 408, 425, 429, 5xx) leaves the intent creating; any other 4xx,
 * including an idempotency conflict, fails it and only a buyer retry sends it again. Recovery never
 * replays an intent into another TLY Store.
 */
final readonly class PaymentCreationService
{
    public function __construct(private PaymentIntentRepository $intents, private ClientRef $clientRef,
        private LoggerInterface $logger)
    {
    }

    public function createOrRecover(PaymentIntent $intent, PublicApiClient $api): string
    {
        $saved = $this->intents->reserve($intent, $this->clientRef->ensure());
        if ($this->intents->retryAfter($saved['id']) > time()) {
            throw new RuntimeException('Payment is waiting for Retry-After');
        }
        if ($saved['creation_state'] === 'failed') {
            $saved = $this->intents->reopen($saved);
        }
        $paymentId = $saved['payment_id'] ?? $this->send($saved, $api);
        $payment = $api->getPayment($paymentId);
        $source = $payment['source_amount'];
        if ($payment['order_ref'] !== $saved['order_ref']
            || $source['kind'] !== 'fiat'
            || $source['currency'] !== $intent->store->sourceCurrency
            || $source['amount_raw'] !== $intent->amountRaw
            || $source['decimals'] !== $intent->store->sourceDecimals) {
            throw new RuntimeException('Payment differs from frozen OrderTransaction');
        }
        return $paymentId;
    }

    /**
     * Replays one creating intent through a connection of TLY Store `$storeId`. An intent of another
     * Store is failed with `store_changed` and never sent. Returns the bound Payment ID, or null when
     * the intent is not creating or was rejected; throws while the outcome is unknown.
     *
     * @param array<string, mixed> $intent
     */
    public function recover(array $intent, string $storeId, PublicApiClient $api): ?string
    {
        if ($intent['creation_state'] !== 'creating') {
            return null;
        }
        if ($intent['tly_store_id'] !== $storeId) {
            $this->intents->fail($intent, 'store_changed');
            $this->logger->warning('TLY Pay will not recover a Payment of another TLY Pay store', [
                'orderTransactionId' => $intent['order_transaction_id'],
            ]);
            return null;
        }
        try {
            return $this->send($intent, $api);
        } catch (RuntimeException $e) {
            if (self::rejected($e)) {
                return null;
            }
            $this->intents->attempted($intent, match ($e->getCode()) {
                401 => 'unauthorized',
                403 => 'forbidden',
                0 => 'unknown',
                default => 'unavailable',
            });
            throw $e;
        }
    }

    /**
     * Recovers the creating intents of a signed Event of this installation whose Payment is unknown
     * here, newest first. True once one is bound to the Event's Payment; false when none is; throws
     * when a replay outcome is still unknown, so the Event is retried.
     */
    public function recoverOrder(string $salesChannelId, string $storeId, string $orderRef,
        string $paymentId, PublicApiClient $api): bool
    {
        $unknown = null;
        $deadline = microtime(true) + 5;
        $api = $api->until($deadline);
        foreach ($this->intents->replays($salesChannelId, $storeId, $orderRef) as $intent) {
            if (microtime(true) >= $deadline) {
                throw new RuntimeException('Payment creation outcome is still unknown');
            }
            if ($this->intents->retryAfter($intent['id']) > time()) {
                $unknown = new RuntimeException('Payment creation is waiting for Retry-After');
                continue;
            }
            try {
                if ($this->recover($intent, $storeId, $api) === $paymentId) {
                    return true;
                }
            } catch (Throwable $e) {
                $unknown = $e;
                if (in_array($e->getCode(), [401, 403, 429], true)) {
                    break;
                }
            }
        }
        if ($unknown !== null) {
            throw new RuntimeException('Payment creation outcome is still unknown', 0, $unknown);
        }
        return false;
    }

    /** @param array<string, mixed> $intent */
    private function send(array $intent, PublicApiClient $api): string
    {
        try {
            $paymentId = $api->createPayment($intent['order_ref'], $intent['source_currency'],
                $intent['source_amount'], PaymentIntent::sentOrigin($intent), $intent['client_ref'],
                $intent['idempotency_key'], $intent['return_url']);
        } catch (RuntimeException $e) {
            if ($e instanceof ApiError && $e->retryAfterSecs !== null) {
                $this->intents->defer($intent['id'], $e->retryAfterSecs);
            }
            if (self::rejected($e)) {
                $this->intents->fail($intent, 'rejected');
                $this->logger->error('TLY Pay rejected the saved Payment request; it is not sent again', [
                    'orderTransactionId' => $intent['order_transaction_id'], 'status' => $e->getCode(),
                ]);
            }
            throw $e;
        }
        try {
            $this->intents->bindPaymentId($intent['order_transaction_id'],
                $intent['order_transaction_version_id'], $intent['idempotency_key'], $paymentId);
        } catch (RuntimeException $e) {
            $this->logger->error('TLY Pay could not bind a created Payment; the saved association is kept', [
                'orderTransactionId' => $intent['order_transaction_id'], 'paymentId' => $paymentId,
            ]);
            throw $e;
        }
        return $paymentId;
    }

    /**
     * Whether an intent row was created for the embedded checkout: its body carries `checkout_origin`
     * and `return_url`. A Hosted body carries one of them.
     *
     * @param array<string, mixed> $intent
     */
    public static function embedded(array $intent): bool
    {
        return is_string($intent['return_url'] ?? null) && PaymentIntent::sentOrigin($intent) !== null;
    }

    /** A definitive rejection: any 4xx other than 401, 403, 408, 425 and 429. */
    private static function rejected(RuntimeException $e): bool
    {
        $status = $e->getCode();
        return $status >= 400 && $status < 500 && !in_array($status, [401, 403, 408, 425, 429], true);
    }
}
