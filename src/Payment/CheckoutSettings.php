<?php declare(strict_types=1);

namespace TlyPay\Payment;

use InvalidArgumentException;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use TlyPay\Checkout\CheckoutIcons;

/**
 * The checkout settings of a Sales Channel. Mode: `embedded` (default) opens the payment window on the
 * checkout page, `hosted` sends the customer to the TLY Pay payment page; an intent keeps the mode it
 * was created with. Appearance of the payment method row: the icon marks the merchant selected and
 * whether the coin names are shown under the title. The title itself is the native name of the payment
 * method (Settings > Payment methods), not a setting of the plugin.
 */
final readonly class CheckoutSettings
{
    public const KEY = 'TlyPay.settings.checkoutMode';
    public const ICONS_KEY = 'TlyPay.settings.checkoutIcons';
    public const COIN_NAMES_KEY = 'TlyPay.settings.checkoutCoinNames';
    public const ICONS_SYNCED = 'checkout_icons_synced';
    public const EMBEDDED = 'embedded';
    public const HOSTED = 'hosted';
    public const MODES = [self::EMBEDDED, self::HOSTED];

    public function __construct(private SystemConfigService $config)
    {
    }

    public function mode(string $salesChannelId): string
    {
        $mode = $this->config->get(self::KEY, $salesChannelId);
        return in_array($mode, self::MODES, true) ? $mode : self::EMBEDDED;
    }

    public function setMode(string $salesChannelId, string $mode): void
    {
        if (!Uuid::isValid($salesChannelId) || !in_array($mode, self::MODES, true)) {
            throw new InvalidArgumentException('checkout_mode_invalid');
        }
        $this->config->set(self::KEY, $mode, $salesChannelId);
    }

    /**
     * The checkout icon marks of a Sales Channel: the saved list, which may be empty, or every mark the
     * Store accepts while none was saved.
     *
     * @param list<array{symbol: string, name: string, networks: list<string>}> $assets Payable assets of the Store.
     * @return list<string>
     */
    public function icons(string $salesChannelId, array $assets): array
    {
        return CheckoutIcons::selection(
            CheckoutIcons::decode($this->config->get(self::ICONS_KEY, $salesChannelId)), $assets);
    }

    /**
     * Saves the sanitized selection, which replaces the earlier one exactly and may name marks the Store
     * does not accept now. The list is a JSON string because Shopware's config loader lets an empty
     * Sales Channel value fall back to the value of all Sales Channels, which would turn an explicit
     * empty selection into another selection.
     *
     * @param array<mixed> $marks
     * @return list<string>
     */
    public function setIcons(string $salesChannelId, array $marks): array
    {
        if (!Uuid::isValid($salesChannelId)) {
            throw new InvalidArgumentException('checkout_icons_invalid');
        }
        $clean = CheckoutIcons::sanitize($marks);
        $this->config->set(self::ICONS_KEY, json_encode($clean, JSON_THROW_ON_ERROR), $salesChannelId);
        return $clean;
    }

    /** Whether checkout names the coins under the title; off unless saved on. */
    public function coinNames(string $salesChannelId): bool
    {
        return $this->config->get(self::COIN_NAMES_KEY, $salesChannelId) === true;
    }

    public function setCoinNames(string $salesChannelId, bool $shown): void
    {
        if (!Uuid::isValid($salesChannelId)) {
            throw new InvalidArgumentException('checkout_coin_names_invalid');
        }
        $this->config->set(self::COIN_NAMES_KEY, $shown, $salesChannelId);
    }

    /**
     * "Sync with TLY Pay store": saves the marks the Store accepts now as the selection and returns
     * `checkout_icons_synced`. `$status` is the connection view read after the connection check ran;
     * without a connection or with a failed check its result code is returned and the selection stays.
     * The coin names switch is not changed.
     *
     * @param array<string, mixed> $status
     */
    public function syncIcons(string $salesChannelId, array $status): string
    {
        if (($status['connected'] ?? false) !== true) {
            return 'api_key_required';
        }
        $code = $status['last_err'] ?? '';
        if ($code !== '') {
            return is_string($code) ? $code : 'connection_invalid';
        }
        $assets = $status['payment_assets'] ?? [];
        $this->setIcons($salesChannelId, CheckoutIcons::accepted(is_array($assets) ? $assets : []));
        return self::ICONS_SYNCED;
    }
}
