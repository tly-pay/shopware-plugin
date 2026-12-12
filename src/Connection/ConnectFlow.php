<?php declare(strict_types=1);

namespace TlyPay\Connection;

use InvalidArgumentException;
use Shopware\Core\Framework\Context;
use TlyPay\Site;

/**
 * Account connection of one Sales Channel through the TLY Pay consent page.
 *
 * Start keeps the PKCE verifier, the browser state hash, the starting Administration user, the
 * Administration URL and whether a popup runs the flow server-side for the packaged connection TTL;
 * starting again supersedes the pending authorization. The callback URL sent to TLY Pay never changes. TLY Pay returns to the storefront callback of the Sales Channel domain
 * (`/tly-pay/connect/return`), which only forwards `state` and `code` into the Administration. The
 * signed-in Administration user who started then completes it: the one-time code is exchanged at
 * `POST /v1/plugins/shopware/exchange` with the installed API Key for lost-response recovery, the
 * credentials are saved with the pending state before they are validated, and a retryable failure
 * keeps the authorization for Retry within the same lifetime.
 */
final readonly class ConnectFlow
{
    public const PLATFORM = 'shopware';
    /** The relay the Administration page listens to (`connect.js`): channel, storage key and message type. */
    private const RELAY_CHANNEL = 'tly-pay-connect';
    private const RELAY_STORAGE_KEY = 'tly-pay-connect-result';
    private const RELAY_TYPE = 'tly-pay-connect-result';

    public function __construct(
        private SalesChannelScope $scope,
        private StoreBindingRepository $bindings,
        private ConnectionService $connections,
        private Site $site,
        private ?int $ttlSecs
    ) {
    }

    /** @return string The consent page URL to open in the popup or the current tab. */
    /** @param bool $popup Whether the Administration opened a popup; only how the flow ends depends on it. */
    public function start(string $salesChannelId, string $domainId, string $userId, string $adminUrl,
        bool $popup, Context $context): string
    {
        $consoleOrigin = $this->site->consoleOrigin();
        if ($consoleOrigin === null || $this->ttlSecs === null || !$this->connections->releaseComplete()) {
            throw new ConnectionError('connection_unavailable');
        }
        if ($userId === '' || !self::validAdminUrl($adminUrl)) {
            throw new ConnectionError('forbidden');
        }
        try {
            $selected = $this->scope->resolve($salesChannelId, $domainId, $context);
        } catch (InvalidArgumentException) {
            throw new ConnectionError('sales_channel_invalid');
        }
        $binding = $this->bindings->get($salesChannelId, $context);
        $selector = $binding['webhook_selector'] ?? bin2hex(random_bytes(16));
        $urls = ConnectionService::urls($selected['url'], $salesChannelId, $selector);
        $state = self::token();
        $verifier = self::token();
        $this->bindings->savePending($salesChannelId, [
            'state_hash' => $this->stateHash($state),
            'verifier' => $verifier,
            'expires_at' => time() + $this->ttlSecs,
            'user_id' => $userId,
            'domain_id' => $domainId,
            'webhook_selector' => $selector,
            'admin_url' => $adminUrl,
            'redirect_uri' => $urls['callback'],
            'popup' => $popup,
            'code' => null,
            'credentials' => null,
        ]);
        return $consoleOrigin . '/connect/' . self::PLATFORM . '?' . http_build_query([
            'state' => $state,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'redirect_uri' => $urls['callback'],
            'webhook_url' => $urls['webhook'],
            'currency' => $selected['currency'],
            'bound_store_id' => $binding['store_id'] ?? '',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Where the storefront callback sends the browser: the Administration page of the pending
     * authorization with `state` and `code` (empty when cancelled), or with `connection_expired` for a
     * matching state past its deadline. Without a matching authorization on this site the callback
     * answers with {@see unknownWindowPage()}.
     */
    public function returnTarget(string $salesChannelId, string $state, string $code, Context $context): ?string
    {
        $pending = $this->bindings->getPending($salesChannelId, $context);
        if ($pending === null || !hash_equals($pending['state_hash'], $this->stateHash($state))) {
            // A superseding authorization may have opened in a different window.
            return null;
        }
        $query = ['tly_channel' => $salesChannelId, 'tly_popup' => ($pending['popup'] ?? false) === true ? '1' : '0'];
        if ($this->matches($pending, $state)) {
            $query += ['tly_state' => $state, 'tly_code' => preg_match('/\A[\x21-\x7e]{1,512}\z/D', $code) === 1 ? $code : ''];
        } else {
            $query['tly_result'] = 'connection_expired';
            $query['tly_state'] = $state;
        }
        return self::adminPage($pending['admin_url'], $query);
    }

    /**
     * The callback page when this Sales Channel has no matching authorization (used, superseded, cancelled or
     * never started): the window it runs in is unknown. Like the popup it relays `connection_expired` to
     * the Administration page of this origin and tries to close; a tab that stays open (the same-tab
     * flow) goes on after 400 ms to the Administration page with the result, as a known tab is forwarded.
     */
    public static function unknownWindowPage(string $salesChannelId, string $adminUrl, string $message): string
    {
        $json = static fn (mixed $value): string => json_encode($value, JSON_THROW_ON_ERROR | JSON_HEX_TAG
            | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);
        $payload = ['channel' => $salesChannelId, 'result' => 'connection_expired', 'retry' => '',
            'type' => self::RELAY_TYPE];
        $target = self::adminPage($adminUrl,
            ['tly_channel' => $salesChannelId, 'tly_popup' => '0', 'tly_result' => $payload['result']]);
        return '<!doctype html><meta charset="utf-8"><title>TLY Pay</title><p>'
            . htmlspecialchars($message, ENT_QUOTES) . '</p><script>(function(){var payload=' . $json($payload) . ';'
            . 'payload.attempt=new URLSearchParams(window.location.search).get("state")||"";'
            . 'try{new BroadcastChannel(' . $json(self::RELAY_CHANNEL) . ').postMessage(payload);}catch(e){}'
            . 'try{localStorage.setItem(' . $json(self::RELAY_STORAGE_KEY) . ',JSON.stringify({channel:payload.channel,'
            . 'result:payload.result,retry:payload.retry,attempt:payload.attempt,type:payload.type,at:Date.now()}));}catch(e){}'
            . 'try{window.close();}catch(e){}'
            . 'setTimeout(function(){window.location.replace(' . $json($target) . ');},400);'
            . '})();</script>';
    }

    /**
     * Finishes an authorization with the code from the callback, or retries it with the saved code
     * when `$code` is null.
     *
     * @return array{result: string, retry: bool}
     */
    public function complete(string $salesChannelId, string $state, ?string $code, string $userId,
        Context $context): array
    {
        $pending = $this->bindings->getPending($salesChannelId, $context);
        if ($pending === null || !$this->matches($pending, $state) || $userId === ''
            || !hash_equals($pending['user_id'], $userId)) {
            return ['result' => 'connection_expired', 'retry' => false];
        }
        if ($code === '') {
            $this->bindings->replacePending($salesChannelId, $pending, null, $context);
            return ['result' => 'connection_cancelled', 'retry' => false];
        }
        if ($code === null ? $pending['code'] === null
            : ($pending['code'] !== null && !hash_equals($pending['code'], $code))) {
            return ['result' => 'connection_expired', 'retry' => false];
        }
        if (($pending['retry_at'] ?? 0) > time()) {
            return ['result' => 'upstream_unavailable', 'retry' => true];
        }
        if ($pending['code'] === null) {
            $next = ['code' => $code] + $pending;
            if (!$this->bindings->replacePending($salesChannelId, $pending, $next, $context)) {
                return ['result' => 'connection_expired', 'retry' => false];
            }
            $pending = $next;
        }
        try {
            if ($pending['credentials'] === null) {
                $existing = $this->bindings->get($salesChannelId, $context);
                try {
                    $credentials = $this->connections->api()->exchangeConnection((string) $pending['code'],
                        $pending['verifier'], $pending['redirect_uri'], $existing['api_key'] ?? '');
                } catch (ApiError $err) {
                    throw ConnectionError::fromApi($err);
                }
                $next = ['credentials' => $credentials] + $pending;
                if (!$this->matches($pending, $state)
                    || !$this->bindings->replacePending($salesChannelId, $pending, $next, $context)) {
                    return ['result' => 'connection_expired', 'retry' => false];
                }
                $pending = $next;
            }
            $latest = $this->bindings->getPending($salesChannelId, $context);
            if ($latest !== $pending || !$this->matches($latest, $state)) {
                return ['result' => 'connection_expired', 'retry' => false];
            }
            $this->connections->install($salesChannelId, $pending['domain_id'], $pending['webhook_selector'],
                $pending['credentials'], $context);
        } catch (ConnectionError $err) {
            if (!$this->matches($pending, $state) || $this->bindings->getPending($salesChannelId, $context) !== $pending) {
                return ['result' => 'connection_expired', 'retry' => false];
            }
            if ($err->publicCode === 'connection_expired' || !self::retryable($err)) {
                $this->bindings->replacePending($salesChannelId, $pending, null, $context);
                return ['result' => $err->publicCode, 'retry' => false];
            }
            if ($err->retryAfterSecs !== null) {
                $retryAt = time() + min(3600, $err->retryAfterSecs);
                if (!$this->bindings->replacePending($salesChannelId, $pending, ['retry_at' => $retryAt] + $pending, $context)) {
                    return ['result' => 'connection_expired', 'retry' => false];
                }
            }
            return ['result' => $err->publicCode, 'retry' => true];
        }
        $this->bindings->replacePending($salesChannelId, $pending, null, $context);
        return ['result' => 'saved', 'retry' => false];
    }

    /**
     * A lost response, an outage or a validation failure the merchant can correct in TLY Pay keeps the
     * authorization; a rejected authorization or binding is final and needs a new connection.
     */
    public static function retryable(ConnectionError $err): bool
    {
        return !$err->rejected && !str_starts_with($err->publicCode, 'platform_')
            && !in_array($err->publicCode, ['unauthorized', 'forbidden', 'not_found'], true);
    }

    private function stateHash(string $state): string
    {
        return hash('sha256', $this->site->apiOrigin() . '|' . $state);
    }

    /** @param array<string, mixed> $pending */
    private function matches(array $pending, string $state): bool
    {
        return preg_match('/\A[A-Za-z0-9_-]{43}\z/D', $state) === 1
            && hash_equals($pending['state_hash'], $this->stateHash($state)) && $pending['expires_at'] > time();
    }

    /** @param array<string, string> $query */
    private static function adminPage(string $adminUrl, array $query): string
    {
        return $adminUrl . '#/tly/pay/index?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    private static function validAdminUrl(string $url): bool
    {
        $parts = parse_url($url);
        return is_array($parts) && in_array($parts['scheme'] ?? null, ['https', 'http'], true)
            && is_string($parts['host'] ?? null) && !isset($parts['user']) && !isset($parts['pass'])
            && !isset($parts['query']) && !isset($parts['fragment']) && strlen($url) <= 2048;
    }

    private static function token(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }
}
