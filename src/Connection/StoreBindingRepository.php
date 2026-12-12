<?php declare(strict_types=1);

namespace TlyPay\Connection;

use InvalidArgumentException;
use JsonException;
use RuntimeException;
use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigEntity;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use TlyPay\Site;

/**
 * Stores one Sales Channel connection and its pending account authorization, each sealed with the
 * Sales Channel ID. The connection holds the API Key, Webhook Endpoint and Secrets received from the
 * authorization exchange, the validated Store facts and the outcome of the latest connection check.
 * Writes run under a row lock of the Sales Channel, so a check never overwrites a connection that was
 * replaced while its API request ran.
 */
final readonly class StoreBindingRepository
{
    public const KEY = 'TlyPay.connection.store';
    public const PENDING_KEY = 'TlyPay.connection.pending';

    private const REPAIR_KEY = 'TlyPay.connection.repair';

    private const FIELDS = [
        'sales_channel_id', 'api_origin', 'api_key', 'domain_id', 'store_id', 'display_name', 'store_status',
        'source_currency', 'source_decimals', 'merchant_domain', 'payments_ready', 'payment_assets',
        'webhook_selector', 'endpoint_id', 'endpoint_url', 'webhook_secret', 'pending_webhook_secret',
        'ready', 'last_err', 'validated_at', 'next_check_at',
    ];

    public function __construct(
        private SystemConfigService $config,
        private EntityRepository $settings,
        private SecretBox $box,
        private Connection $db,
        private Site $site
    ) {
    }

    /** @return array<string, mixed>|null */
    public function get(string $salesChannelId, Context $context): ?array
    {
        $stored = $this->read(self::KEY, $salesChannelId, $context);
        if ($stored === null) {
            return null;
        }
        self::validate($stored, $salesChannelId);
        $apiOrigin = $this->site->apiOrigin();
        if ($apiOrigin === null) {
            throw new RuntimeException('TLY Pay release configuration is unavailable');
        }
        // A connection saved for the other TLY Pay site (Settings > Advanced, or a release with another
        // API Origin) is kept but not used here; connecting again replaces it.
        return $stored['api_origin'] === rtrim($apiOrigin, '/') ? $stored : null;
    }

    /**
     * Replaces the connection under the Sales Channel lock. `$change` receives the current connection
     * (or null) and returns the connection to save, or null to keep it.
     *
     * @param callable(array<string, mixed>|null): (array<string, mixed>|null) $change
     */
    public function update(string $salesChannelId, callable $change, Context $context): void
    {
        $this->db->transactional(function () use ($salesChannelId, $change, $context): void {
            $this->lockSalesChannel($salesChannelId);
            $next = $change($this->get($salesChannelId, $context));
            if ($next === null) {
                return;
            }
            $next['sales_channel_id'] = $salesChannelId;
            $next['api_origin'] = rtrim((string) $this->site->apiOrigin(), '/');
            self::validate($next, $salesChannelId);
            $this->write(self::KEY, $salesChannelId, $next);
            if ($this->get($salesChannelId, $context) !== $next) {
                throw new ConnectionError('persistence_failed');
            }
        });
    }

    public function delete(string $salesChannelId): void
    {
        $this->db->transactional(function () use ($salesChannelId): void {
            $this->lockSalesChannel($salesChannelId);
            $this->config->delete(self::KEY, $salesChannelId);
            $this->deletePending($salesChannelId);
            $this->clearRepair($salesChannelId);
        });
    }

    /** The saved key replays a lost response even when the old Secret has already been replaced. */
    public function repairKey(array $binding, Context $context): ?string
    {
        $repair = $this->read(self::REPAIR_KEY, $binding['sales_channel_id'], $context);
        if ($repair === null || $repair['endpoint'] !== $binding['endpoint_id']
            || $repair['url'] !== $binding['endpoint_url'] || $repair['origin'] !== $binding['api_origin']
            || $repair['store'] !== $binding['store_id']) {
            return null;
        }
        return $repair['key'];
    }

    /** Called under the Sales Channel lock. */
    public function startRepair(array $binding): string
    {
        $key = bin2hex(random_bytes(32));
        $this->write(self::REPAIR_KEY, $binding['sales_channel_id'], [
            'endpoint' => $binding['endpoint_id'], 'url' => $binding['endpoint_url'],
            'origin' => $binding['api_origin'], 'store' => $binding['store_id'], 'key' => $key,
        ]);
        return $key;
    }

    public function clearRepair(string $channelId): void
    {
        $this->config->delete(self::REPAIR_KEY, $channelId);
    }

    /** @return list<string> Sales Channel IDs with a saved connection. */
    public function salesChannelIds(): array
    {
        return array_values(array_filter(array_map('strval', $this->db->fetchFirstColumn(
            'SELECT LOWER(HEX(`sales_channel_id`)) FROM `system_config` WHERE `configuration_key` = ? '
                . 'AND `sales_channel_id` IS NOT NULL', [self::KEY]
        )), [Uuid::class, 'isValid']));
    }

    /** @return array<string, mixed>|null */
    public function getPending(string $salesChannelId, Context $context): ?array
    {
        $pending = $this->read(self::PENDING_KEY, $salesChannelId, $context);
        if ($pending === null) {
            return null;
        }
        if (($pending['kind'] ?? null) !== 'pending' || !is_string($pending['state_hash'] ?? null)
            || !is_string($pending['verifier'] ?? null) || !is_int($pending['expires_at'] ?? null)
            || !is_string($pending['user_id'] ?? null) || !is_string($pending['domain_id'] ?? null)
            || !is_string($pending['webhook_selector'] ?? null) || !is_string($pending['admin_url'] ?? null)
            || !is_string($pending['redirect_uri'] ?? null)
            || !(($pending['code'] ?? null) === null || is_string($pending['code']))
            || !(($pending['credentials'] ?? null) === null || is_array($pending['credentials']))) {
            throw new RuntimeException('Stored TLY Pay authorization is invalid');
        }
        return $pending;
    }

    /** @param array<string, mixed> $pending */
    public function savePending(string $salesChannelId, array $pending): void
    {
        $this->db->transactional(function () use ($salesChannelId, $pending): void {
            $this->lockSalesChannel($salesChannelId);
            $this->write(self::PENDING_KEY, $salesChannelId, ['kind' => 'pending'] + $pending);
        });
    }

    /** An in-flight exchange must never overwrite or delete a newer authorization. */
    public function replacePending(string $salesChannelId, array $expected, ?array $next, Context $context): bool
    {
        return $this->db->transactional(function () use ($salesChannelId, $expected, $next, $context): bool {
            $this->lockSalesChannel($salesChannelId);
            if ($this->getPending($salesChannelId, $context) !== $expected) {
                return false;
            }
            if ($next === null) {
                $this->deletePending($salesChannelId);
            } else {
                $this->write(self::PENDING_KEY, $salesChannelId, $next);
            }
            return true;
        });
    }

    public function deletePending(string $salesChannelId): void
    {
        $this->config->delete(self::PENDING_KEY, self::channel($salesChannelId));
    }

    /** @param array<string, mixed> $value */
    private function write(string $key, string $salesChannelId, array $value): void
    {
        $this->config->set($key, $this->box->seal($salesChannelId,
            json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)), $salesChannelId);
    }

    /** @return array<string, mixed>|null */
    private function read(string $key, string $salesChannelId, Context $context): ?array
    {
        self::channel($salesChannelId);
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('configurationKey', $key));
        $criteria->addFilter(new EqualsFilter('salesChannelId', $salesChannelId));
        $criteria->setLimit(2);
        $rows = $this->settings->search($criteria, $context)->getEntities();
        if ($rows->count() === 0) {
            return null;
        }
        $row = $rows->first();
        if ($rows->count() !== 1 || !$row instanceof SystemConfigEntity
            || $row->getSalesChannelId() !== $salesChannelId || $row->getConfigurationKey() !== $key
            || !is_string($row->getConfigurationValue())) {
            throw new RuntimeException('Stored Sales Channel connection is invalid');
        }
        try {
            $value = json_decode($this->box->open($salesChannelId, $row->getConfigurationValue()), true, 16,
                JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException('Stored Sales Channel connection is invalid', 0, $e);
        }
        if (!is_array($value) || array_is_list($value)) {
            throw new RuntimeException('Stored Sales Channel connection is invalid');
        }
        return $value;
    }

    /** @param array<string, mixed> $stored */
    private static function validate(array $stored, string $salesChannelId): void
    {
        $keys = array_keys($stored);
        $fields = self::FIELDS;
        sort($keys);
        sort($fields);
        $secret = '/\Awhsec_[A-Za-z0-9_-]{26,250}\z/D';
        if ($keys !== $fields || $stored['sales_channel_id'] !== $salesChannelId
            || !is_string($stored['api_origin']) || $stored['api_origin'] === ''
            || !is_string($stored['api_key']) || preg_match('/\A[\x21-\x7e]{1,255}\z/D', $stored['api_key']) !== 1
            || !is_string($stored['domain_id']) || !Uuid::isValid($stored['domain_id'])
            || !is_string($stored['display_name']) || !is_string($stored['store_status'])
            || !is_bool($stored['payments_ready']) || StoreView::normalizePaymentAssets($stored['payment_assets']) === null
            || !is_string($stored['webhook_selector'])
            || preg_match('/\A[0-9a-f]{32}\z/D', $stored['webhook_selector']) !== 1
            || !is_string($stored['endpoint_id']) || preg_match('/\Aw[0-9a-z]{16}e\z/D', $stored['endpoint_id']) !== 1
            || !is_string($stored['endpoint_url'])
            || !str_ends_with($stored['endpoint_url'],
                '/tly-pay/webhook/' . $salesChannelId . '/' . $stored['webhook_selector'])
            || !is_string($stored['webhook_secret']) || preg_match($secret, $stored['webhook_secret']) !== 1
            || !is_string($stored['pending_webhook_secret'])
            || ($stored['pending_webhook_secret'] !== ''
                && (preg_match($secret, $stored['pending_webhook_secret']) !== 1
                    || $stored['pending_webhook_secret'] === $stored['webhook_secret']))
            || !is_bool($stored['ready']) || !is_string($stored['last_err'])
            || preg_match('/\A[a-z0-9_]{0,64}\z/D', $stored['last_err']) !== 1
            || !is_int($stored['validated_at']) || !is_int($stored['next_check_at'])) {
            throw new RuntimeException('Stored Sales Channel connection is invalid');
        }
        try {
            StoreView::bound($stored, $stored['endpoint_url']);
        } catch (InvalidArgumentException $e) {
            throw new RuntimeException('Stored Sales Channel connection is invalid', 0, $e);
        }
    }

    private function lockSalesChannel(string $salesChannelId): void
    {
        if ($this->db->fetchOne('SELECT `id` FROM `sales_channel` WHERE `id` = ? FOR UPDATE',
            [Uuid::fromHexToBytes(self::channel($salesChannelId))]) === false) {
            throw new ConnectionError('sales_channel_invalid');
        }
    }

    private static function channel(string $salesChannelId): string
    {
        if (!Uuid::isValid($salesChannelId)) {
            throw new InvalidArgumentException('Invalid Sales Channel ID');
        }
        return $salesChannelId;
    }
}
