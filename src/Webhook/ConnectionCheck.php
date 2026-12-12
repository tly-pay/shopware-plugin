<?php declare(strict_types=1);

namespace TlyPay\Webhook;

use Doctrine\DBAL\Connection;
use JsonException;
use TlyPay\Payment\TlyPaymentHandler;

/**
 * Answers TLY Pay's signed connection check (`endpoint.ping`), which TLY Pay sends once to the
 * Sales Channel Webhook when a connection is established. The answer reports this plugin, the
 * Shopware version and whether the Crypto payment method is active, and carries an acknowledgment
 * signed with the Secret that verified the request, which proves that this plugin, not a cache or a
 * security page, answered. Nothing is stored and the Event Inbox is not touched.
 */
final readonly class ConnectionCheck
{
    public const ACK_HEADER = 'X-TLY-Webhook-Ack';
    /** The `shopware` id of the platform connection registry. */
    public const PLATFORM = 'shopware';

    public function __construct(private Connection $db, private string $platformVersion)
    {
    }

    /** The exact answer to a verified check of `$eventId`, signed with the verifying `$secret`. */
    public function answer(string $eventId, string $timestamp, string $secret): ConnectionCheckAnswer
    {
        $body = self::body($eventId, self::pluginVersion(), $this->platformVersion, $this->gatewayEnabled());
        return new ConnectionCheckAnswer($body, self::ack($secret, $timestamp, $eventId, $body));
    }

    /** `{"event_id","platform","plugin_version","platform_version","gateway_enabled"}`, in this order. */
    public static function body(string $eventId, string $pluginVersion, string $platformVersion,
        bool $gatewayEnabled): string
    {
        return json_encode([
            'event_id' => $eventId,
            'platform' => self::PLATFORM,
            'plugin_version' => $pluginVersion,
            'platform_version' => $platformVersion,
            'gateway_enabled' => $gatewayEnabled,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * `v1=` and the lowercase hex HMAC-SHA256 over `<request timestamp>.<event id>.<exact answer body>`,
     * keyed with the Secret that verified the request.
     */
    public static function ack(string $secret, string $timestamp, string $eventId, string $body): string
    {
        return 'v1=' . hash_hmac('sha256', $timestamp . '.' . $eventId . '.' . $body, $secret);
    }

    /** The version of the installed plugin files, from their `composer.json`; empty when unreadable. */
    public static function pluginVersion(): string
    {
        $file = dirname(__DIR__, 2) . '/composer.json';
        $raw = is_file($file) ? file_get_contents($file) : false;
        try {
            $manifest = is_string($raw) ? json_decode($raw, true, 8, JSON_THROW_ON_ERROR) : null;
        } catch (JsonException) {
            $manifest = null;
        }
        return is_array($manifest) && is_string($manifest['version'] ?? null) ? $manifest['version'] : '';
    }

    /** The native switch of the Crypto payment method (Settings > Payment methods > Active). */
    private function gatewayEnabled(): bool
    {
        $active = $this->db->fetchOne('SELECT `active` FROM `payment_method` WHERE `handler_identifier` = ?',
            [TlyPaymentHandler::class]);
        return $active !== false && $active !== null && (int) $active === 1;
    }
}
