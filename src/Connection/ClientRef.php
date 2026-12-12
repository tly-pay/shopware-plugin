<?php declare(strict_types=1);

namespace TlyPay\Connection;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use JsonException;
use RuntimeException;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Owns this installation's Payment `client_ref`. It lives in its own global setting, apart from every
 * Sales Channel binding, so reconnecting keeps ownership of earlier Payments.
 */
final readonly class ClientRef
{
    public const KEY = 'TlyPay.installation.clientRef';
    private const ALPHABET = '0123456789abcdefghijklmnopqrstuvwxyz';

    public function __construct(private Connection $db)
    {
    }

    public static function valid(string $value): bool
    {
        return preg_match('/\Asw_[0-9a-z]{20}\z/D', $value) === 1;
    }

    public function current(): ?string
    {
        $rows = $this->db->fetchFirstColumn('SELECT `configuration_value` FROM `system_config` '
            . 'WHERE `configuration_key` = ? AND `sales_channel_id` IS NULL', [self::KEY]);
        if ($rows === []) {
            return null;
        }
        try {
            $value = count($rows) === 1 && is_string($rows[0])
                ? json_decode($rows[0], true, 2, JSON_THROW_ON_ERROR) : null;
        } catch (JsonException) {
            $value = null;
        }
        if (!is_array($value) || array_keys($value) !== ['_value'] || !is_string($value['_value'])
            || !self::valid($value['_value'])) {
            throw new RuntimeException('Stored TLY Pay client_ref is invalid');
        }
        return $value['_value'];
    }

    /** Generates the value once; a concurrent first write loses on the fixed row ID and reads the winner. */
    public function ensure(): string
    {
        $current = $this->current();
        if ($current !== null) {
            return $current;
        }
        $value = 'sw_';
        for ($i = 0; $i < 20; ++$i) {
            $value .= self::ALPHABET[random_int(0, 35)];
        }
        try {
            $this->db->insert('system_config', [
                'id' => Uuid::fromHexToBytes(Uuid::fromStringToHex(self::KEY)),
                'configuration_key' => self::KEY,
                'configuration_value' => json_encode(['_value' => $value], JSON_THROW_ON_ERROR),
                'sales_channel_id' => null,
                'created_at' => gmdate('Y-m-d H:i:s.v'),
            ]);
        } catch (UniqueConstraintViolationException) {
            // Another request generated it first.
        }
        return $this->current() ?? throw new RuntimeException('TLY Pay client_ref could not be saved');
    }
}
