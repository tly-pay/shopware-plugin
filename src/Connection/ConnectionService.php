<?php declare(strict_types=1);

namespace TlyPay\Connection;

use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Context;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Throwable;
use TlyPay\Site;

/**
 * Installs, rechecks and withdraws one Sales Channel connection.
 *
 * Install validates the exchanged credentials against `GET /v1/store` and the Webhook Endpoint, saves
 * them and synchronizes the signing Secrets (saved before they are acknowledged). The connection check
 * runs hourly and when the Administration opens the Settings tab. Only a definitive rejection
 * (credentials, Store, currency, Endpoint binding) withdraws checkout; a transient failure (408, 425,
 * 429, 5xx, timeout, network) keeps the stored readiness, records the code and schedules the next check
 * after the announced `Retry-After` (clamped to 30 s..1 h) or the packaged payment recovery delay.
 * A Store without a verified wallet (`payments_ready: false`) stays connected but hidden at checkout
 * until a later check reads it as ready.
 */
final readonly class ConnectionService
{
    private const PRICING_ERRORS = ['currency_mismatch', 'fiat_required'];
    public const CHECK_INTERVAL_SECS = 3600;
    public const MIN_EARLY_CHECK_SECS = 30;
    public const MAX_EARLY_CHECK_SECS = 3600;

    public function __construct(
        private SalesChannelScope $scope,
        private StoreBindingRepository $bindings,
        private HttpClientInterface $http,
        private LoggerInterface $logger,
        private Site $site,
        private ?int $timeoutSecs,
        private ?int $maxResponseBytes,
        private ?int $recoveryDelaySecs
    ) {
    }

    public function releaseComplete(): bool
    {
        return $this->site->apiOrigin() !== null && $this->timeoutSecs !== null && $this->maxResponseBytes !== null
            && $this->recoveryDelaySecs !== null;
    }

    public function api(string $apiKey = ''): PublicApiClient
    {
        if (!$this->releaseComplete()) {
            throw new ConnectionError('connection_unavailable');
        }
        return new PublicApiClient($this->http, (string) $this->site->apiOrigin(), $apiKey,
            (int) $this->timeoutSecs, (int) $this->maxResponseBytes);
    }

    /** The exact callback and Webhook URLs of a Sales Channel domain, as the registry requires them. @return array{callback: string, webhook: string} */
    public static function urls(string $domainUrl, string $salesChannelId, string $selector): array
    {
        $url = parse_url($domainUrl);
        if (!is_array($url) || ($url['scheme'] ?? null) !== 'https' || !is_string($url['host'] ?? null)
            || filter_var($url['host'], FILTER_VALIDATE_IP) !== false
            || filter_var($url['host'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
            || !str_contains($url['host'], '.')
            || isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment'])
            || (isset($url['port']) && $url['port'] !== 443)) {
            throw new ConnectionError('https_required');
        }
        $base = rtrim($domainUrl, '/');
        return [
            'callback' => $base . '/tly-pay/connect/return',
            'webhook' => $base . '/tly-pay/webhook/' . $salesChannelId . '/' . $selector,
        ];
    }

    /**
     * Validates and installs exchanged credentials, then synchronizes the signing Secrets.
     *
     * @param array{api_key: string, webhook_endpoint_id: string, webhook_secret: string, pending_webhook_secret: string} $credentials
     */
    public function install(string $salesChannelId, string $domainId, string $selector, array $credentials,
        Context $context): void
    {
        try {
            $selected = $this->scope->resolve($salesChannelId, $domainId, $context);
        } catch (InvalidArgumentException) {
            throw new ConnectionError('sales_channel_invalid');
        }
        $urls = self::urls($selected['url'], $salesChannelId, $selector);
        $pendingAuth = $this->bindings->getPending($salesChannelId, $context);
        $origin = $this->site->apiOrigin();
        if ($pendingAuth === null || $pendingAuth['credentials'] !== $credentials
            || $pendingAuth['redirect_uri'] !== $urls['callback'] || $pendingAuth['webhook_selector'] !== $selector) {
            throw new ConnectionError('connection_expired');
        }
        self::validateCredentials($credentials);
        $api = $this->api($credentials['api_key']);
        try {
            $store = $api->getForSalesChannel($selected['url'], $selected['currency']);
            $existing = $this->bindings->get($salesChannelId, $context);
            if ($existing !== null && $existing['store_id'] !== $store->storeId) {
                throw new ConnectionError('store_identity_mismatch');
            }
            [$active, $pending] = $this->verifySecrets($api, $credentials['webhook_endpoint_id'],
                $credentials['webhook_secret'], $credentials['pending_webhook_secret']);
        } catch (ApiError $err) {
            throw ConnectionError::fromApi($err);
        }
        $now = time();
        $binding = [
            'api_key' => $credentials['api_key'],
            'domain_id' => $domainId,
            ...$store->toBinding(),
            'webhook_selector' => $selector,
            'endpoint_id' => $credentials['webhook_endpoint_id'],
            'endpoint_url' => $urls['webhook'],
            'webhook_secret' => $active,
            'pending_webhook_secret' => $pending,
            'ready' => true,
            'last_err' => '',
            'validated_at' => $now,
            'next_check_at' => $now + self::CHECK_INTERVAL_SECS,
        ];
        $this->bindings->update($salesChannelId, function () use ($salesChannelId, $context, $pendingAuth, $origin, $binding): array {
            if ($origin !== $this->site->apiOrigin() || $pendingAuth['expires_at'] <= time()
                || $this->bindings->getPending($salesChannelId, $context) !== $pendingAuth) {
                throw new ConnectionError('connection_expired');
            }
            $this->bindings->clearRepair($salesChannelId);
            return $binding;
        }, $context);
        $this->synchronize($salesChannelId, $context);
    }

    /**
     * Revalidates a saved connection without discarding it; see the class comment for the outcome.
     */
    public function refresh(string $salesChannelId, Context $context): void
    {
        $current = $this->bindings->get($salesChannelId, $context);
        if ($current === null) {
            return;
        }
        try {
            $candidate = $this->validate($current, $context);
        } catch (ConnectionError $err) {
            if ($err->publicCode === 'webhook_endpoint_inactive' && !$err->rejected && !$err->retryable) {
                $this->repair($current, $context);
                return;
            }
            if (!in_array($err->publicCode, self::PRICING_ERRORS, true)) {
                $this->recordFailure($salesChannelId, $current, $err, $context);
                return;
            }
            // Earlier Payments still need signed updates after a pricing switch.
            $candidate = array_replace($current, ['ready' => false, 'last_err' => $err->publicCode,
                'next_check_at' => time() + self::CHECK_INTERVAL_SECS]);
        }
        if (!$this->saveChecked($salesChannelId, $current, $candidate, $context)) {
            return;
        }
        try {
            $this->syncChecked($salesChannelId, $candidate, $context);
        } catch (ConnectionError $err) {
            $this->recordFailure($salesChannelId, $candidate, $err, $context);
        }
    }

    /** Only the same URL and Endpoint ID may be repaired without another consent. */
    private function repair(array $current, Context $context): void
    {
        $channel = $current['sales_channel_id'];
        $key = null;
        $disabled = array_replace($current, ['ready' => false, 'last_err' => 'webhook_endpoint_inactive',
            'next_check_at' => time() + self::CHECK_INTERVAL_SECS]);
        $this->bindings->update($channel, function (?array $latest) use ($current, $disabled, $context, &$key): ?array {
            if ($latest !== $current) {
                return null;
            }
            $key = $this->bindings->repairKey($current, $context) ?? $this->bindings->startRepair($current);
            return $disabled;
        }, $context);
        if ($key === null) {
            return;
        }
        try {
            $result = $this->api($current['api_key'])->repairEndpoint($current['endpoint_url'], $key);
        } catch (ApiError $err) {
            $this->recordFailure($channel, $disabled, ConnectionError::fromApi($err), $context);
            return;
        }
        $this->bindings->update($channel, function (?array $latest) use ($channel, $disabled, $context, $key, $result): ?array {
            if ($latest !== $disabled || $this->bindings->repairKey($latest, $context) !== $key) {
                return null;
            }
            if ($result['resource_id'] !== $latest['endpoint_id']) {
                $this->bindings->clearRepair($channel);
                return ['last_err' => 'webhook_endpoint_mismatch'] + $latest;
            }
            if (!isset($result['secret'])) {
                $this->bindings->startRepair($latest);
            } else {
                $this->bindings->clearRepair($channel);
                $latest['webhook_secret'] = $result['secret'];
                $latest['pending_webhook_secret'] = '';
            }
            // The next scheduled check verifies the replacement before offering checkout.
            $latest['next_check_at'] = time();
            return $latest;
        }, $context);
    }

    /** Rechecks every connection whose next check is due; one failing Sales Channel never stops the others. */
    public function checkDue(Context $context, int $nowSecs): void
    {
        foreach ($this->bindings->salesChannelIds() as $salesChannelId) {
            try {
                $binding = $this->bindings->get($salesChannelId, $context);
                if ($binding !== null && $binding['next_check_at'] <= $nowSecs) {
                    $this->refresh($salesChannelId, $context);
                }
            } catch (Throwable $e) {
                $this->logger->warning('TLY Pay connection check failed', [
                    'sales_channel_id' => $salesChannelId, 'exceptionType' => $e::class,
                ]);
            }
        }
    }

    /**
     * Saves the authoritative Secrets before acknowledging them, so TLY Pay can confirm a rotation only
     * after this shop accepts the new Secret.
     */
    public function synchronize(string $salesChannelId, Context $context): void
    {
        $current = $this->bindings->get($salesChannelId, $context);
        if ($current === null) {
            throw new ConnectionError('api_key_required');
        }
        $this->syncChecked($salesChannelId, $current, $context);
    }

    /** Keep the exact snapshot on which the next request, including the acknowledgement, runs. */
    private function syncChecked(string $salesChannelId, array &$current, Context $context): void
    {
        $api = $this->api($current['api_key']);
        try {
            $result = $api->synchronizeConnection($current['endpoint_id'], $current['endpoint_url'],
                $current['pending_webhook_secret'] !== '' ? $current['pending_webhook_secret'] : $current['webhook_secret'],
                false);
            self::validateCredentials([
                'api_key' => $current['api_key'], 'webhook_endpoint_id' => $current['endpoint_id'],
                ...$result,
            ]);
            $candidate = array_replace($current, $result);
            if (!$this->saveChecked($salesChannelId, $current, $candidate, $context)) {
                return;
            }
            $current = $candidate;
            $api->synchronizeConnection($candidate['endpoint_id'], $candidate['endpoint_url'],
                $candidate['pending_webhook_secret'] !== '' ? $candidate['pending_webhook_secret'] : $candidate['webhook_secret'],
                true);
        } catch (ApiError $err) {
            throw ConnectionError::fromApi($err);
        }
    }

    /** Another check or a reconnect won the race. Its result takes precedence. */
    private function saveChecked(string $channelId, array $expected, array $candidate, Context $context): bool
    {
        $saved = false;
        $this->bindings->update($channelId, static function (?array $latest) use ($expected, $candidate, &$saved): ?array {
            if ($latest !== $expected) {
                return null;
            }
            $saved = true;
            return $candidate;
        }, $context);
        return $saved;
    }

    /** @return list<string> */
    public function salesChannelIds(): array
    {
        return $this->bindings->salesChannelIds();
    }

    /** Forgets the local connection; Payment associations, Events and the `client_ref` stay. */
    public function disconnect(string $salesChannelId): void
    {
        $this->bindings->delete($salesChannelId);
    }

    /**
     * Whether checkout may offer the payment method: a ready connection of an active fiat Store in the
     * cart currency with a verified wallet.
     */
    public function available(string $salesChannelId, string $currency, Context $context): bool
    {
        $binding = $this->releaseComplete() ? $this->bindings->get($salesChannelId, $context) : null;
        return $binding !== null && $binding['ready'] && $binding['payments_ready']
            && $binding['store_status'] === 'active' && $binding['source_currency'] === $currency;
    }

    /**
     * The TLY Store whose existing Payments the connection still reopens, or null. See `reopens()`.
     */
    public function reopenStore(string $salesChannelId, Context $context): ?string
    {
        $binding = $this->releaseComplete() ? $this->bindings->get($salesChannelId, $context) : null;
        return $binding !== null && self::reopens($binding) ? $binding['store_id'] : null;
    }

    /**
     * Whether a connection still reopens the Payments it created: it is ready, or the check withdrew it
     * from new Payments only because the Store's pricing currency no longer matches the Sales Channel
     * (`currency_mismatch` or `fiat_required`). A Payment keeps the currency it was created in, so Complete payment of an
     * unchanged order reuses it; new Payments still need `available()`.
     *
     * @param array<string, mixed> $binding
     */
    public static function reopens(array $binding): bool
    {
        return $binding['payments_ready'] && $binding['store_status'] === 'active'
            && ($binding['ready'] || in_array($binding['last_err'], self::PRICING_ERRORS, true));
    }

    /**
     * Browser-safe connection view without Secrets. `state`: off (not connected), ok (connected),
     * pending (wallet setup needed) or warn (needs attention).
     *
     * @return array<string, mixed>
     */
    public function status(string $salesChannelId, Context $context): array
    {
        $binding = $this->bindings->get($salesChannelId, $context);
        if ($binding === null) {
            return ['connected' => false, 'state' => 'off', 'last_err' => '', 'unverified' => false];
        }
        $state = !$binding['ready'] ? 'warn' : ($binding['payments_ready'] ? 'ok' : 'pending');
        return [
            'connected' => true,
            'state' => $state,
            'display_name' => $binding['display_name'],
            'store_id' => $binding['store_id'],
            'domain_id' => $binding['domain_id'],
            'currency' => $binding['source_currency'],
            'merchant_domain' => $binding['merchant_domain'],
            'payments_ready' => $binding['payments_ready'],
            'payment_assets' => $binding['payment_assets'],
            'last_err' => $binding['last_err'],
            'unverified' => $binding['ready'] && $binding['last_err'] !== '',
            'validated_at' => $binding['validated_at'],
            'webhook_url' => $binding['endpoint_url'],
        ];
    }

    /** @param array<string, mixed> $current @return array<string, mixed> */
    private function validate(array $current, Context $context): array
    {
        try {
            $selected = $this->scope->resolve($current['sales_channel_id'], $current['domain_id'], $context);
        } catch (InvalidArgumentException) {
            throw new ConnectionError('sales_channel_invalid');
        }
        if (self::urls($selected['url'], $current['sales_channel_id'], $current['webhook_selector'])['webhook']
            !== $current['endpoint_url']) {
            throw new ConnectionError('webhook_url_changed');
        }
        $api = $this->api($current['api_key']);
        try {
            $store = $api->getBoundStore($selected['url'], $selected['currency'], $current['store_id']);
            if ($this->bindings->repairKey($current, $context) !== null) {
                throw new ConnectionError('webhook_endpoint_inactive');
            }
            [$active, $pending] = $this->verifySecrets($api, $current['endpoint_id'], $current['webhook_secret'],
                $current['pending_webhook_secret']);
        } catch (ApiError $err) {
            // An error code alone cannot prove that our saved Endpoint is disabled.
            throw ConnectionError::fromApi($err, $err->publicCode === 'webhook_endpoint_inactive'
                ? 'invalid_webhook_binding' : null);
        }
        $now = time();
        return array_replace($current, $store->toBinding(), [
            'webhook_secret' => $active,
            'pending_webhook_secret' => $pending,
            'ready' => true,
            'last_err' => '',
            'validated_at' => $now,
            'next_check_at' => $now + self::CHECK_INTERVAL_SECS,
        ]);
    }

    /**
     * Verifies the active Secret, promoting a saved pending Secret that TLY Pay confirmed meanwhile,
     * then a remaining pending Secret. @return array{0: string, 1: string}
     */
    private function verifySecrets(PublicApiClient $api, string $endpointId, string $active, string $pending): array
    {
        try {
            $result = $api->verifyEndpointSecret($endpointId, $active);
        } catch (ApiError $err) {
            if ($err->publicCode === 'not_found') {
                throw ConnectionError::fromApi($err, 'webhook_endpoint_mismatch');
            }
            if ($err->publicCode !== 'webhook_secret_invalid' || $pending === '') {
                throw $err;
            }
            $result = $this->verifyKind($api, $endpointId, $pending, 'active');
            [$active, $pending] = [$pending, ''];
        }
        self::checkKind($result, 'active');
        if ($pending !== '') {
            $this->verifyKind($api, $endpointId, $pending, 'pending');
        }
        return [$active, $pending];
    }

    /** @return array{status: string, secret_kind: string} */
    private function verifyKind(PublicApiClient $api, string $endpointId, string $secret, string $kind): array
    {
        try {
            $result = $api->verifyEndpointSecret($endpointId, $secret);
        } catch (ApiError $err) {
            if ($err->publicCode === 'not_found') {
                throw ConnectionError::fromApi($err, 'webhook_endpoint_mismatch');
            }
            throw $err;
        }
        self::checkKind($result, $kind);
        return $result;
    }

    /** @param array{status: string, secret_kind: string} $result */
    private static function checkKind(array $result, string $kind): void
    {
        if ($result['secret_kind'] !== $kind) {
            throw new ConnectionError('invalid_webhook_binding');
        }
        if ($result['status'] !== 'active') {
            throw new ConnectionError('webhook_endpoint_inactive');
        }
    }

    /** @param array<string, mixed> $credentials */
    private static function validateCredentials(array $credentials): void
    {
        $secret = '/\Awhsec_[A-Za-z0-9_-]{26,250}\z/D';
        if (!is_string($credentials['api_key'] ?? null)
            || preg_match('/\A[\x21-\x7e]{1,255}\z/D', $credentials['api_key']) !== 1) {
            throw new ConnectionError('invalid_api_key');
        }
        if (!is_string($credentials['webhook_endpoint_id'] ?? null)
            || preg_match('/\Aw[0-9a-z]{16}e\z/D', $credentials['webhook_endpoint_id']) !== 1) {
            throw new ConnectionError('invalid_webhook_endpoint_id');
        }
        $active = $credentials['webhook_secret'] ?? null;
        $pending = $credentials['pending_webhook_secret'] ?? null;
        if (!is_string($active) || preg_match($secret, $active) !== 1 || !is_string($pending)
            || ($pending !== '' && preg_match($secret, $pending) !== 1)) {
            throw new ConnectionError('invalid_webhook_secret');
        }
        if ($pending !== '' && hash_equals($active, $pending)) {
            throw new ConnectionError('duplicate_webhook_secret');
        }
    }

    /**
     * Records a failed check against the connection it ran on: a definitive rejection withdraws
     * checkout and the next check runs hourly; a transient failure keeps readiness and asks for an
     * earlier check.
     *
     * @param array<string, mixed> $checked
     */
    private function recordFailure(string $salesChannelId, array $checked, ConnectionError $err, Context $context): void
    {
        $delay = !$err->retryable ? self::CHECK_INTERVAL_SECS : ($err->retryAfterSecs === null
            ? (int) $this->recoveryDelaySecs
            : min(max($err->retryAfterSecs, self::MIN_EARLY_CHECK_SECS), self::MAX_EARLY_CHECK_SECS));
        $code = preg_match('/\A[a-z0-9_]{1,64}\z/D', $err->publicCode) === 1 ? $err->publicCode : 'invalid_response';
        $this->bindings->update($salesChannelId, static function (?array $latest) use ($checked, $err, $delay, $code): ?array {
            if ($latest !== $checked) {
                return null;
            }
            if (!$err->retryable || !in_array($latest['last_err'], self::PRICING_ERRORS, true)) {
                $latest['last_err'] = $code;
            }
            $latest['ready'] = $err->retryable ? $latest['ready'] : false;
            $latest['next_check_at'] = time() + $delay;
            return $latest;
        }, $context);
    }
}
