<?php declare(strict_types=1);

namespace TlyPay\Connection;

use InvalidArgumentException;

/** The TLY Pay Store facts a Sales Channel connection is validated against and keeps. */
final readonly class StoreView
{
    /** @param list<array{symbol: string, name: string, networks: list<string>}> $paymentAssets */
    private function __construct(
        public string $storeId,
        public string $sourceCurrency,
        public int $sourceDecimals,
        public string $merchantDomain,
        public string $displayName,
        public string $status,
        public bool $paymentsReady,
        public array $paymentAssets
    ) {
    }

    /**
     * The checkout Origin of a Sales Channel domain: HTTPS on port 443 with a host name. The website
     * registered on the TLY Pay Store is optional and does not limit the domain: TLY Pay accepts any
     * HTTPS checkout origin and records it on the Payment.
     */
    public function checkoutOrigin(string $salesChannelUrl): string
    {
        $url = parse_url($salesChannelUrl);
        $host = is_array($url) && is_string($url['host'] ?? null) ? strtolower(rtrim($url['host'], '.')) : '';
        if (!is_array($url) || ($url['scheme'] ?? null) !== 'https'
            || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
            || isset($url['user']) || isset($url['pass'])
            || isset($url['query']) || isset($url['fragment'])
            || (isset($url['port']) && $url['port'] !== 443)) {
            throw new ConnectionError('https_required');
        }
        return 'https://' . $host;
    }

    /** The Store fields as the Sales Channel binding stores them. @return array<string, mixed> */
    public function toBinding(): array
    {
        return [
            'store_id' => $this->storeId,
            'display_name' => $this->displayName,
            'store_status' => $this->status,
            'source_currency' => $this->sourceCurrency,
            'source_decimals' => $this->sourceDecimals,
            'merchant_domain' => $this->merchantDomain,
            'payments_ready' => $this->paymentsReady,
            'payment_assets' => $this->paymentAssets,
        ];
    }

    /**
     * The saved Store of a connection for checkout: its currency must be the Sales Channel currency,
     * because new Payments are created in the Store's current currency.
     *
     * @param array<string, mixed> $binding
     */
    public static function fromBinding(array $binding, string $salesChannelUrl, string $currency): self
    {
        $store = self::bound($binding, $salesChannelUrl);
        if ($store->sourceCurrency !== $currency) {
            throw new InvalidArgumentException('Stored Store is not ready for this Sales Channel');
        }
        return $store;
    }

    /**
     * The saved Store of a connection whatever the Sales Channel currency is now. TLY Pay lets a Store
     * change its pricing currency, and every Payment keeps the currency it was created with, so the
     * Webhook and the Payment authority check a Payment against its frozen intent, not against the
     * current Store or Sales Channel currency.
     *
     * @param array<string, mixed> $binding
     */
    public static function bound(array $binding, string $salesChannelUrl): self
    {
        $storeId = $binding['store_id'] ?? null;
        $sourceCurrency = $binding['source_currency'] ?? null;
        $sourceDecimals = $binding['source_decimals'] ?? null;
        $merchantDomain = $binding['merchant_domain'] ?? null;
        $assets = self::normalizePaymentAssets($binding['payment_assets'] ?? []);
        if (!is_string($storeId) || preg_match('/\As[0-9a-z]{16}t\z/D', $storeId) !== 1
            || !is_string($sourceCurrency)
            || preg_match('/\A[A-Z]{3}\z/D', $sourceCurrency) !== 1
            || !is_int($sourceDecimals) || $sourceDecimals < 0 || $sourceDecimals > 18
            || !is_string($merchantDomain) || ($merchantDomain !== '' && !self::validDomain($merchantDomain))
            || !is_string($binding['display_name'] ?? '') || !is_string($binding['store_status'] ?? 'active')
            || !is_bool($binding['payments_ready'] ?? true) || $assets === null) {
            throw new InvalidArgumentException('Stored Store is not ready for this Sales Channel');
        }
        $store = new self($storeId, $sourceCurrency, $sourceDecimals, $merchantDomain,
            $binding['display_name'] ?? '', $binding['store_status'] ?? 'active',
            $binding['payments_ready'] ?? true, $assets);
        $store->checkoutOrigin($salesChannelUrl);
        return $store;
    }

    /**
     * The saved Store of a connection priced like an existing Payment intent of that Store. Reopening a
     * creating or bound Payment replays or reads it in the currency and precision it was created in,
     * whatever the Store's pricing currency is now; an intent of another Store is refused.
     *
     * @param array<string, mixed> $binding
     * @param array<string, mixed> $intent A stored intent (`tly_store_id`, `source_currency`, `source_decimals`).
     */
    public static function forIntent(array $binding, string $salesChannelUrl, array $intent): self
    {
        $store = self::bound($binding, $salesChannelUrl);
        $currency = $intent['source_currency'] ?? null;
        $decimals = $intent['source_decimals'] ?? null;
        if (($intent['tly_store_id'] ?? null) !== $store->storeId
            || !is_string($currency) || preg_match('/\A[A-Z]{3}\z/D', $currency) !== 1
            || !is_int($decimals) || $decimals < 0 || $decimals > 18) {
            throw new InvalidArgumentException('Payment intent belongs to another TLY Pay store');
        }
        return new self($store->storeId, $currency, $decimals, $store->merchantDomain, $store->displayName,
            $store->status, $store->paymentsReady, $store->paymentAssets);
    }

    /**
     * Validates the required `GET /v1/store` fields with the connection feedback codes; fields added
     * by a later release are ignored. The Store must be active and priced in the fiat currency of the
     * Sales Channel domain. Its website (`merchant_site_registrable_domain`, null until set, kept as
     * the empty domain) is kept with the Store facts and restricts no Sales Channel domain.
     *
     * @param array<string, mixed> $view
     */
    public static function forSalesChannel(array $view, string $salesChannelUrl, string $currency): self
    {
        $source = is_array($view['primary_source'] ?? null) ? $view['primary_source'] : [];
        $assets = self::normalizePaymentAssets($view['payment_assets'] ?? null);
        if (!self::hasFields($view, [
            'store_id', 'display_name', 'primary_source', 'merchant_site_registrable_domain', 'status',
            'payments_ready', 'payment_assets',
        ]) || !is_string($view['store_id'])
            || preg_match('/\As[0-9a-z]{16}t\z/D', $view['store_id']) !== 1
            || !is_string($view['display_name']) || $view['display_name'] === ''
            || !is_string($view['status'])
            || !is_bool($view['payments_ready']) || $assets === null
            || !self::hasFields($source, ['kind', 'ref', 'decimals'])
            || !is_string($source['kind']) || !is_string($source['ref'])
            || !is_int($source['decimals']) || $source['decimals'] < 0 || $source['decimals'] > 18
            || ($view['merchant_site_registrable_domain'] !== null
                && !is_string($view['merchant_site_registrable_domain']))) {
            throw new ConnectionError('invalid_store_context');
        }
        if ($view['status'] !== 'active') {
            throw new ConnectionError('store_inactive');
        }
        if ($source['kind'] !== 'fiat') {
            throw new ConnectionError('fiat_required');
        }
        if (preg_match('/\A[A-Z]{3}\z/D', $currency) !== 1 || $source['ref'] !== $currency) {
            throw new ConnectionError('currency_mismatch');
        }
        $domain = '';
        if ($view['merchant_site_registrable_domain'] !== null) {
            $domain = strtolower(rtrim($view['merchant_site_registrable_domain'], '.'));
            if (!self::validDomain($domain)) {
                throw new ConnectionError('invalid_store_context');
            }
        }
        $store = new self($view['store_id'], $currency, $source['decimals'], $domain,
            $view['display_name'], 'active', $view['payments_ready'], $assets);
        $store->checkoutOrigin($salesChannelUrl);
        return $store;
    }

    /**
     * The exact `payment_assets` list of the Store Contract, or null when its shape is wrong. Every
     * entry needs a non-empty `symbol`, a `name` and a `networks` list of strings; an empty list means
     * no asset is payable yet.
     *
     * @return list<array{symbol: string, name: string, networks: list<string>}>|null
     */
    public static function normalizePaymentAssets(mixed $value): ?array
    {
        if (!is_array($value) || !array_is_list($value)) {
            return null;
        }
        $assets = [];
        foreach ($value as $asset) {
            if (!is_array($asset) || !is_string($asset['symbol'] ?? null) || $asset['symbol'] === ''
                || strlen($asset['symbol']) > 32 || !is_string($asset['name'] ?? null)
                || !is_array($asset['networks'] ?? null) || !array_is_list($asset['networks'])) {
                return null;
            }
            foreach ($asset['networks'] as $network) {
                if (!is_string($network)) {
                    return null;
                }
            }
            $assets[] = ['symbol' => $asset['symbol'], 'name' => $asset['name'], 'networks' => $asset['networks']];
        }
        return $assets;
    }

    /** A set merchant site domain: a dotted host name, not an IP address. */
    private static function validDomain(string $domain): bool
    {
        return str_contains($domain, '.')
            && filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false
            && filter_var($domain, FILTER_VALIDATE_IP) === false;
    }

    /** @param array<mixed> $value @param list<string> $fields */
    private static function hasFields(array $value, array $fields): bool
    {
        return !array_is_list($value) && array_diff($fields, array_keys($value)) === [];
    }
}
