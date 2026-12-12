<?php declare(strict_types=1);

namespace TlyPay\Webhook;

use DomainException;
use InvalidArgumentException;
use JsonException;

/**
 * Verifies exact signed bytes, then the payment.updated fields that decide ownership. The Payment
 * business fields are validated by `payment()` once the Event is known to belong to this shop, so a
 * foreign Event of the same Store is acknowledged whatever its source. Other fields are ignored.
 * `authenticate()` returns the Secret that verified the request, which signs the answer to TLY Pay's
 * connection check (`ping()`).
 */
final class SignedEvent
{
    public const MAX_BODY_BYTES = 65536;
    public const PAYMENT_UPDATED = 'payment.updated';
    public const ENDPOINT_PING = 'endpoint.ping';

    /** @param list<string> $secrets @return array<string, mixed> */
    public static function verify(string $body, string $headerId, string $timestamp, string $signature,
        array $secrets, int $nowSecs, int $toleranceSecs): array
    {
        self::authenticate($body, $headerId, $timestamp, $signature, $secrets, $nowSecs, $toleranceSecs);
        return self::parse($body, $headerId);
    }

    /**
     * Checks the headers, the timestamp tolerance and the HMAC over the exact body with the active
     * and the pending Secret, before anything is parsed.
     *
     * @param list<string> $secrets
     * @return string The Secret that verified the request.
     */
    public static function authenticate(string $body, string $headerId, string $timestamp,
        string $signature, array $secrets, int $nowSecs, int $toleranceSecs): string
    {
        if ($body === '' || strlen($body) > self::MAX_BODY_BYTES
            || preg_match('/\Ae[a-z0-9]{20}v\z/D', $headerId) !== 1
            || preg_match('/\A[1-9][0-9]*\z/D', $timestamp) !== 1
            || (string) (int) $timestamp !== $timestamp
            || $nowSecs < 1 || $toleranceSecs < 1
            || abs($nowSecs - (int) $timestamp) > $toleranceSecs
            || preg_match('/\Av1=[0-9a-f]{64}\z/D', $signature) !== 1
            || count($secrets) < 1 || count($secrets) > 2) {
            throw new InvalidArgumentException('Invalid Webhook request');
        }
        $matched = null;
        foreach ($secrets as $secret) {
            if (preg_match('/\Awhsec_[A-Za-z0-9_-]{26,250}\z/D', $secret) !== 1) {
                throw new InvalidArgumentException('Invalid Webhook Secret');
            }
            $expected = 'v1=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
            if (hash_equals($expected, $signature) && $matched === null) {
                $matched = $secret;
            }
        }
        if (count(array_unique($secrets)) !== count($secrets)) {
            throw new InvalidArgumentException('Duplicate Webhook Secret');
        }
        if ($matched === null) {
            throw new InvalidArgumentException('Invalid Webhook signature');
        }
        return $matched;
    }

    /** The event type of verified bytes, or null when the body names none. */
    public static function type(string $body): ?string
    {
        try {
            $event = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        return is_array($event) && is_string($event['event_type'] ?? null) ? $event['event_type'] : null;
    }

    /**
     * Validates a verified `endpoint.ping` and returns the Webhook Endpoint it names. A malformed
     * check or another Event ID throws a DomainException, answered with a permanent 400.
     */
    public static function ping(string $body, string $headerId): string
    {
        try {
            $event = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new DomainException('Invalid connection check', 0, $e);
        }
        if (!is_array($event)
            || !self::fields($event, ['schema_version', 'event_id', 'event_type', 'occurred_at', 'data'])
            || $event['schema_version'] !== '1' || $event['event_type'] !== self::ENDPOINT_PING
            || !self::time($event['occurred_at']) || !is_array($event['data'])
            || !is_string($event['data']['webhook_endpoint_id'] ?? null)) {
            throw new DomainException('Invalid connection check');
        }
        if ($event['event_id'] !== $headerId) {
            throw new DomainException('Connection check Event ID differs from its header');
        }
        return $event['data']['webhook_endpoint_id'];
    }

    /** Parses the ownership fields of verified payment.updated bytes. @return array<string, mixed> */
    public static function parse(string $body, string $headerId): array
    {
        try {
            $event = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('Invalid Webhook JSON', 0, $e);
        }
        if (!is_array($event) || !self::fields($event, ['schema_version', 'event_id', 'event_type', 'data'])
            || $event['schema_version'] !== '1' || $event['event_id'] !== $headerId
            || $event['event_type'] !== self::PAYMENT_UPDATED
            || !is_array($event['data']) || !self::fields($event['data'], ['payment_id', 'status_version'])
            || !is_string($event['data']['payment_id'])
            || preg_match('/\Ac[a-z0-9]{20}o\z/D', $event['data']['payment_id']) !== 1
            || !is_int($event['data']['status_version']) || $event['data']['status_version'] < 1
            || !self::clientRef($event['data']['client_ref'] ?? null)) {
            throw new InvalidArgumentException('Invalid Webhook Event');
        }
        return $event;
    }

    /**
     * Validates the Payment business fields of a verified Event that belongs to this shop. Invalid
     * fields throw a DomainException, which the callback answers with a permanent 400.
     * @param array<string, mixed> $event
     */
    public static function payment(array $event): void
    {
        $data = $event['data'] ?? null;
        if (!self::time($event['occurred_at'] ?? null) || !is_array($data)
            || !self::fields($data, [
                'order_ref', 'status', 'source_amount', 'created_at', 'payment_expires_at', 'updated_at',
            ])
            || ($data['order_ref'] !== null && !is_string($data['order_ref']))
            || !in_array($data['status'], [
                'open', 'partially_paid', 'paid', 'overpaid', 'expired', 'cancelled', 'review_required',
            ], true)
            || !is_array($data['source_amount'])
            || !self::fields($data['source_amount'], ['kind', 'currency', 'amount_raw', 'decimals'])
            || $data['source_amount']['kind'] !== 'fiat'
            || !is_string($data['source_amount']['currency'])
            || preg_match('/\A[A-Z]{3}\z/D', $data['source_amount']['currency']) !== 1
            || !is_string($data['source_amount']['amount_raw'])
            || preg_match('/\A[1-9][0-9]{0,77}\z/D', $data['source_amount']['amount_raw']) !== 1
            || !is_int($data['source_amount']['decimals'])
            || $data['source_amount']['decimals'] < 0 || $data['source_amount']['decimals'] > 18
            || !self::time($data['created_at']) || !self::time($data['payment_expires_at'])
            || !self::time($data['updated_at'])) {
            throw new DomainException('Invalid Webhook Payment data');
        }
    }

    /** @param array<mixed> $value @param list<string> $required */
    private static function fields(array $value, array $required): bool
    {
        return !array_is_list($value) && array_diff($required, array_keys($value)) === [];
    }

    /** Older Events omit `client_ref`; a Payment created without one carries null. */
    private static function clientRef(mixed $value): bool
    {
        return $value === null
            || (is_string($value) && preg_match('/\A[a-z]{2}_[0-9a-z]{20}\z/D', $value) === 1);
    }

    private static function time(mixed $value): bool
    {
        if (!is_string($value) || preg_match(
            '/\A(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(?:\.\d+)?(?:Z|([+-])(\d{2}):(\d{2}))\z/D',
            $value, $parts
        ) !== 1) {
            return false;
        }
        return checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
            && (int) $parts[4] <= 23 && (int) $parts[5] <= 59 && (int) $parts[6] <= 59
            && (!isset($parts[8]) || ((int) $parts[8] <= 23 && (int) $parts[9] <= 59));
    }
}
