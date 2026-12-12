<?php declare(strict_types=1);

namespace TlyPay\Connection;

use InvalidArgumentException;
use RuntimeException;

/**
 * Protects one Sales Channel setting with AES-256-GCM. The key is derived from Shopware's own
 * `APP_SECRET` (`kernel.secret`), so no further host configuration is needed; changing that secret
 * makes saved connections unreadable and the Sales Channels must be connected again.
 */
final readonly class SecretBox
{
    private const PREFIX = 'v1:';
    private const NONCE_BYTES = 12;
    private const TAG_BYTES = 16;

    private string $key;

    public function __construct(string $encodedKey)
    {
        $key = base64_decode($encodedKey, true);
        if ($key === false || strlen($key) !== 32 || base64_encode($key) !== $encodedKey) {
            throw new InvalidArgumentException('Invalid Shopware settings encryption key');
        }
        $this->key = $key;
    }

    public static function fromKernelSecret(string $secret): self
    {
        if (strlen($secret) < 16) {
            throw new RuntimeException('Shopware kernel secret is unavailable');
        }
        return new self(base64_encode(hash('sha256', 'TlyPay.Shopware.settings.v1:' . $secret, true)));
    }

    public function seal(string $salesChannelId, string $plaintext): string
    {
        if ($plaintext === '' || strlen($plaintext) > 16384) {
            throw new InvalidArgumentException('Invalid Sales Channel setting');
        }
        $nonce = random_bytes(self::NONCE_BYTES);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA,
            $nonce, $tag, self::aad($salesChannelId), self::TAG_BYTES);
        if (!is_string($ciphertext) || strlen($tag) !== self::TAG_BYTES) {
            throw new RuntimeException('Sales Channel setting encryption failed');
        }
        return self::PREFIX . rtrim(strtr(base64_encode($nonce . $tag . $ciphertext), '+/', '-_'), '=');
    }

    public function open(string $salesChannelId, string $protected): string
    {
        if (!str_starts_with($protected, self::PREFIX)) {
            throw new RuntimeException('Protected Sales Channel setting is invalid');
        }
        $encoded = substr($protected, strlen(self::PREFIX));
        if ($encoded === '' || preg_match('/\A[A-Za-z0-9_-]+\z/D', $encoded) !== 1) {
            throw new RuntimeException('Protected Sales Channel setting is invalid');
        }
        $payload = base64_decode(strtr($encoded, '-_', '+/'), true);
        if ($payload === false || strlen($payload) <= self::NONCE_BYTES + self::TAG_BYTES
            || rtrim(strtr(base64_encode($payload), '+/', '-_'), '=') !== $encoded) {
            throw new RuntimeException('Protected Sales Channel setting is invalid');
        }
        $nonce = substr($payload, 0, self::NONCE_BYTES);
        $tag = substr($payload, self::NONCE_BYTES, self::TAG_BYTES);
        $ciphertext = substr($payload, self::NONCE_BYTES + self::TAG_BYTES);
        $plaintext = openssl_decrypt($ciphertext, 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA,
            $nonce, $tag, self::aad($salesChannelId));
        if (!is_string($plaintext) || $plaintext === '' || strlen($plaintext) > 16384) {
            throw new RuntimeException('Protected Sales Channel setting is invalid');
        }
        return $plaintext;
    }

    private static function aad(string $salesChannelId): string
    {
        if (preg_match('/\A[0-9a-f]{32}\z/D', $salesChannelId) !== 1) {
            throw new InvalidArgumentException('Invalid Sales Channel ID');
        }
        return 'TlyPay.Shopware.connection.v1:sales-channel:' . $salesChannelId;
    }
}
