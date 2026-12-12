<?php declare(strict_types=1);

namespace TlyPay\Webhook;

use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use Throwable;
use RuntimeException;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Messenger\MessageBusInterface;

/** Throttles queue redispatch and closes exhausted Events for manual review. */
final readonly class EventRecovery
{
    public function __construct(private Connection $db, private MessageBusInterface $bus,
        private int $batchSize, private int $retrySecs, private int $maxAttempts)
    {
        if ($batchSize < 1 || $batchSize > 100 || $retrySecs < 60 || $retrySecs > 3600
            || $maxAttempts < 1 || $maxAttempts > 100) {
            throw new InvalidArgumentException('Invalid Shopware Event recovery limits');
        }
    }

    public function run(): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $next = gmdate('Y-m-d H:i:s', time() + $this->retrySecs);
        $rows = $this->db->fetchAllAssociative('SELECT LOWER(HEX(`id`)) AS `id`, `retry_count` '
            . 'FROM `tly_pay_event` '
            . 'WHERE `outcome` = ? AND (`next_retry_at` IS NULL OR `next_retry_at` <= ?) '
            . 'ORDER BY `created_at`, `id` LIMIT ' . $this->batchSize, ['pending', $now]);
        $failure = null;
        foreach ($rows as $row) {
            $id = $row['id'] ?? null;
            $attempts = filter_var($row['retry_count'] ?? null, FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 0]]);
            if (!is_string($id) || !Uuid::isValid($id) || $attempts === false) {
                throw new RuntimeException('Stored Webhook inbox ID is invalid');
            }
            if ($attempts >= $this->maxAttempts) {
                $this->db->executeStatement('UPDATE `tly_pay_event` SET `outcome` = ?, '
                    . '`diag_code` = ?, `next_retry_at` = NULL, `updated_at` = ? '
                    . 'WHERE `id` = ? AND `outcome` = ? AND `retry_count` = ? '
                    . 'AND (`next_retry_at` IS NULL OR `next_retry_at` <= ?)', [
                        'manual_review', 'retry_exhausted', $now,
                        Uuid::fromHexToBytes($id), 'pending', $attempts, $now,
                    ]);
                continue;
            }
            $claimed = $this->db->executeStatement('UPDATE `tly_pay_event` SET `next_retry_at` = ?, '
                . '`retry_count` = `retry_count` + 1, `diag_code` = NULL, `updated_at` = ? '
                . 'WHERE `id` = ? AND `outcome` = ? AND `retry_count` = ? '
                . 'AND (`next_retry_at` IS NULL OR `next_retry_at` <= ?)', [
                    $next, $now, Uuid::fromHexToBytes($id), 'pending', $attempts, $now,
                ]);
            if ($claimed === 1) {
                try {
                    $this->bus->dispatch(new EventReconcileMessage($id));
                } catch (Throwable $err) {
                    $failure ??= $err;
                }
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }
}
