<?php declare(strict_types=1);

namespace TlyPay\Payment;

use Closure;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Shopware\Core\Checkout\Order\OrderStates;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Throwable;
use TlyPay\Admin\OrdersView;
use TlyPay\Connection\ApiError;
use TlyPay\Connection\PublicApiClient;
use TlyPay\Connection\StoreBindingRepository;

/**
 * After Shopware cancels an order: cancels each of its TLY Pay Payments that is still open
 * (`POST /v1/payments/{id}/cancel`). The handler reconciles closed or funded Payments and checks
 * for concurrent changes after a 409. Scheduled checks retry missed cancellations through the
 * original Store and use the same synchronizer for late funds.
 */
final readonly class OrderCancelledHandler
{
    /** @param Closure(): StoreBindingRepository $bindings Resolved per message, like the other handlers' services. */
    public function __construct(
        private PaymentIntentRepository $intents,
        private Closure $bindings,
        private OrdersView $orders,
        private HttpClientInterface $http,
        private LoggerInterface $logger,
        private ?int $timeoutSecs,
        private ?int $maxResponseBytes
    ) {
    }

    public function __invoke(OrderCancelledMessage $message): void
    {
        $this->cancelForOrder($message->orderId, Context::createCLIContext());
    }

    /** A lost cancellation message or delayed creation is recovered by the same bounded Payment scan. */
    public function poll(Context $context, int $now, int $limit): void
    {
        foreach ($this->intents->pollDue($now, $limit) as $txId => $orderState) {
            try {
                if ($orderState === OrderStates::STATE_CANCELLED) {
                    $intent = $this->intents->getByTransaction($txId, Defaults::LIVE_VERSION);
                    if ($intent !== null && in_array($intent['status'], [null, 'open'], true)) {
                        $this->cancel($intent, $intent['order_id'], $context);
                        continue;
                    }
                }
                $this->orders->reconcile($txId, $context);
            } catch (Throwable $err) {
                $this->logger->warning('TLY Pay scheduled Payment check failed', [
                    'order_transaction_id' => $txId, 'error' => $err::class,
                ]);
            }
        }
    }

    /** @return array<string, string> The resulting status (or `conflict`, `skipped`, `failed`) per Payment ID. */
    public function cancelForOrder(string $orderId, Context $context): array
    {
        $results = [];
        try {
            $intents = $this->intents->openForOrder($orderId);
        } catch (Throwable $e) {
            $this->logger->error('TLY Pay Payments of a cancelled order could not be read', [
                'order_id' => $orderId, 'error' => $e::class,
            ]);
            return $results;
        }
        foreach ($intents as $intent) {
            try {
                $results[$intent['payment_id']] = $this->cancel($intent, $orderId, $context);
            } catch (Throwable $e) {
                $results[$intent['payment_id']] = 'failed';
                $this->logger->error('TLY Pay Payment of a cancelled order could not be cancelled', [
                    'order_id' => $orderId, 'payment_id' => $intent['payment_id'], 'error' => $e::class,
                ]);
            }
        }
        return $results;
    }

    /** @param array<string, mixed> $intent */
    private function cancel(array $intent, string $orderId, Context $context): string
    {
        $bindings = ($this->bindings)();
        if (!$bindings instanceof StoreBindingRepository) {
            throw new RuntimeException('TLY Pay connection store is unavailable');
        }
        $binding = $bindings->get($intent['sales_channel_id'], $context);
        if ($binding === null || $binding['store_id'] !== $intent['tly_store_id']
            || ($binding['last_err'] ?? '') === 'store_identity_mismatch') {
            // Only the API Key of the Payment's own Store can cancel it.
            return 'skipped';
        }
        $api = new PublicApiClient($this->http, $binding['api_origin'], $binding['api_key'],
            $this->timeoutSecs ?? 0, $this->maxResponseBytes ?? 0);
        $paymentId = $intent['payment_id'];
        if ($this->intents->retryAfter($intent['id']) > time()) {
            return 'skipped';
        }
        try {
            $status = $api->getPayment($paymentId)['status'];
            if ($status !== 'open') {
                $this->orders->reconcile($intent['order_transaction_id'], $context);
                return $status;
            }
            try {
                $status = $api->cancelPayment($paymentId)['status'];
            } catch (ApiError $err) {
                // 409: the Payment left `open` meanwhile (paid, expired); Reconcile reads its status.
                if ($err->getCode() !== 409) {
                    throw $err;
                }
                $status = 'conflict';
            }
        } catch (ApiError $err) {
            if ($err->retryAfterSecs !== null) {
                $this->intents->defer($intent['id'], $err->retryAfterSecs);
            }
            throw $err;
        }
        $reconciled = $this->orders->reconcile($intent['order_transaction_id'], $context);
        $this->logger->info('TLY Pay Payment of a cancelled order: cancellation requested', [
            'order_id' => $orderId, 'payment_id' => $paymentId, 'status' => $status, 'reconcile' => $reconciled,
        ]);
        return $status;
    }
}
