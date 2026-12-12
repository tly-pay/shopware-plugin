<?php declare(strict_types=1);

namespace TlyPay\Payment;

use Doctrine\DBAL\Connection;
use JsonException;
use RuntimeException;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Checkout\Order\OrderStates;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Uuid\Uuid;

/** Applies one authoritative Payment version to the current native OrderTransaction. */
final readonly class PaymentStateSynchronizer
{
    public function __construct(private Connection $db, private OrderTransactionStateHandler $states)
    {
    }

    /** @param array<string, mixed> $intent @param array<string, mixed> $payment */
    public function claimPaid(array $intent, array $payment): bool
    {
        if (!in_array($payment['status'] ?? null, ['paid', 'overpaid'], true)) {
            return false;
        }
        $assocId = $intent['id'] ?? null;
        $paymentId = $intent['payment_id'] ?? null;
        $version = $payment['status_version'] ?? null;
        if ($this->db->isTransactionActive() || !is_string($assocId) || !Uuid::isValid($assocId)
            || !is_string($paymentId) || ($payment['payment_id'] ?? null) !== $paymentId
            || !is_int($version) || $version < 1) {
            throw new RuntimeException('Invalid Shopware paid settlement claim');
        }
        return $this->db->executeStatement('UPDATE `tly_pay_payment` SET '
            . '`settlement_state` = ?, `updated_at` = ? WHERE `id` = ? AND `payment_id` = ? '
            . 'AND `status_version` < ? AND (`status` IS NULL OR `status` NOT IN (?, ?)) '
            . 'AND `settlement_state` = ?', [
                'settling', gmdate('Y-m-d H:i:s'), Uuid::fromHexToBytes($assocId),
                $paymentId, $version, 'paid', 'overpaid', 'idle',
            ]) === 1;
    }

    /** @param array<string, mixed> $intent */
    public function reviewClaim(array $intent): void
    {
        $assocId = $intent['id'] ?? null;
        if (!is_string($assocId) || !Uuid::isValid($assocId)) {
            throw new RuntimeException('Invalid Shopware paid settlement claim');
        }
        $this->db->executeStatement('UPDATE `tly_pay_payment` SET `settlement_state` = ?, '
            . '`updated_at` = ? WHERE `id` = ? AND `settlement_state` = ?', [
                'review', gmdate('Y-m-d H:i:s'), Uuid::fromHexToBytes($assocId), 'settling',
            ]);
    }

    /**
     * With $resume, pay() may restart a same-version open or partially paid Payment after
     * Shopware reopened the transaction for Complete payment.
     *
     * @param array<string, mixed> $intent @param array<string, mixed> $payment
     */
    public function applyLocked(array $intent, array $payment, Context $context,
        bool $paidClaimed = false, bool $resume = false): string
    {
        $assocId = $intent['id'] ?? null;
        $orderId = $intent['order_id'] ?? null;
        $txId = $intent['order_transaction_id'] ?? null;
        $txVersionId = $intent['order_transaction_version_id'] ?? null;
        $paymentId = $intent['payment_id'] ?? null;
        $status = $payment['status'] ?? null;
        $version = $payment['status_version'] ?? null;
        if (!$this->db->isTransactionActive() || $context->getVersionId() !== Defaults::LIVE_VERSION
            || !is_string($assocId) || !Uuid::isValid($assocId)
            || !is_string($orderId) || !Uuid::isValid($orderId)
            || !is_string($txId) || !Uuid::isValid($txId)
            || $txVersionId !== Defaults::LIVE_VERSION
            || !is_string($paymentId) || preg_match('/\Ac[a-z0-9]{20}o\z/D', $paymentId) !== 1
            || ($payment['payment_id'] ?? null) !== $paymentId
            || !is_string($status) || !in_array($status, [
                'open', 'partially_paid', 'paid', 'overpaid', 'expired', 'cancelled', 'review_required',
            ], true)
            || !is_int($version) || $version < 1) {
            throw new RuntimeException('Invalid Shopware Payment synchronization request');
        }
        $assoc = $this->db->fetchAssociative('SELECT LOWER(HEX(`order_transaction_id`)) AS `tx_id`, '
            . '`payment_id`, `status`, `status_version`, `settlement_state`, '
            . '`exception_markers` FROM `tly_pay_payment` '
            . 'WHERE `id` = ? FOR UPDATE', [Uuid::fromHexToBytes($assocId)]);
        if ($assoc === false || $assoc['tx_id'] !== $txId
            || $assoc['payment_id'] !== $paymentId
            || !in_array($assoc['settlement_state'] ?? null, ['idle', 'settling', 'paid', 'review'], true)) {
            throw new RuntimeException('Shopware Payment association changed');
        }
        $savedVersion = (int) $assoc['status_version'];
        if ($assoc['settlement_state'] === 'settling' && !$paidClaimed) {
            $this->db->executeStatement('UPDATE `tly_pay_payment` SET `settlement_state` = ?, '
                . '`updated_at` = ? WHERE `id` = ? AND `settlement_state` = ?', [
                    'review', gmdate('Y-m-d H:i:s'), Uuid::fromHexToBytes($assocId), 'settling',
                ]);
            $assoc['settlement_state'] = 'review';
        }
        // At the deadline the API projects open as expired without a version increment.
        $deadlineExpiry = $version === $savedVersion && $assoc['status'] === 'open' && $status === 'expired';
        if ($version <= $savedVersion && !$deadlineExpiry) {
            if ($paidClaimed) {
                $this->finishClaim($assocId, 'review');
            }
            if ($version === $savedVersion && $assoc['status'] !== $status) {
                throw new RuntimeException('Payment authority conflicts with saved status');
            }
            $resume = $resume && !$paidClaimed && $version === $savedVersion
                && in_array($status, ['open', 'partially_paid'], true)
                && $assoc['settlement_state'] === 'idle';
            if (!$resume) {
                return 'stale';
            }
        } else {
            $resume = false;
        }
        try {
            $markers = $assoc['exception_markers'] === null ? []
                : json_decode($assoc['exception_markers'], true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException('Stored Payment exception markers are invalid', 0, $e);
        }
        if (!is_array($markers) || ($markers !== [] && array_is_list($markers))) {
            throw new RuntimeException('Stored Payment exception markers are invalid');
        }
        $transactions = $this->db->fetchAllAssociative('SELECT LOWER(HEX(`id`)) AS `tx_id`, '
            . '`created_at` FROM `order_transaction` '
            . 'WHERE `order_id` = ? AND `version_id` = ? AND `order_version_id` = ? '
            . 'ORDER BY `created_at` DESC LIMIT 2', [
                Uuid::fromHexToBytes($orderId), Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
                Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
            ]);
        $latest = $transactions[0]['tx_id'] ?? null;
        $ambiguous = isset($transactions[1])
            && $transactions[0]['created_at'] === $transactions[1]['created_at'];
        if ($ambiguous || $latest !== $txId) {
            // Keep the Payment record current without changing a superseded native transaction.
            if (!$resume) {
                $this->saveStatus($assocId, $status, $version);
            }
            if ($paidClaimed) {
                $this->finishClaim($assocId, 'review');
            }
            return in_array($status, ['paid', 'overpaid', 'partially_paid', 'review_required'], true)
                ? 'manual_review' : 'stale';
        }
        $native = $this->nativeState($txId, $orderId);
        if (!is_string($native)) {
            throw new RuntimeException('Native OrderTransaction state is unavailable');
        }
        if ($resume && !in_array($native, [OrderTransactionStates::STATE_OPEN,
            OrderTransactionStates::STATE_UNCONFIRMED], true)) {
            return 'stale';
        }
        $cancelled = $this->orderCancelled($orderId);
        $held = in_array($status, ['partially_paid', 'paid', 'overpaid'], true)
            && ($cancelled || in_array($assoc['status'], ['review_required', 'expired', 'cancelled'], true)
                || !empty($markers['review_required'])
                || !empty($markers['expired'])
                || !empty($markers['cancelled']));
        if ($assoc['settlement_state'] === 'review'
            || ($paidClaimed && $assoc['settlement_state'] !== 'settling')) {
            $held = true;
        }
        if ($assoc['settlement_state'] === 'paid'
            && $native !== OrderTransactionStates::STATE_PAID) {
            $held = true;
        }
        if (in_array($status, ['paid', 'overpaid'], true)
            && !in_array($assoc['status'], ['paid', 'overpaid'], true)
            && !$held && !$paidClaimed) {
            throw new RuntimeException('Native paid settlement claim is unavailable');
        }
        if (in_array($status, ['paid', 'overpaid'], true)
            && $native === OrderTransactionStates::STATE_PAID
            && !in_array($assoc['status'], ['paid', 'overpaid'], true)) {
            $held = true;
        }
        if (!$held && $paidClaimed && !$this->orderMatches($intent)) {
            $held = true;
        }
        if ($cancelled && $status === 'open') {
            return 'stale';
        }
        if (!$held && in_array($status, ['expired', 'cancelled'], true) && $cancelled
            && $assoc['status'] !== 'partially_paid' && $native !== OrderTransactionStates::STATE_PARTIALLY_PAID) {
            // A closed Payment of an order Shopware cancelled needs nothing more, while for an order
            // still open the merchant decides (manual review). The marker below holds any later funds.
            $outcome = 'synchronized';
        } else {
            $outcome = $held ? 'manual_review'
                : $this->transition($txId, $status, $native, $context);
        }
        if ($paidClaimed) {
            $nativeAfter = $this->nativeState($txId, $orderId);
            $settlementState = !$held && $nativeAfter === OrderTransactionStates::STATE_PAID
                ? 'paid' : 'review';
            $this->finishClaim($assocId, $settlementState);
        }
        if (!$resume) {
            $this->saveStatus($assocId, $status, $version);
        }
        return $outcome;
    }

    private function saveStatus(string $assocId, string $status, int $version): void
    {
        $this->db->executeStatement('UPDATE `tly_pay_payment` SET `status` = ?, '
            . '`status_version` = ?, `updated_at` = ? WHERE `id` = ?', [
                $status, $version, gmdate('Y-m-d H:i:s'), Uuid::fromHexToBytes($assocId),
            ]);
        if (in_array($status, ['overpaid', 'review_required', 'expired', 'cancelled'], true)) {
            $this->db->executeStatement('UPDATE `tly_pay_payment` SET '
                . '`exception_markers` = JSON_SET(COALESCE(`exception_markers`, JSON_OBJECT()), '
                . '?, true), `updated_at` = ? WHERE `id` = ?', [
                    '$.' . $status, gmdate('Y-m-d H:i:s'), Uuid::fromHexToBytes($assocId),
                ]);
        }
    }

    private function finishClaim(string $assocId, string $settlementState): void
    {
        if ($this->db->executeStatement('UPDATE `tly_pay_payment` SET `settlement_state` = ? '
            . 'WHERE `id` = ? AND `settlement_state` = ?', [
                $settlementState, Uuid::fromHexToBytes($assocId), 'settling',
            ]) !== 1) {
            throw new RuntimeException('Shopware paid settlement claim changed');
        }
    }

    private function nativeState(string $txId, string $orderId): ?string
    {
        $native = $this->db->fetchOne('SELECT `state_machine_state`.`technical_name` '
            . 'FROM `order_transaction` INNER JOIN `state_machine_state` '
            . 'ON `order_transaction`.`state_id` = `state_machine_state`.`id` '
            . 'WHERE `order_transaction`.`id` = ? AND `order_transaction`.`version_id` = ? '
            . 'AND `order_transaction`.`order_id` = ? '
            . 'AND `order_transaction`.`order_version_id` = ?', [
                Uuid::fromHexToBytes($txId), Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
                Uuid::fromHexToBytes($orderId), Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
            ]);
        return is_string($native) ? $native : null;
    }

    /** An edited order or funds on another attempt need a merchant decision. */
    private function orderMatches(array $intent): bool
    {
        $row = $this->db->fetchAssociative("SELECT JSON_EXTRACT(o.`price`, '$.totalPrice') AS `total`, "
            . "JSON_EXTRACT(t.`amount`, '$.totalPrice') AS `amount`, "
            . '(SELECT c.`iso_code` FROM `currency` c WHERE c.`id` = o.`currency_id`) AS `iso_code` '
            . 'FROM `order` o '
            . 'INNER JOIN `order_transaction` t ON t.`order_id` = o.`id` AND t.`order_version_id` = o.`version_id` '
            . 'WHERE o.`id` = ? AND o.`version_id` = ? AND t.`id` = ? AND t.`version_id` = ? '
            . 'AND NOT EXISTS (SELECT 1 FROM `tly_pay_payment` p WHERE p.`order_id` = o.`id` '
            . 'AND p.`order_version_id` = o.`version_id` AND p.`id` <> ? '
            . "AND p.`status` IN ('paid', 'overpaid', 'partially_paid', 'review_required')) FOR UPDATE", [
                Uuid::fromHexToBytes($intent['order_id']), Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
                Uuid::fromHexToBytes($intent['order_transaction_id']), Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
                Uuid::fromHexToBytes($intent['id']),
            ]);
        return $row !== false && $row['iso_code'] === $intent['source_currency']
            && PaymentPreflight::matchesAmount($row['total'], $intent['source_decimals'], $intent['source_amount'])
            && PaymentPreflight::matchesAmount($row['amount'], $intent['source_decimals'], $intent['source_amount']);
    }

    private function orderCancelled(string $orderId): bool
    {
        return $this->db->fetchOne('SELECT `state_machine_state`.`technical_name` '
            . 'FROM `order` INNER JOIN `state_machine_state` '
            . 'ON `order`.`state_id` = `state_machine_state`.`id` '
            . 'WHERE `order`.`id` = ? AND `order`.`version_id` = ?', [
                Uuid::fromHexToBytes($orderId), Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
            ]) === OrderStates::STATE_CANCELLED;
    }

    private function transition(string $txId, string $status, string $native,
        Context $context): string
    {
        $open = OrderTransactionStates::STATE_OPEN;
        // Unconfirmed keeps Shopware's after-order payment available while the buyer has not paid.
        $progress = OrderTransactionStates::STATE_UNCONFIRMED;
        $partial = OrderTransactionStates::STATE_PARTIALLY_PAID;
        $paid = OrderTransactionStates::STATE_PAID;
        if ($status === 'review_required') {
            return 'manual_review';
        }
        if ($status === 'open') {
            if ($native === $open) {
                $this->states->processUnconfirmed($txId, $context);
            } elseif ($native !== $progress) {
                return 'manual_review';
            }
        } elseif ($status === 'partially_paid') {
            if (in_array($native, [$open, $progress], true)) {
                $this->states->paidPartially($txId, $context);
            } elseif ($native !== $partial) {
                return 'manual_review';
            }
        } elseif (in_array($status, ['paid', 'overpaid'], true)) {
            if (in_array($native, [$open, $progress, $partial], true)) {
                $this->states->paid($txId, $context);
            } elseif ($native !== $paid) {
                return 'manual_review';
            }
        } elseif (in_array($status, ['expired', 'cancelled'], true)) {
            // Payment status alone does not prove that no funds were accepted.
            return 'manual_review';
        } else {
            throw new RuntimeException('Unknown authoritative Payment status');
        }
        return $status === 'overpaid' ? 'manual_review' : 'synchronized';
    }
}
