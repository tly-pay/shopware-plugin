<?php declare(strict_types=1);

namespace TlyPay\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

/** Creates the Payment intent and Event tables in their complete 1.0.0 schema. */
class Migration1792175632CreatePaymentTables extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1792175632;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement(<<<'SQL'
CREATE TABLE IF NOT EXISTS `tly_pay_payment` (
    `id` BINARY(16) NOT NULL,
    `order_id` BINARY(16) NOT NULL,
    `order_version_id` BINARY(16) NOT NULL,
    `order_transaction_id` BINARY(16) NOT NULL,
    `order_transaction_version_id` BINARY(16) NOT NULL,
    `order_ref` VARCHAR(255) NOT NULL,
    `sales_channel_id` BINARY(16) NOT NULL,
    `profile_ref` VARCHAR(64) NOT NULL,
    `tly_store_id` CHAR(18) NOT NULL,
    `idempotency_key` VARCHAR(128) NOT NULL,
    `request_hash` CHAR(64) NOT NULL,
    `source_amount` VARCHAR(78) NOT NULL,
    `source_currency` CHAR(3) NOT NULL,
    `source_decimals` SMALLINT UNSIGNED NOT NULL,
    `checkout_origin` VARCHAR(512) NOT NULL,
    `return_url` VARCHAR(2048) DEFAULT NULL,
    `client_ref` VARCHAR(23) NOT NULL,
    `payment_id` VARCHAR(22) COLLATE utf8mb4_bin DEFAULT NULL,
    `creation_state` VARCHAR(16) NOT NULL DEFAULT 'creating',
    `creation_err` VARCHAR(64) DEFAULT NULL,
    `status` VARCHAR(32) DEFAULT NULL,
    `status_version` INT UNSIGNED DEFAULT NULL,
    `settlement_state` VARCHAR(16) NOT NULL DEFAULT 'idle',
    `launch_token_hash` CHAR(64) DEFAULT NULL,
    `launch_expires_at` DATETIME(3) DEFAULT NULL,
    `exception_markers` JSON DEFAULT NULL,
    `created_at` DATETIME(3) NOT NULL,
    `updated_at` DATETIME(3) DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq.tly_pay_payment.transaction` (`order_transaction_id`, `order_transaction_version_id`),
    UNIQUE KEY `uniq.tly_pay_payment.idempotency` (`idempotency_key`),
    UNIQUE KEY `uniq.tly_pay_payment.payment_id` (`payment_id`),
    KEY `idx.tly_pay_payment.order` (`order_id`, `order_version_id`),
    KEY `idx.tly_pay_payment.channel` (`sales_channel_id`),
    KEY `idx.tly_pay_payment.creation` (`creation_state`, `created_at`),
    KEY `idx.tly_pay_payment.order_ref` (`sales_channel_id`, `order_ref`),
    CONSTRAINT `fk.tly_pay_payment.order` FOREIGN KEY (`order_id`, `order_version_id`)
        REFERENCES `order` (`id`, `version_id`) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT `fk.tly_pay_payment.transaction` FOREIGN KEY (`order_transaction_id`, `order_transaction_version_id`)
        REFERENCES `order_transaction` (`id`, `version_id`) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT `fk.tly_pay_payment.channel` FOREIGN KEY (`sales_channel_id`)
        REFERENCES `sales_channel` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SQL);

        $connection->executeStatement(<<<'SQL'
CREATE TABLE IF NOT EXISTS `tly_pay_event` (
    `id` BINARY(16) NOT NULL,
    `payment_assoc_id` BINARY(16) NOT NULL,
    `event_id` VARCHAR(128) COLLATE utf8mb4_bin NOT NULL,
    `body_digest` CHAR(64) NOT NULL,
    `signed_version` INT UNSIGNED NOT NULL,
    `signed_status` VARCHAR(32) NOT NULL,
    `outcome` VARCHAR(32) NOT NULL,
    `retry_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `next_retry_at` DATETIME(3) DEFAULT NULL,
    `diag_code` VARCHAR(64) DEFAULT NULL,
    `created_at` DATETIME(3) NOT NULL,
    `updated_at` DATETIME(3) DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq.tly_pay_event.payment_event` (`payment_assoc_id`, `event_id`),
    UNIQUE KEY `uniq.tly_pay_event.event_id` (`event_id`),
    KEY `idx.tly_pay_event.retry` (`outcome`, `next_retry_at`),
    CONSTRAINT `fk.tly_pay_event.payment` FOREIGN KEY (`payment_assoc_id`)
        REFERENCES `tly_pay_payment` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SQL);
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
