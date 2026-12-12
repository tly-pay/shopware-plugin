<?php declare(strict_types=1);

namespace TlyPay\Payment;

use InvalidArgumentException;
use JsonException;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;
use TlyPay\Connection\StoreView;

/** Freezes a live Shopware transaction and exact fiat amount before Payment creation. */
final class PaymentPreflight
{
    public static function prepare(OrderTransactionEntity $tx, StoreView $store,
        string $domainId, string $salesChannelUrl, string $methodId, bool $embedded = false): PaymentIntent
    {
        $order = $tx->getOrder();
        $currency = $order?->getCurrency();
        $state = $tx->getStateMachineState()?->getTechnicalName();
        $orderNumber = $order?->getOrderNumber();
        if (!Uuid::isValid($domainId) || !Uuid::isValid($methodId)
            || $tx->getPaymentMethodId() !== $methodId
            || $tx->getVersionId() !== Defaults::LIVE_VERSION
            || $tx->getOrderVersionId() !== Defaults::LIVE_VERSION
            || $order === null || $order->getVersionId() !== Defaults::LIVE_VERSION
            || $order->getId() !== $tx->getOrderId()
            || !is_string($orderNumber) || !PaymentIntent::validOrderRef($orderNumber)
            || !Uuid::isValid($order->getSalesChannelId())
            || $currency === null || $currency->getIsoCode() !== $store->sourceCurrency
            || $currency->getTotalRounding()->getDecimals() !== $store->sourceDecimals
            || !in_array($state, [OrderTransactionStates::STATE_OPEN,
                OrderTransactionStates::STATE_UNCONFIRMED], true)) {
            throw new InvalidArgumentException('Shopware OrderTransaction is not payable');
        }

        return new PaymentIntent(
            $order->getId(), $order->getVersionId(), $tx->getId(), $tx->getVersionId(),
            $order->getSalesChannelId(), $domainId, $store, $salesChannelUrl,
            self::amountRaw($tx->getAmount()->getTotalPrice(), $store->sourceDecimals), $orderNumber,
            self::finishUrl($salesChannelUrl, $order->getId()), $embedded
        );
    }

    /**
     * The order confirmation page of the Sales Channel domain: the stable `return_url` of an intent in
     * either mode (Shopware's per-attempt finalize URL would change the frozen request on every retry).
     */
    public static function finishUrl(string $salesChannelUrl, string $orderId): string
    {
        return rtrim($salesChannelUrl, '/') . '/checkout/finish?' . http_build_query(['orderId' => $orderId]);
    }

    /** Recheck the current Shopware total at the precision of the original Payment. */
    public static function matchesAmount(mixed $amount, int $decimals, string $raw): bool
    {
        try {
            return is_numeric($amount) && self::amountRaw((float) $amount, $decimals) === $raw;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    private static function amountRaw(float $amount, int $decimals): string
    {
        if (!is_finite($amount) || $amount <= 0 || $decimals < 0 || $decimals > 18) {
            throw new InvalidArgumentException('Invalid Shopware transaction amount');
        }
        try {
            $literal = json_encode($amount, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('Invalid Shopware transaction amount', 0, $e);
        }
        if (preg_match('/\A([0-9]+)(?:\.([0-9]+))?(?:[eE]([+-]?[0-9]+))?\z/D',
            $literal, $parts) !== 1) {
            throw new InvalidArgumentException('Invalid Shopware transaction amount');
        }
        $fraction = $parts[2] ?? '';
        $digits = ltrim($parts[1] . $fraction, '0');
        if ($digits === '' || strlen(rtrim($digits, '0')) > PHP_FLOAT_DIG) {
            throw new InvalidArgumentException('Shopware transaction amount exceeds float precision');
        }
        $shift = $decimals - strlen($fraction) + (int) ($parts[3] ?? 0);
        if ($shift >= 0) {
            if (strlen($digits) + $shift > 78) {
                throw new InvalidArgumentException('Shopware transaction amount is too large');
            }
            $raw = $digits . str_repeat('0', $shift);
        } else {
            $cut = -$shift;
            if ($cut > strlen($digits) || substr($digits, -$cut) !== str_repeat('0', $cut)) {
                throw new InvalidArgumentException('Shopware transaction amount has fractional minor units');
            }
            $raw = substr($digits, 0, -$cut);
        }
        $raw = ltrim($raw, '0');
        if ($raw === '' || strlen($raw) > 78) {
            throw new InvalidArgumentException('Invalid Shopware transaction amount');
        }
        return $raw;
    }
}
