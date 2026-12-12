<?php declare(strict_types=1);

namespace TlyPay\Admin;

use Closure;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Uuid\Uuid;
use Throwable;
use TlyPay\Connection\ApiError;
use TlyPay\Payment\PaymentCreationService;
use TlyPay\Payment\PaymentIntentRepository;
use TlyPay\Payment\PaymentStateSynchronizer;
use TlyPay\Webhook\PaymentAuthorityService;

/**
 * Orders of one Sales Channel that chose crypto payment, and the Payment linked to each of them.
 *
 * The list reads only the plugin tables (newest first, status filters counted in one grouped query).
 * The detail reads the Payment from TLY Pay once and keeps the local facts when that read fails;
 * Reconcile applies the authoritative Payment through the same native synchronizer as the Webhook.
 */
final readonly class OrdersView
{
    public const PER_PAGE = 20;

    /** Status filters and the buckets each one includes; an empty list means every order. */
    public const FILTERS = [
        'all' => [],
        'open' => ['open'],
        'paid' => ['paid'],
        'attention' => ['partially_paid', 'overpaid', 'review_required'],
        'closed' => ['expired', 'cancelled'],
        'creating' => ['creating'],
    ];

    private const BUCKET = "CASE WHEN p.`payment_id` IS NULL THEN (CASE WHEN p.`creation_state` = 'creating' "
        . "THEN 'creating' ELSE 'failed' END) ELSE COALESCE(p.`status`, 'open') END";

    /** @param Closure(): PaymentAuthorityService $authority Resolved per request; it needs release constants. */
    public function __construct(
        private Connection $db,
        private PaymentIntentRepository $intents,
        private Closure $authority,
        private PaymentStateSynchronizer $synchronizer
    ) {
    }

    /** @return array{rows: list<array<string, mixed>>, counts: array<string, int>, total: int, page: int, limit: int} */
    public function list(string $salesChannelId, string $filter, int $page): array
    {
        $channel = self::channel($salesChannelId);
        $filter = array_key_exists($filter, self::FILTERS) ? $filter : 'all';
        $buckets = [];
        foreach ($this->db->fetchAllAssociative('SELECT ' . self::BUCKET . ' AS `bucket`, COUNT(*) AS `n` '
            . 'FROM `tly_pay_payment` p WHERE p.`sales_channel_id` = ? GROUP BY `bucket`', [$channel]) as $row) {
            $buckets[(string) $row['bucket']] = (int) $row['n'];
        }
        $counts = [];
        foreach (self::FILTERS as $key => $included) {
            $counts[$key] = array_sum($included === [] ? $buckets : array_intersect_key($buckets, array_flip($included)));
        }
        $total = $counts[$filter];
        $page = min(max(1, $page), max(1, (int) ceil($total / self::PER_PAGE)));
        $included = self::FILTERS[$filter];
        $where = 'p.`sales_channel_id` = ?' . ($included === [] ? ''
            : ' AND ' . self::BUCKET . ' IN (' . implode(', ', array_fill(0, count($included), '?')) . ')');
        $rows = $this->db->fetchAllAssociative('SELECT LOWER(HEX(p.`order_transaction_id`)) AS `transaction_id`, '
            . 'LOWER(HEX(p.`order_id`)) AS `order_id`, o.`order_number`, p.`order_ref`, p.`payment_id`, '
            . self::BUCKET . ' AS `bucket`, p.`source_amount`, p.`source_currency`, p.`source_decimals`, '
            . 'p.`checkout_origin`, p.`return_url`, p.`request_hash`, p.`creation_err`, '
            . 'COALESCE(p.`updated_at`, p.`created_at`) AS `updated_at` '
            . 'FROM `tly_pay_payment` p LEFT JOIN `order` o ON o.`id` = p.`order_id` '
            . 'AND o.`version_id` = p.`order_version_id` WHERE ' . $where
            . ' ORDER BY p.`created_at` DESC, p.`id` DESC LIMIT ' . self::PER_PAGE
            . ' OFFSET ' . (($page - 1) * self::PER_PAGE), [$channel, ...$included]);
        return [
            'rows' => array_map(static fn (array $row): array => [
                'transaction_id' => $row['transaction_id'],
                'order_id' => $row['order_id'],
                'order_number' => $row['order_number'] ?? $row['order_ref'],
                'order_ref' => $row['order_ref'],
                'payment_id' => $row['payment_id'],
                'status' => $row['bucket'],
                'amount' => self::amount((string) $row['source_amount'], (int) $row['source_decimals']),
                'currency' => $row['source_currency'],
                'checkout_mode' => PaymentCreationService::embedded($row) ? 'embedded' : 'hosted',
                'creation_err' => $row['creation_err'],
                'updated_at' => $row['updated_at'],
            ], $rows),
            'counts' => $counts,
            'total' => $total,
            'page' => $page,
            'limit' => self::PER_PAGE,
        ];
    }

    /** @return array<string, mixed>|null */
    public function detail(string $transactionId, Context $context): ?array
    {
        $intent = $this->intent($transactionId);
        if ($intent === null) {
            return null;
        }
        $order = $this->db->fetchAssociative('SELECT o.`order_number`, s.`technical_name` AS `transaction_state` '
            . 'FROM `order` o LEFT JOIN `order_transaction` t ON t.`id` = ? AND t.`version_id` = ? '
            . 'LEFT JOIN `state_machine_state` s ON s.`id` = t.`state_id` WHERE o.`id` = ? AND o.`version_id` = ?', [
                Uuid::fromHexToBytes($transactionId), Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
                Uuid::fromHexToBytes($intent['order_id']), Uuid::fromHexToBytes($intent['order_version_id']),
            ]);
        $settlement = $this->db->fetchAssociative('SELECT `settlement_state`, `exception_markers` FROM `tly_pay_payment` '
            . 'WHERE `id` = ?', [Uuid::fromHexToBytes($intent['id'])]);
        $markers = json_decode($settlement['exception_markers'] ?? '{}', true);
        unset($markers['retry_after'], $markers['next_poll']);
        $live = null;
        $liveState = $intent['payment_id'] === null ? 'none' : 'ok';
        $history = [];
        if ($intent['payment_id'] !== null) {
            try {
                $authority = ($this->authority)();
                $live = $authority instanceof PaymentAuthorityService ? $authority->readCurrent($intent, $context) : null;
                $liveState = $live === null ? 'unavailable' : 'ok';
            } catch (Throwable) {
                $liveState = 'unavailable';
            }
            $history = $this->db->fetchAllAssociative('SELECT `event_id`, `signed_status`, `signed_version`, '
                . '`outcome`, `diag_code`, `created_at` FROM `tly_pay_event` WHERE `payment_assoc_id` = ? '
                . 'ORDER BY `signed_version` DESC, `created_at` DESC LIMIT 50', [Uuid::fromHexToBytes($intent['id'])]);
        }
        return [
            'transaction_id' => $transactionId,
            'order_id' => $intent['order_id'],
            'order_number' => $order['order_number'] ?? $intent['order_ref'],
            'order_ref' => $intent['order_ref'],
            'transaction_state' => $order['transaction_state'] ?? null,
            'payment_id' => $intent['payment_id'],
            'status' => $intent['payment_id'] === null ? ($intent['creation_state'] === 'creating' ? 'creating' : 'failed')
                : ($intent['status'] ?? 'open'),
            'status_version' => $intent['status_version'],
            'creation_err' => $intent['creation_err'],
            'amount' => self::amount($intent['source_amount'], $intent['source_decimals']),
            'currency' => $intent['source_currency'],
            'checkout_mode' => PaymentCreationService::embedded($intent) ? 'embedded' : 'hosted',
            'checkout_origin' => $intent['checkout_origin'],
            'client_ref' => $intent['client_ref'],
            'settlement_state' => $settlement['settlement_state'] ?? null,
            'exception_markers' => $markers ?: null,
            'live' => $live === null ? null : array_intersect_key($live, array_flip([
                'status', 'status_version', 'activated_at', 'payment_expires_at', 'updated_at',
            ])),
            'live_state' => $liveState,
            'stale' => $live !== null && ($live['status_version'] !== $intent['status_version']
                || $live['status'] !== $intent['status']),
            'history' => array_map(static fn (array $event): array => [
                'event_id' => $event['event_id'],
                'status' => $event['signed_status'],
                'version' => (int) $event['signed_version'],
                'outcome' => $event['outcome'],
                'diag_code' => $event['diag_code'],
                'received_at' => $event['created_at'],
            ], $history),
        ];
    }

    /** Applies the authoritative Payment now. @return string `reconcile_applied`, `reconcile_unavailable` or `reconcile_failed` */
    public function reconcile(string $transactionId, Context $context): string
    {
        try {
            $intent = $this->intent($transactionId);
        } catch (Throwable) {
            return 'reconcile_failed';
        }
        if ($intent === null || $intent['payment_id'] === null) {
            return 'reconcile_unavailable';
        }
        $paidClaimed = false;
        try {
            if ($this->intents->retryAfter($intent['id']) > time()) {
                return 'reconcile_unavailable';
            }
            $authority = ($this->authority)();
            if (!$authority instanceof PaymentAuthorityService) {
                return 'reconcile_failed';
            }
            $payment = $authority->readCurrent($intent, $context);
            $paidClaimed = $this->synchronizer->claimPaid($intent, $payment);
            $this->db->transactional(fn (): string => $this->synchronizer->applyLocked($intent, $payment,
                $context, $paidClaimed));
        } catch (Throwable $err) {
            if ($err instanceof ApiError && $err->retryAfterSecs !== null) {
                $this->intents->defer($intent['id'], $err->retryAfterSecs);
            }
            if ($paidClaimed) {
                try {
                    $this->synchronizer->reviewClaim($intent);
                } catch (Throwable) {
                    // The durable Webhook reviews the claim on its next delivery.
                }
            }
            return 'reconcile_failed';
        }
        return 'reconcile_applied';
    }

    /** @return array<string, mixed>|null */
    private function intent(string $transactionId): ?array
    {
        if (!Uuid::isValid($transactionId)) {
            throw new InvalidArgumentException('Invalid OrderTransaction ID');
        }
        return $this->intents->getByTransaction($transactionId, Defaults::LIVE_VERSION);
    }

    /** Formats raw minor units as a decimal string at the stored precision. */
    public static function amount(string $raw, int $decimals): string
    {
        if (preg_match('/\A[0-9]+\z/D', $raw) !== 1 || $decimals < 0) {
            return '';
        }
        if ($decimals === 0) {
            return ltrim($raw, '0') ?: '0';
        }
        $raw = str_pad($raw, $decimals + 1, '0', STR_PAD_LEFT);
        return (ltrim(substr($raw, 0, -$decimals), '0') ?: '0') . '.' . substr($raw, -$decimals);
    }

    private static function channel(string $salesChannelId): string
    {
        if (!Uuid::isValid($salesChannelId)) {
            throw new InvalidArgumentException('Invalid Sales Channel ID');
        }
        return Uuid::fromHexToBytes($salesChannelId);
    }
}
