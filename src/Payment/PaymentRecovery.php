<?php declare(strict_types=1);

namespace TlyPay\Payment;

use InvalidArgumentException;
use RuntimeException;
use Shopware\Core\Framework\Context;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Throwable;
use TlyPay\Connection\PublicApiClient;
use TlyPay\Connection\StoreBindingRepository;

/**
 * Replays creating Payment intents through the current Sales Channel connection: for a signed Event
 * of this installation with an unknown Payment, and on the native Event recovery schedule for
 * intents older than the packaged Payment recovery delay.
 */
final readonly class PaymentRecovery
{
    public function __construct(
        private PaymentIntentRepository $intents,
        private StoreBindingRepository $bindings,
        private PaymentCreationService $creation,
        private HttpClientInterface $http,
        private int $timeoutSecs,
        private int $maxResponseBytes,
        private int $batchSize,
        private int $recoveryDelaySecs
    ) {
        if ($timeoutSecs < 1 || $batchSize < 1 || $batchSize > 100
            || $recoveryDelaySecs < 30 || $recoveryDelaySecs > 86400) {
            throw new InvalidArgumentException('Invalid Shopware Payment recovery limits');
        }
    }

    /** @param array<string, mixed> $binding The verified Sales Channel binding of the Event. */
    public function recoverOrder(array $binding, string $salesChannelId, string $orderRef,
        string $paymentId): bool
    {
        if (($binding['last_err'] ?? '') === 'store_identity_mismatch') {
            throw new RuntimeException('Payment creation is waiting for its Store');
        }
        return $this->creation->recoverOrder($salesChannelId, $binding['store_id'], $orderRef,
            $paymentId, $this->api($binding));
    }

    /** Replays one bounded batch; an intent whose replay fails stays creating for a later run. */
    public function run(Context $context, int $nowSecs): void
    {
        $before = gmdate('Y-m-d H:i:s', $nowSecs - $this->recoveryDelaySecs);
        foreach ($this->intents->dueAt($before, $this->batchSize, $nowSecs) as $intent) {
            try {
                $binding = $this->bindings->get($intent['sales_channel_id'], $context);
                if ($binding === null || ($binding['last_err'] ?? '') === 'store_identity_mismatch') {
                    $this->intents->attempted($intent, 'no_connection');
                    continue;
                }
                $this->creation->recover($intent, $binding['store_id'], $this->api($binding));
            } catch (Throwable) {
                // The intent stays creating; the next run retries it.
            }
        }
    }

    /** @param array<string, mixed> $binding */
    private function api(array $binding): PublicApiClient
    {
        return new PublicApiClient($this->http, $binding['api_origin'], $binding['api_key'],
            $this->timeoutSecs, $this->maxResponseBytes);
    }
}
