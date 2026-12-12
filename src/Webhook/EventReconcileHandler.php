<?php declare(strict_types=1);

namespace TlyPay\Webhook;

use Closure;
use Doctrine\DBAL\Connection;
use RuntimeException;
use Throwable;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Uuid\Uuid;
use TlyPay\Connection\ApiError;
use TlyPay\Payment\PaymentIntentRepository;
use TlyPay\Payment\PaymentStateSynchronizer;

/** Reconciles one signed inbox row against Payment authority and native transaction state. */
final readonly class EventReconcileHandler
{
    public function __construct(
        private Connection $db,
        private PaymentIntentRepository $intents,
        private Closure $authority,
        private PaymentStateSynchronizer $synchronizer
    ) {
    }

    public function __invoke(EventReconcileMessage $message): void
    {
        if (!Uuid::isValid($message->eventId)) {
            throw new RuntimeException('Invalid Webhook inbox ID');
        }
        $context = Context::createCLIContext();
        $row = $this->event($message->eventId, false);
        if ($row === null || $row['outcome'] === 'synchronized'
            || $row['outcome'] === 'manual_review' || $row['outcome'] === 'stale') {
            return;
        }
        if ($row['diag_code'] !== null && $row['next_retry_at'] > gmdate('Y-m-d H:i:s')) {
            return;
        }
        $intent = $this->intents->getByTransaction($row['tx_id'], $row['tx_version_id']);
        if ($intent === null || $intent['id'] !== $row['assoc_id']
            || $intent['payment_id'] !== $row['payment_id']
            || $intent['sales_channel_id'] !== $row['sales_channel_id']) {
            throw new RuntimeException('Webhook Payment association changed');
        }
        // Resolved per message: Shopware's task runner builds every message handler.
        $authority = ($this->authority)();
        if (!$authority instanceof PaymentAuthorityService) {
            throw new RuntimeException('TLY Pay authority service is unavailable');
        }
        $remaining = $this->intents->retryAfter($intent['id']) - time();
        try {
            if ($remaining > 0) {
                $this->postpone($message, $row, $remaining, 'retry_after', true);
                return;
            }
            $payment = $authority->read($intent, $row['signed_status'], (int) $row['signed_version'], $context);
        } catch (ApiError $err) {
            $wait = $err->publicCode === 'store_unavailable' || in_array($err->getCode(), [401, 403, 404], true);
            if (!$wait && $err->retryAfterSecs === null) {
                throw $err;
            }
            $delay = $wait ? 3600 : min(86400, max(1, $err->retryAfterSecs));
            if (!$wait) {
                $this->intents->defer($intent['id'], $delay);
            }
            $this->postpone($message, $row, $delay, $wait ? 'store_unavailable' : 'retry_after', $wait);
            return;
        }
        $paidClaimed = $this->synchronizer->claimPaid($intent, $payment);
        try {
            $this->db->transactional(function () use ($message, $row, $intent, $payment,
                $context, $paidClaimed): void {
                $locked = $this->event($message->eventId, true);
                if ($locked === null || $locked['assoc_id'] !== $row['assoc_id']
                    || $locked['event_id'] !== $row['event_id']
                    || $locked['signed_status'] !== $row['signed_status']
                    || $locked['signed_version'] !== $row['signed_version']) {
                    throw new RuntimeException('Webhook inbox row changed');
                }
                if (in_array($locked['outcome'], ['synchronized', 'manual_review', 'stale'], true)) {
                    if ($paidClaimed) {
                        $this->synchronizer->reviewClaim($intent);
                    }
                    return;
                }
                if ($locked['outcome'] !== 'pending' && $locked['outcome'] !== 'processing') {
                    throw new RuntimeException('Webhook inbox outcome is invalid');
                }
                $outcome = $this->synchronizer->applyLocked($intent, $payment, $context,
                    $paidClaimed);
                // A later overpayment or closure is not the outcome of an earlier open notification.
                $superseded = $row['signed_status'] === 'open' && $payment['status'] !== 'open';
                $this->finish($message->eventId, $superseded ? 'stale' : $outcome);
            });
        } catch (Throwable $e) {
            if ($paidClaimed) {
                $this->synchronizer->reviewClaim($intent);
            }
            throw $e;
        }
    }

    /** Release the scheduled attempt if no read was possible. */
    private function postpone(EventReconcileMessage $message, array $row, int $delay, string $reason, bool $unused): void
    {
        $this->db->executeStatement('UPDATE `tly_pay_event` SET `next_retry_at` = ?, `diag_code` = ?, '
            . '`retry_count` = ?, `updated_at` = ? WHERE `id` = ? AND `outcome` = ? AND `retry_count` = ? '
            . 'AND (`next_retry_at` IS NULL OR `next_retry_at` = ?)', [
                gmdate('Y-m-d H:i:s', time() + $delay), $reason,
                max(0, (int) $row['retry_count'] - (int) $unused), gmdate('Y-m-d H:i:s'),
                Uuid::fromHexToBytes($message->eventId), 'pending', $row['retry_count'], $row['next_retry_at'],
            ]);
    }

    /** @return array<string, mixed>|null */
    private function event(string $id, bool $lock): ?array
    {
        $row = $this->db->fetchAssociative('SELECT LOWER(HEX(e.`payment_assoc_id`)) AS `assoc_id`, '
            . 'e.`retry_count`, e.`next_retry_at`, e.`diag_code`, '
            . 'e.`event_id`, e.`signed_status`, e.`signed_version`, e.`outcome`, '
            . 'LOWER(HEX(p.`order_id`)) AS `order_id`, '
            . 'LOWER(HEX(p.`order_transaction_id`)) AS `tx_id`, '
            . 'LOWER(HEX(p.`order_transaction_version_id`)) AS `tx_version_id`, '
            . 'LOWER(HEX(p.`sales_channel_id`)) AS `sales_channel_id`, p.`payment_id` '
            . 'FROM `tly_pay_event` e INNER JOIN `tly_pay_payment` p '
            . 'ON p.`id` = e.`payment_assoc_id` WHERE e.`id` = ?'
            . ($lock ? ' FOR UPDATE' : ''), [Uuid::fromHexToBytes($id)]);
        return $row === false ? null : $row;
    }

    private function finish(string $id, string $outcome): void
    {
        $this->db->executeStatement('UPDATE `tly_pay_event` SET `outcome` = ?, `diag_code` = NULL, `next_retry_at` = NULL, '
            . '`updated_at` = ? WHERE `id` = ?', [
                $outcome, gmdate('Y-m-d H:i:s'), Uuid::fromHexToBytes($id),
            ]);
    }
}
