<?php declare(strict_types=1);

namespace TlyPay\Connection;

use InvalidArgumentException;
use JsonException;
use RuntimeException;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Bounded Public API client. Every failed request is an `ApiError` carrying the HTTP status as
 * its code, TLY Pay's `err` value as its public code and the retry classification.
 */
final class PublicApiClient
{
    public const PLATFORM = 'shopware';
    private ?float $deadline = null;

    /** A Webhook's replays share one deadline, including the time spent reading responses. */
    public function until(float $deadline): self
    {
        $client = clone $this;
        $client->deadline = $deadline;
        return $client;
    }

    /** @param string $apiKey Empty only for the unauthenticated connection exchange. */
    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly string $apiOrigin,
        private readonly string $apiKey,
        private readonly int $timeoutSecs,
        private readonly int $maxResponseBytes
    ) {
        $url = parse_url($apiOrigin);
        if (!is_array($url) || ($url['scheme'] ?? null) !== 'https'
            || !is_string($url['host'] ?? null)
            || filter_var($url['host'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
            || filter_var($url['host'], FILTER_VALIDATE_IP) !== false
            || isset($url['user']) || isset($url['pass'])
            || isset($url['query']) || isset($url['fragment'])
            || (isset($url['path']) && $url['path'] !== '/' && $url['path'] !== '')
            || (isset($url['port']) && $url['port'] !== 443)
            || ($apiKey !== '' && preg_match('/\A[\x21-\x7e]+\z/D', $apiKey) !== 1)
            || $timeoutSecs < 1 || $maxResponseBytes < 1) {
            throw new InvalidArgumentException('Invalid Public API connection');
        }
    }

    /**
     * Exchanges a one-time authorization code with the locally held PKCE verifier.
     *
     * @return array{api_key: string, webhook_endpoint_id: string, webhook_secret: string, pending_webhook_secret: string}
     */
    public function exchangeConnection(string $code, string $verifier, string $redirectUri,
        string $existingApiKey): array
    {
        $view = $this->requestJson('POST', '/v1/plugins/' . self::PLATFORM . '/exchange', [
            'code' => $code,
            'code_verifier' => $verifier,
            'redirect_uri' => $redirectUri,
            'existing_api_key' => $existingApiKey,
        ]);
        foreach (['api_key', 'webhook_endpoint_id', 'webhook_secret', 'pending_webhook_secret'] as $field) {
            if (!is_string($view[$field] ?? null) || ($field !== 'pending_webhook_secret' && $view[$field] === '')) {
                throw new ApiError('invalid_response', false, 200);
            }
        }
        return array_intersect_key($view, array_flip([
            'api_key', 'webhook_endpoint_id', 'webhook_secret', 'pending_webhook_secret',
        ]));
    }

    /**
     * Synchronizes the signing Secrets of this Sales Channel's Endpoint or acknowledges their
     * durable installation.
     *
     * @return array{webhook_secret: string, pending_webhook_secret: string}
     */
    public function synchronizeConnection(string $endpointId, string $webhookUrl, string $secret,
        bool $acknowledge): array
    {
        $view = $this->requestJson('POST', '/v1/plugins/' . self::PLATFORM . '/connection', [
            'webhook_endpoint_id' => $endpointId,
            'webhook_url' => $webhookUrl,
            'secret' => $secret,
            'acknowledge' => $acknowledge,
        ]);
        if (!is_string($view['webhook_secret'] ?? null) || $view['webhook_secret'] === ''
            || !is_string($view['pending_webhook_secret'] ?? null)) {
            throw new ApiError('invalid_webhook_response', false, 200);
        }
        return ['webhook_secret' => $view['webhook_secret'],
            'pending_webhook_secret' => $view['pending_webhook_secret']];
    }

    /** Repair only a disabled endpoint that the merchant has already authorized. */
    public function repairEndpoint(string $url, string $key): array
    {
        $result = $this->requestJson('POST', '/v1/webhook-endpoints', ['url' => $url], $key);
        if (!is_string($result['resource_id'] ?? null)
            || preg_match('/\Aw[0-9a-z]{16}e\z/D', $result['resource_id']) !== 1
            || (array_key_exists('secret', $result) && (!is_string($result['secret'])
                || preg_match('/\Awhsec_[A-Za-z0-9_-]{26,250}\z/D', $result['secret']) !== 1))) {
            throw new ApiError('invalid_webhook_response', false, 200);
        }
        return $result;
    }

    public function getForSalesChannel(string $salesChannelUrl, string $currency): StoreView
    {
        return $this->getBoundStore($salesChannelUrl, $currency, null);
    }

    public function getBoundStore(string $salesChannelUrl, string $currency, ?string $expectedId): StoreView
    {
        $view = $this->requestJson('GET', '/v1/store');
        if ($expectedId !== null && ($view['store_id'] ?? null) !== $expectedId) {
            throw new ConnectionError('store_identity_mismatch');
        }
        return StoreView::forSalesChannel($view, $salesChannelUrl, $currency);
    }

    /**
     * Verifies that an Endpoint and a Secret belong to the API Key's Store.
     *
     * @return array{status: string, secret_kind: string}
     */
    public function verifyEndpointSecret(string $endpointId, string $secret): array
    {
        if (preg_match('/\Aw[0-9a-z]{16}e\z/D', $endpointId) !== 1
            || preg_match('/\Awhsec_[A-Za-z0-9_-]{26,250}\z/D', $secret) !== 1) {
            throw new InvalidArgumentException('Invalid Webhook Secret verification request');
        }
        $view = $this->requestJson('POST', '/v1/webhook-endpoints/' . $endpointId . '/verify',
            ['secret' => $secret]);
        if (($view['resource_id'] ?? null) !== $endpointId || !in_array($view['status'] ?? null, ['active', 'disabled'], true)
            || !in_array($view['secret_kind'] ?? null, ['active', 'pending'], true)) {
            throw new ApiError('invalid_webhook_binding', false, 200);
        }
        return ['status' => $view['status'], 'secret_kind' => $view['secret_kind']];
    }

    /**
     * Sends one saved Payment request: an embedded intent with `checkout_origin` and a `return_url` on
     * it, a Hosted intent with an HTTPS `return_url` only, or a Hosted intent saved before Hosted
     * Payments returned to the shop with `checkout_origin` only.
     */
    public function createPayment(string $orderRef, string $currency, string $amountRaw,
        ?string $checkoutOrigin, string $clientRef, string $idempotencyKey, ?string $returnUrl = null): string
    {
        $origin = parse_url($checkoutOrigin ?? $returnUrl ?? '');
        if (!ClientRef::valid($clientRef)
            || $orderRef === '' || trim($orderRef) === '' || strlen($orderRef) > 255
            || preg_match('/\A[A-Z]{3}\z/D', $currency) !== 1
            || preg_match('/\A[1-9][0-9]{0,77}\z/D', $amountRaw) !== 1
            || !is_array($origin) || ($origin['scheme'] ?? null) !== 'https'
            || !is_string($origin['host'] ?? null) || isset($origin['user']) || isset($origin['pass'])
            || ($checkoutOrigin !== null && $checkoutOrigin !== 'https://' . $origin['host'])
            || ($checkoutOrigin !== null && $returnUrl !== null
                && !str_starts_with($returnUrl, $checkoutOrigin . '/'))
            || $idempotencyKey === '' || strlen($idempotencyKey) > 255
            || preg_match('/\A[\x21-\x7e]+\z/D', $idempotencyKey) !== 1) {
            throw new InvalidArgumentException('Invalid Payment creation request');
        }
        $request = [
            'order_ref' => $orderRef,
            'source_amount' => ['kind' => 'fiat', 'currency' => $currency, 'amount_raw' => $amountRaw],
        ];
        if ($checkoutOrigin !== null) {
            $request['checkout_origin'] = $checkoutOrigin;
        }
        if ($returnUrl !== null) {
            $request['return_url'] = $returnUrl;
        }
        $request['client_ref'] = $clientRef;
        $view = $this->requestJson('POST', '/v1/payments', $request, $idempotencyKey);
        if (!is_string($view['payment_id'] ?? null)
            || preg_match('/\Ac[a-z0-9]{20}o\z/D', $view['payment_id']) !== 1) {
            throw new RuntimeException('Invalid Payment creation response');
        }
        return $view['payment_id'];
    }

    /** @return array<string, mixed> */
    public function getPayment(string $paymentId): array
    {
        $this->requirePaymentId($paymentId);
        return PaymentView::validate($this->requestJson('GET', '/v1/payments/' . $paymentId), $paymentId);
    }

    /** @return array<string, mixed> */
    public function cancelPayment(string $paymentId): array
    {
        $this->requirePaymentId($paymentId);
        $payment = PaymentView::validate(
            $this->requestJson('POST', '/v1/payments/' . $paymentId . '/cancel'), $paymentId
        );
        if (!in_array($payment['status'], ['cancelled', 'expired'], true)) {
            throw new RuntimeException('Payment cancellation was not confirmed');
        }
        return $payment;
    }

    private function requirePaymentId(string $paymentId): void
    {
        if (preg_match('/\Ac[a-z0-9]{20}o\z/D', $paymentId) !== 1) {
            throw new InvalidArgumentException('Invalid Payment ID');
        }
    }

    /** @param array<string, mixed>|null $payload @return array<string, mixed> */
    private function requestJson(string $method, string $path, ?array $payload = null,
        ?string $idempotencyKey = null): array
    {
        $headers = ['Accept' => 'application/json'];
        if ($this->apiKey !== '') {
            $headers['Authorization'] = 'Bearer ' . $this->apiKey;
        }
        $options = [
            'headers' => $headers,
            'max_redirects' => 0,
            'timeout' => $this->timeoutSecs,
            'buffer' => false,
        ];
        if ($this->deadline !== null) {
            $remaining = $this->deadline - microtime(true);
            if ($remaining <= 0) {
                throw new ApiError('upstream_unavailable', true);
            }
            $options['max_duration'] = min($remaining, $this->timeoutSecs);
        }
        if ($payload !== null) {
            $options['json'] = $payload;
        }
        if ($idempotencyKey !== null) {
            $options['headers']['Idempotency-Key'] = $idempotencyKey;
        }
        try {
            $response = $this->http->request($method, rtrim($this->apiOrigin, '/') . $path, $options);
            $status = $response->getStatusCode();
            $retryable = in_array($status, [408, 425, 429], true) || $status >= 500;
            $retryAfter = $retryable
                ? ApiError::retryAfterSecs($response->getHeaders(false)['retry-after'][0] ?? null, time()) : null;
            $body = '';
            foreach ($this->http->stream($response) as $chunk) {
                if ($chunk->isTimeout()) {
                    throw new ApiError('upstream_unavailable', true, 0, null, 'Public API request timed out');
                }
                $body .= $chunk->getContent();
                if (strlen($body) > $this->maxResponseBytes) {
                    $response->cancel();
                    throw new ApiError('invalid_response', false, $status, null, 'Public API response is too large');
                }
            }
        } catch (TransportExceptionInterface) {
            throw new ApiError('upstream_unavailable', true);
        }

        try {
            $view = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $view = null;
        }
        if ($status !== 200) {
            $code = is_array($view) && is_string($view['err'] ?? null)
                && preg_match('/\A[a-z0-9_]{1,64}\z/D', $view['err']) === 1 ? $view['err'] : 'request_failed';
            throw new ApiError($code, $retryable, $status, $retryAfter);
        }
        if (!is_array($view) || array_is_list($view)) {
            throw new ApiError('invalid_response', false, $status, null, 'Invalid Public API response');
        }
        return $view;
    }
}
