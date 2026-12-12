<?php declare(strict_types=1);

namespace TlyPay\Webhook;

/** The exact `200` body and `X-TLY-Webhook-Ack` value of one answered connection check. */
final readonly class ConnectionCheckAnswer
{
    public function __construct(public string $body, public string $ack)
    {
    }
}
