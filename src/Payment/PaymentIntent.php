<?php declare(strict_types=1);

namespace TlyPay\Payment;

use InvalidArgumentException;
use Shopware\Core\Framework\Uuid\Uuid;
use TlyPay\Connection\StoreView;

/**
 * Freezes one Shopware OrderTransaction and its Store-scoped Payment request. `orderRef` is the
 * Shopware order number the customer sees; the OrderTransaction stays the local key only.
 * `checkoutOrigin` is the Sales Channel Origin of every intent; the request carries it for an
 * embedded intent, whose Widget opens on that Origin, and not for a Hosted intent, which carries
 * only `return_url`. An intent without `returnUrl` is the Hosted request saved before Hosted
 * Payments returned to the shop: it carried the Origin alone and is replayed that way.
 */
final readonly class PaymentIntent
{
    public string $checkoutOrigin;
    public string $requestHash;

    public function __construct(
        public string $orderId,
        public string $orderVersionId,
        public string $txId,
        public string $txVersionId,
        public string $salesChannelId,
        public string $domainId,
        public StoreView $store,
        public string $salesChannelUrl,
        public string $amountRaw,
        public string $orderRef,
        public ?string $returnUrl = null,
        public bool $embedded = false
    ) {
        foreach ([$orderId, $orderVersionId, $txId, $txVersionId,
            $salesChannelId, $domainId] as $id) {
            if (!Uuid::isValid($id)) {
                throw new InvalidArgumentException('Invalid Shopware Payment identity');
            }
        }
        if (preg_match('/\A[1-9][0-9]{0,77}\z/D', $amountRaw) !== 1) {
            throw new InvalidArgumentException('Invalid Shopware Payment amount');
        }
        if (!self::validOrderRef($orderRef)) {
            throw new InvalidArgumentException('Invalid Shopware order number');
        }
        if ($embedded && $returnUrl === null) {
            throw new InvalidArgumentException('Invalid Shopware Payment request');
        }
        $this->checkoutOrigin = $store->checkoutOrigin($salesChannelUrl);
        $this->requestHash = hash('sha256', self::requestJson(
            $orderRef, $store->sourceCurrency, $amountRaw,
            $embedded || $returnUrl === null ? $this->checkoutOrigin : null, $returnUrl
        ));
    }

    /**
     * An embedded intent sends `checkout_origin` and `return_url` on it, a Hosted intent only an HTTPS
     * `return_url`, and a Hosted intent saved before Hosted Payments returned to the shop only
     * `checkout_origin`.
     */
    public static function requestJson(string $orderRef, string $currency, string $amountRaw,
        ?string $checkoutOrigin, ?string $returnUrl = null): string
    {
        $origin = parse_url($checkoutOrigin ?? '');
        $returnHost = parse_url($returnUrl ?? '', PHP_URL_HOST);
        if (!self::validOrderRef($orderRef) || preg_match('/\A[A-Z]{3}\z/D', $currency) !== 1
            || preg_match('/\A[1-9][0-9]{0,77}\z/D', $amountRaw) !== 1
            || ($checkoutOrigin === null && $returnUrl === null)
            || ($checkoutOrigin !== null && (!is_array($origin) || ($origin['scheme'] ?? null) !== 'https'
                || !is_string($origin['host'] ?? null)
                || filter_var($origin['host'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
                || isset($origin['user']) || isset($origin['pass']) || isset($origin['path'])
                || isset($origin['port']) || isset($origin['query']) || isset($origin['fragment'])))
            || ($returnUrl !== null && (strlen($returnUrl) > 2048 || ($checkoutOrigin !== null
                ? !str_starts_with($returnUrl, $checkoutOrigin . '/')
                : !is_string($returnHost)
                    || !self::sameOriginUrl($returnUrl, 'https://' . strtolower(rtrim($returnHost, '.'))))))) {
            throw new InvalidArgumentException('Invalid Shopware Payment request');
        }
        $request = [
            'order_ref' => $orderRef,
            'source_amount' => [
                'kind' => 'fiat', 'currency' => $currency, 'amount_raw' => $amountRaw,
            ],
        ];
        if ($checkoutOrigin !== null) {
            $request['checkout_origin'] = $checkoutOrigin;
        }
        if ($returnUrl !== null) {
            $request['return_url'] = $returnUrl;
        }
        return json_encode($request, JSON_THROW_ON_ERROR);
    }

    /**
     * The `checkout_origin` a saved intent sent: its Sales Channel Origin for an embedded intent and
     * for a Hosted intent without `return_url`, none for a Hosted intent with `return_url`. Both
     * modes store the same Origin and `return_url`, so the saved request hash tells them apart.
     *
     * @param array<string, mixed> $intent
     */
    public static function sentOrigin(array $intent): ?string
    {
        if (!is_string($intent['return_url'] ?? null)) {
            return $intent['checkout_origin'];
        }
        try {
            $embedded = hash_equals((string) $intent['request_hash'], hash('sha256', self::requestJson(
                (string) $intent['order_ref'], (string) $intent['source_currency'],
                (string) $intent['source_amount'], (string) $intent['checkout_origin'], $intent['return_url']
            )));
        } catch (InvalidArgumentException) {
            $embedded = false;
        }
        return $embedded ? $intent['checkout_origin'] : null;
    }

    /** The Public API accepts any non-blank reference of at most 255 bytes. */
    public static function validOrderRef(string $orderRef): bool
    {
        return $orderRef !== '' && trim($orderRef) !== '' && strlen($orderRef) <= 255;
    }

    public static function sameOriginUrl(string $url, string $origin): bool
    {
        $parts = parse_url($url);
        return is_array($parts) && ($parts['scheme'] ?? null) === 'https'
            && is_string($parts['host'] ?? null)
            && filter_var($parts['host'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false
            && !isset($parts['user']) && !isset($parts['pass'])
            && (!isset($parts['port']) || $parts['port'] === 443)
            && 'https://' . strtolower(rtrim($parts['host'], '.')) === $origin;
    }
}
