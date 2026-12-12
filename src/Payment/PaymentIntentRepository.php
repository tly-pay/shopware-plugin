<?php declare(strict_types=1);

namespace TlyPay\Payment;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use RuntimeException;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;
use TlyPay\Connection\ClientRef;

/**
 * Reserves one immutable OrderTransaction Payment before contacting the Public API. The intent keeps
 * its Idempotency-Key, TLY Store and canonical request with `client_ref` for life, so a lost creation
 * response is recovered by replaying it. `creation_state` is `creating` until a Payment ID is bound,
 * `bound` afterwards, or `failed` after a definitive rejection. The saved `order_ref` is the order
 * number sent to TLY Pay; it is matched as stored and never recomputed.
 */
final readonly class PaymentIntentRepository
{
    private const RETRY_AFTER = "COALESCE(CAST(JSON_EXTRACT(`exception_markers`, '$.retry_after') AS SIGNED), 0)";

    public function __construct(private Connection $db)
    {
    }

    /** @return array<string, mixed> */
    public function reserve(PaymentIntent $intent, string $clientRef): array
    {
        if (!ClientRef::valid($clientRef)) {
            throw new RuntimeException('Invalid TLY Pay client_ref');
        }
        try {
            $this->db->insert('tly_pay_payment', [
                'id' => Uuid::fromHexToBytes(Uuid::randomHex()),
                'order_id' => Uuid::fromHexToBytes($intent->orderId),
                'order_version_id' => Uuid::fromHexToBytes($intent->orderVersionId),
                'order_transaction_id' => Uuid::fromHexToBytes($intent->txId),
                'order_transaction_version_id' => Uuid::fromHexToBytes($intent->txVersionId),
                'order_ref' => $intent->orderRef,
                'sales_channel_id' => Uuid::fromHexToBytes($intent->salesChannelId),
                'profile_ref' => $intent->domainId,
                'tly_store_id' => $intent->store->storeId,
                'idempotency_key' => bin2hex(random_bytes(16)),
                'request_hash' => $intent->requestHash,
                'source_amount' => $intent->amountRaw,
                'source_currency' => $intent->store->sourceCurrency,
                'source_decimals' => $intent->store->sourceDecimals,
                'checkout_origin' => $intent->checkoutOrigin,
                'return_url' => $intent->returnUrl,
                'client_ref' => $clientRef,
                'creation_state' => 'creating',
                'status_version' => 0,
                'settlement_state' => 'idle',
                'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
        } catch (UniqueConstraintViolationException) {
            // A concurrent retry must use the row that won the unique transaction key.
        }
        // The saved order_ref and return_url win over the current ones: the frozen request is
        // replayed as sent, so an order keeps the checkout mode its Payment was created with.
        $saved = $this->getByTransaction($intent->txId, $intent->txVersionId);
        if ($saved === null || $saved['order_id'] !== $intent->orderId
            || $saved['order_version_id'] !== $intent->orderVersionId
            || $saved['sales_channel_id'] !== $intent->salesChannelId
            || $saved['profile_ref'] !== $intent->domainId
            || $saved['tly_store_id'] !== $intent->store->storeId
            || $saved['source_amount'] !== $intent->amountRaw
            || $saved['source_currency'] !== $intent->store->sourceCurrency
            || $saved['source_decimals'] !== $intent->store->sourceDecimals
            || $saved['checkout_origin'] !== $intent->checkoutOrigin) {
            throw new RuntimeException('OrderTransaction Payment intent conflicts with current checkout');
        }
        return $saved;
    }

    /** @return array<string, mixed>|null */
    public function getByTransaction(string $txId, string $txVersionId): ?array
    {
        if (!Uuid::isValid($txId) || !Uuid::isValid($txVersionId)) {
            throw new RuntimeException('Invalid OrderTransaction identity');
        }
        $row = $this->db->fetchAssociative('SELECT LOWER(HEX(`id`)) AS `id`, '
            . 'LOWER(HEX(`order_id`)) AS `order_id`, '
            . 'LOWER(HEX(`order_version_id`)) AS `order_version_id`, '
            . 'LOWER(HEX(`order_transaction_id`)) AS `order_transaction_id`, '
            . 'LOWER(HEX(`order_transaction_version_id`)) AS `order_transaction_version_id`, '
            . '`order_ref`, LOWER(HEX(`sales_channel_id`)) AS `sales_channel_id`, '
            . '`profile_ref`, `tly_store_id`, `idempotency_key`, `request_hash`, '
            . '`source_amount`, `source_currency`, `source_decimals`, `checkout_origin`, `return_url`, `client_ref`, '
            . '`payment_id`, `creation_state`, `creation_err`, `status`, `status_version` FROM `tly_pay_payment` '
            . 'WHERE `order_transaction_id` = ? AND `order_transaction_version_id` = ?', [
                Uuid::fromHexToBytes($txId), Uuid::fromHexToBytes($txVersionId),
            ]);
        if ($row === false) {
            return null;
        }
        $decimals = filter_var($row['source_decimals'], FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 0, 'max_range' => 18]]);
        $version = filter_var($row['status_version'], FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 0]]);
        if (!Uuid::isValid($row['id']) || $row['order_transaction_id'] !== $txId
            || $row['order_transaction_version_id'] !== $txVersionId
            || !Uuid::isValid($row['order_id']) || !Uuid::isValid($row['order_version_id'])
            || !Uuid::isValid($row['sales_channel_id']) || !Uuid::isValid($row['profile_ref'])
            || !is_string($row['order_ref']) || !PaymentIntent::validOrderRef($row['order_ref'])
            || preg_match('/\As[0-9a-z]{16}t\z/D', (string) $row['tly_store_id']) !== 1
            || preg_match('/\A[0-9a-f]{32}\z/D', (string) $row['idempotency_key']) !== 1
            || preg_match('/\A[0-9a-f]{64}\z/D', (string) $row['request_hash']) !== 1
            || $decimals === false
            || ($row['payment_id'] !== null
                && preg_match('/\Ac[0-9a-z]{20}o\z/D', (string) $row['payment_id']) !== 1)
            || !is_string($row['client_ref']) || !ClientRef::valid($row['client_ref'])
            || ($row['return_url'] !== null && !is_string($row['return_url']))
            || !in_array($row['creation_state'], ['creating', 'bound', 'failed'], true)
            || ($row['creation_state'] === 'bound') !== ($row['payment_id'] !== null)
            || $version === false) {
            throw new RuntimeException('Stored OrderTransaction Payment intent is invalid');
        }
        try {
            $expected = hash('sha256', PaymentIntent::requestJson(
                $row['order_ref'], $row['source_currency'], $row['source_amount'], PaymentIntent::sentOrigin($row),
                $row['return_url']
            ));
        } catch (\InvalidArgumentException $e) {
            throw new RuntimeException('Stored OrderTransaction Payment intent is invalid', 0, $e);
        }
        if (!hash_equals($row['request_hash'], $expected)) {
            throw new RuntimeException('Stored OrderTransaction Payment request changed');
        }
        $row['source_decimals'] = $decimals;
        $row['status_version'] = $version;
        return $row;
    }

    /**
     * Binds the Payment ID returned for the intent's key. A different saved Payment ID is an integrity
     * error and is never overwritten.
     */
    public function bindPaymentId(string $txId, string $txVersionId,
        string $idempotencyKey, string $paymentId): void
    {
        if (!Uuid::isValid($txId) || !Uuid::isValid($txVersionId)
            || preg_match('/\A[0-9a-f]{32}\z/D', $idempotencyKey) !== 1
            || preg_match('/\Ac[0-9a-z]{20}o\z/D', $paymentId) !== 1) {
            throw new RuntimeException('Invalid Payment association');
        }
        $this->db->executeStatement('UPDATE `tly_pay_payment` SET `payment_id` = ?, '
            . "`creation_state` = 'bound', `creation_err` = NULL, "
            . '`updated_at` = ? WHERE `order_transaction_id` = ? '
            . 'AND `order_transaction_version_id` = ? AND `idempotency_key` = ? '
            . 'AND (`payment_id` IS NULL OR `payment_id` = ?)', [
                $paymentId, gmdate('Y-m-d H:i:s'), Uuid::fromHexToBytes($txId),
                Uuid::fromHexToBytes($txVersionId), $idempotencyKey, $paymentId,
            ]);
        $saved = $this->getByTransaction($txId, $txVersionId);
        if ($saved === null || $saved['idempotency_key'] !== $idempotencyKey
            || $saved['payment_id'] !== $paymentId) {
            throw new RuntimeException('Payment association conflicts with OrderTransaction intent');
        }
    }

    /**
     * Whether Complete payment of a live order would reopen an existing Payment of TLY Store `$storeId`
     * priced in `$currency`: the order's latest transaction (the one Shopware reopens for the same
     * method) has a creating or bound intent whose Payment is not known to have ended.
     */
    public function reopenable(string $orderId, string $salesChannelId, string $storeId, string $currency): bool
    {
        if (!Uuid::isValid($orderId) || !Uuid::isValid($salesChannelId)) {
            return false;
        }
        $live = Uuid::fromHexToBytes(Defaults::LIVE_VERSION);
        return $this->db->fetchOne('SELECT 1 FROM `tly_pay_payment` p WHERE p.`order_id` = ? '
            . 'AND p.`order_version_id` = ? AND p.`order_transaction_version_id` = ? AND p.`sales_channel_id` = ? '
            . "AND p.`tly_store_id` = ? AND p.`source_currency` = ? AND p.`creation_state` IN ('creating', 'bound') "
            . "AND (p.`status` IS NULL OR p.`status` IN ('open', 'partially_paid')) "
            . 'AND p.`order_transaction_id` = (SELECT t.`id` FROM `order_transaction` t '
            . 'WHERE t.`order_id` = p.`order_id` AND t.`order_version_id` = p.`order_version_id` '
            . 'AND t.`version_id` = p.`order_transaction_version_id` ORDER BY t.`created_at` DESC LIMIT 1)', [
                Uuid::fromHexToBytes($orderId), $live, $live, Uuid::fromHexToBytes($salesChannelId), $storeId, $currency,
            ]) !== false;
    }

    /**
     * @return list<array<string, mixed>> Intents of the live order whose Payment may still be open: bound,
     *   and open or not yet updated as far as this shop knows; the live Payment decides. Oldest first.
     */
    public function openForOrder(string $orderId): array
    {
        if (!Uuid::isValid($orderId)) {
            return [];
        }
        $live = Uuid::fromHexToBytes(Defaults::LIVE_VERSION);
        return $this->select('`order_id` = ? AND `order_version_id` = ? AND `order_transaction_version_id` = ? '
            . "AND `creation_state` = 'bound' AND (`status` IS NULL OR `status` = 'open') "
            . 'ORDER BY `created_at`, `id`', [Uuid::fromHexToBytes($orderId), $live, $live]);
    }

    /** @return list<array<string, mixed>> Creating intents saved with this Store and `order_ref`, newest first. */
    public function creating(string $salesChannelId, string $storeId, string $orderRef): array
    {
        return iterator_to_array($this->replays($salesChannelId, $storeId, $orderRef), false);
    }

    /** Walk by key, not offset: each successful replay removes a row from this result. */
    public function replays(string $salesChannelId, string $storeId, string $orderRef): iterable
    {
        if (!Uuid::isValid($salesChannelId) || !PaymentIntent::validOrderRef($orderRef)) {
            return;
        }
        $cursor = null;
        do {
            $params = [Uuid::fromHexToBytes($salesChannelId), $storeId, $orderRef];
            $after = '';
            if ($cursor !== null) {
                $after = ' AND (`created_at`, `id`) < (?, ?)';
                array_push($params, $cursor['created_at'], $cursor['id']);
            }
            $rows = $this->db->fetchAllAssociative('SELECT `id`, `created_at`, LOWER(HEX(`order_transaction_id`)) AS `tx`, '
                . 'LOWER(HEX(`order_transaction_version_id`)) AS `version` FROM `tly_pay_payment` '
                . 'WHERE `sales_channel_id` = ? AND `tly_store_id` = ? AND `order_ref` = ? '
                . "AND `creation_state` = 'creating'" . $after . ' ORDER BY `created_at` DESC, `id` DESC LIMIT 25', $params);
            foreach ($rows as $cursor) {
                $intent = $this->getByTransaction($cursor['tx'], $cursor['version']);
                if ($intent !== null && $intent['order_ref'] === $orderRef && $intent['creation_state'] === 'creating') {
                    yield $intent;
                }
            }
        } while (count($rows) === 25);
    }

    /** The deadline belongs to the Payment, so every automatic path sees the same Retry-After. */
    public function defer(string $id, int $seconds): void
    {
        $until = time() + max(1, min(86400, $seconds));
        $this->db->executeStatement("UPDATE `tly_pay_payment` SET `exception_markers` = "
            . "JSON_SET(COALESCE(`exception_markers`, JSON_OBJECT()), '$.retry_after', CAST(? AS SIGNED)) "
            . "WHERE `id` = ? AND " . self::RETRY_AFTER . ' < CAST(? AS SIGNED)', [$until, Uuid::fromHexToBytes($id), $until]);
    }

    public function retryAfter(string $id): int
    {
        return (int) $this->db->fetchOne('SELECT ' . self::RETRY_AFTER . ' FROM `tly_pay_payment` WHERE `id` = ?',
            [Uuid::fromHexToBytes($id)]);
    }

    /**
     * @return list<array<string, mixed>> Creating intents saved at or before `$before`, least recently
     *   attempted first, so intents that keep failing do not hold back the others.
     */
    public function due(string $before, int $limit): array
    {
        return $this->dueAt($before, $limit, time());
    }

    /** @return list<array<string, mixed>> */
    public function dueAt(string $before, int $limit, int $now): array
    {
        if ($limit < 1 || $limit > 100) {
            throw new RuntimeException('Invalid Payment recovery batch');
        }
        return $this->select("`creation_state` = 'creating' AND `created_at` <= ? "
            . "AND (`creation_err` IS NULL OR `creation_err` NOT IN ('no_connection', 'unauthorized', 'forbidden') "
            . 'OR `updated_at` <= ?) AND ' . self::RETRY_AFTER . ' <= CAST(? AS SIGNED) '
            . 'ORDER BY COALESCE(`updated_at`, `created_at`), `id` LIMIT ' . $limit,
            [$before, gmdate('Y-m-d H:i:s', $now - 3600), $now]);
    }

    /**
     * Poll missed notifications and cancellations. The poll clock is independent of updated_at, which
     * marks the last Payment change and anchors the seven-day watch for late funds.
     */
    public function pollDue(int $now, int $limit): iterable
    {
        if ($limit < 1 || $limit > 100) {
            throw new RuntimeException('Invalid Payment recovery batch');
        }
        $next = "COALESCE(CAST(JSON_EXTRACT(`exception_markers`, '$.next_poll') AS SIGNED), 0)";
        $live = Uuid::fromHexToBytes(Defaults::LIVE_VERSION);
        $rows = $this->db->fetchAllAssociative('SELECT p.`id`, LOWER(HEX(p.`order_transaction_id`)) AS `tx`, '
            . 'p.`status`, s.`technical_name` AS `order_state`, COALESCE(p.`updated_at`, p.`created_at`) AS `changed` '
            . 'FROM `tly_pay_payment` p INNER JOIN `order` o ON o.`id` = p.`order_id` AND o.`version_id` = p.`order_version_id` '
            . 'INNER JOIN `state_machine_state` s ON s.`id` = o.`state_id` '
            . "WHERE p.`creation_state` = 'bound' AND p.`order_version_id` = ? AND p.`order_transaction_version_id` = ? "
            . "AND (s.`technical_name` = 'cancelled' OR COALESCE(p.`updated_at`, p.`created_at`) <= ?) "
            . "AND (p.`status` IS NULL OR p.`status` IN ('open', 'partially_paid', 'review_required') "
            . 'OR COALESCE(p.`updated_at`, p.`created_at`) >= ?) AND ' . self::RETRY_AFTER . ' <= CAST(? AS SIGNED) '
            . 'AND ' . $next . ' <= CAST(? AS SIGNED) ORDER BY ' . $next . ', p.`created_at`, p.`id` LIMIT ' . $limit,
            [$live, $live, gmdate('Y-m-d H:i:s', $now - 300), gmdate('Y-m-d H:i:s', $now - 7 * 86400), $now, $now]);
        foreach ($rows as $row) {
            $closed = in_array($row['status'], ['paid', 'overpaid', 'expired', 'cancelled'], true);
            $age = $now - strtotime($row['changed'] . ' UTC');
            $delay = $closed ? min(86400, max(3600, intdiv($age, 4))) : 300;
            $claimed = $this->db->executeStatement("UPDATE `tly_pay_payment` SET `exception_markers` = "
                . "JSON_SET(COALESCE(`exception_markers`, JSON_OBJECT()), '$.next_poll', CAST(? AS SIGNED)) "
                . 'WHERE `id` = ? AND ' . $next . ' <= CAST(? AS SIGNED) AND ' . self::RETRY_AFTER . ' <= CAST(? AS SIGNED)',
                [$now + $delay, $row['id'], $now, $now]);
            if ($claimed === 1) {
                yield $row['tx'] => $row['order_state'];
            }
        }
    }

    /** Marks a creating intent failed for good. @param array<string, mixed> $intent */
    public function fail(array $intent, string $err): void
    {
        $this->note($intent, 'creating', 'failed', $err);
    }

    /** Records why a recovery attempt left the intent creating. @param array<string, mixed> $intent */
    public function attempted(array $intent, string $err): void
    {
        $this->note($intent, 'creating', 'creating', $err);
    }

    /**
     * A buyer retry sends a rejected intent once more with the same key and request, because TLY Pay
     * saved nothing for it; it is creating again until that outcome is known.
     *
     * @param array<string, mixed> $intent @return array<string, mixed>
     */
    public function reopen(array $intent): array
    {
        $this->note($intent, 'failed', 'creating', null);
        return ['creation_state' => 'creating', 'creation_err' => null] + $intent;
    }

    /** @param array<string, mixed> $intent */
    private function note(array $intent, string $from, string $to, ?string $err): void
    {
        if ($err !== null && preg_match('/\A[a-z_]{1,64}\z/D', $err) !== 1) {
            throw new RuntimeException('Invalid Payment intent error');
        }
        $this->db->executeStatement('UPDATE `tly_pay_payment` SET `creation_state` = ?, `creation_err` = ?, '
            . '`updated_at` = ? WHERE `id` = ? AND `idempotency_key` = ? AND `creation_state` = ?', [
                $to, $err, gmdate('Y-m-d H:i:s'), Uuid::fromHexToBytes($intent['id']),
                $intent['idempotency_key'], $from,
            ]);
    }

    /** @param list<mixed> $params @return list<array<string, mixed>> */
    private function select(string $where, array $params): array
    {
        $rows = $this->db->fetchAllAssociative('SELECT LOWER(HEX(`order_transaction_id`)) AS `tx_id`, '
            . 'LOWER(HEX(`order_transaction_version_id`)) AS `tx_version_id` FROM `tly_pay_payment` WHERE '
            . $where, $params);
        return array_map(fn (array $row): array => $this->getByTransaction($row['tx_id'], $row['tx_version_id'])
            ?? throw new RuntimeException('OrderTransaction Payment intent disappeared'), $rows);
    }
}
