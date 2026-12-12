<?php declare(strict_types=1);

namespace TlyPay\Payment;

use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use RuntimeException;
use Shopware\Core\Framework\Uuid\Uuid;

/** Issues one short-lived bearer token for the exact Sales Channel Payment. */
final readonly class LaunchTokenRepository
{
    public function __construct(private Connection $db, private int $ttlSecs)
    {
        if ($ttlSecs < 60 || $ttlSecs > 3600) {
            throw new InvalidArgumentException('Invalid Shopware launch token lifetime');
        }
    }

    public function issue(string $salesChannelId, string $txId,
        string $txVersionId, string $paymentId): string
    {
        if (!Uuid::isValid($salesChannelId) || !Uuid::isValid($txId)
            || !Uuid::isValid($txVersionId)
            || preg_match('/\Ac[a-z0-9]{20}o\z/D', $paymentId) !== 1) {
            throw new InvalidArgumentException('Invalid Shopware Widget launch request');
        }
        $token = bin2hex(random_bytes(32));
        $hash = hash('sha256', $token);
        $expires = gmdate('Y-m-d H:i:s', time() + $this->ttlSecs);
        $changed = $this->db->executeStatement('UPDATE `tly_pay_payment` SET '
            . '`launch_token_hash` = ?, `launch_expires_at` = ?, `updated_at` = ? '
            . 'WHERE `sales_channel_id` = ? AND `order_transaction_id` = ? '
            . 'AND `order_transaction_version_id` = ? AND `payment_id` = ? '
            . 'AND (`status` IS NULL OR `status` IN (?, ?))', [
                $hash, $expires, gmdate('Y-m-d H:i:s'),
                Uuid::fromHexToBytes($salesChannelId), Uuid::fromHexToBytes($txId),
                Uuid::fromHexToBytes($txVersionId), $paymentId,
                'open', 'partially_paid',
            ]);
        if ($changed !== 1 || $this->resolve($salesChannelId, $token) !== $paymentId) {
            throw new RuntimeException('Shopware Widget launch token could not be saved');
        }
        return $token;
    }

    public function resolve(string $salesChannelId, string $token): string
    {
        if (!Uuid::isValid($salesChannelId)
            || preg_match('/\A[0-9a-f]{64}\z/D', $token) !== 1) {
            throw new InvalidArgumentException('Invalid Shopware Widget launch token');
        }
        $matches = $this->db->fetchFirstColumn('SELECT `payment_id` FROM `tly_pay_payment` '
            . 'WHERE `sales_channel_id` = ? AND `launch_token_hash` = ? '
            . 'AND `launch_expires_at` > ? '
            . 'AND (`status` IS NULL OR `status` IN (?, ?)) LIMIT 2', [
                Uuid::fromHexToBytes($salesChannelId), hash('sha256', $token),
                gmdate('Y-m-d H:i:s'), 'open', 'partially_paid',
            ]);
        if (count($matches) !== 1 || !is_string($matches[0])
            || preg_match('/\Ac[a-z0-9]{20}o\z/D', $matches[0]) !== 1) {
            throw new RuntimeException('Shopware Widget launch token is unavailable');
        }
        return $matches[0];
    }
}
