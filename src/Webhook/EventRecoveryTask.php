<?php declare(strict_types=1);

namespace TlyPay\Webhook;

use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTask;

/** Resends durable pending Events whose first queue dispatch was lost. */
final class EventRecoveryTask extends ScheduledTask
{
    public static function getTaskName(): string
    {
        return 'tly_pay.event_recovery';
    }

    public static function getDefaultInterval(): int
    {
        return self::MINUTELY;
    }

    public static function shouldRescheduleOnFailure(): bool
    {
        return true;
    }
}
