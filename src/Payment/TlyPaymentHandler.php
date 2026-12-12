<?php declare(strict_types=1);

namespace TlyPay\Payment;

use Closure;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\AbstractPaymentHandler;
use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\PaymentHandlerType;
use Shopware\Core\Checkout\Payment\Cart\PaymentTransactionStruct;
use Shopware\Core\Checkout\Payment\PaymentException;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Struct\Struct;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Throwable;
use TlyPay\Connection\SalesChannelScope;
use TlyPay\Webhook\PaymentAuthorityService;
use TlyPay\Site;

/**
 * Creates one Payment and sends the customer to it. An order placed by the checkout page script
 * (request header `X-TLY-Pay-Checkout: embedded`, sent with `fetch`) ends on a same-origin handoff
 * with a short-lived token and the frozen mode of its intent: the script opens the Widget on the page
 * for an embedded intent and follows the Hosted Checkout URL otherwise. Without the script every
 * payable Payment goes to the Hosted Checkout page of the same Payment. Return reconciles
 * authoritative status.
 */
final class TlyPaymentHandler extends AbstractPaymentHandler
{
    public const EMBEDDED_HEADER = 'X-TLY-Pay-Checkout';
    public const HANDOFF_PATH = '/tly-pay/checkout/handoff';

    public function __construct(
        private readonly Connection $db,
        private readonly Closure $preparation,
        private readonly PaymentIntentRepository $intents,
        private readonly SalesChannelScope $scope,
        private readonly Closure $authority,
        private readonly PaymentStateSynchronizer $synchronizer,
        private readonly Closure $tokens,
        private readonly LoggerInterface $logger,
        private readonly Site $site
    ) {
    }

    /** The Hosted Checkout page of a Payment; the Hosted page and the Widget share one Origin. */
    public static function hostedUrl(string $widgetOrigin, string $paymentId): string
    {
        return rtrim($widgetOrigin, '/') . '/#payment_id=' . rawurlencode($paymentId);
    }

    public function supports(PaymentHandlerType $type, string $paymentMethodId,
        Context $context): bool
    {
        return false;
    }

    public function pay(Request $request, PaymentTransactionStruct $transaction,
        Context $context, ?Struct $validateStruct): RedirectResponse
    {
        $txId = $transaction->getOrderTransactionId();
        try {
            return $this->start($request, $transaction, $context);
        } catch (Throwable $e) {
            // Shopware turns a PaymentException into its native failed-payment recovery.
            $this->logger->warning('TLY Pay payment start failed', [
                'orderTransactionId' => $txId, 'exceptionType' => $e::class,
                'exceptionMessage' => $e->getMessage(),
            ]);
            throw PaymentException::asyncProcessInterrupted($txId,
                'TLY Pay payment could not start', $e);
        }
    }

    private function start(Request $request, PaymentTransactionStruct $transaction, Context $context): RedirectResponse
    {
        $txId = $transaction->getOrderTransactionId();
        $methodId = $this->methodId($txId, $context);
        $returnUrl = $transaction->getReturnUrl();
        if ($returnUrl === null) {
            throw new InvalidArgumentException('Shopware return URL is unavailable');
        }
        $preparation = $this->service($this->preparation, PaymentPreparationService::class);
        $authority = $this->service($this->authority, PaymentAuthorityService::class);
        $tokens = $this->service($this->tokens, LaunchTokenRepository::class);
        $paymentId = $preparation->prepare($txId, $methodId, $returnUrl, $context);
        $intent = $this->intent($txId, $paymentId);
        if (!PaymentIntent::sameOriginUrl($returnUrl, $intent['checkout_origin'])) {
            throw new RuntimeException('Shopware return URL differs from the frozen Payment');
        }
        $selected = $this->scope->resolve($intent['sales_channel_id'],
            $intent['profile_ref'], $context);
        if (!PaymentIntent::sameOriginUrl($selected['url'], $intent['checkout_origin'])) {
            throw new RuntimeException('Selected Sales Channel Origin changed');
        }
        $payment = $authority->readCurrent($intent, $context);
        $paidClaimed = $this->synchronizer->claimPaid($intent, $payment);
        $handoff = $request->headers->get(self::EMBEDDED_HEADER) === 'embedded';
        try {
            [$outcome, $token] = $this->db->transactional(function () use (
                $intent, $payment, $context, $txId, $paymentId, $paidClaimed, $tokens, $handoff
            ): array {
                $outcome = $this->synchronizer->applyLocked($intent, $payment, $context,
                    $paidClaimed, true);
                if ($outcome !== 'synchronized'
                    || !in_array($payment['status'], ['open', 'partially_paid'], true)) {
                    return [$outcome, null];
                }
                if (!$handoff) {
                    return [$outcome, ''];
                }
                return [$outcome, $tokens->issue($intent['sales_channel_id'], $txId,
                    Defaults::LIVE_VERSION, $paymentId)];
            });
        } catch (Throwable $e) {
            if ($paidClaimed) {
                $this->synchronizer->reviewClaim($intent);
            }
            throw $e;
        }
        return self::redirect(self::nextStep($payment['status'], $outcome, $token), $token, $selected['url'],
            $returnUrl, $paymentId, PaymentCreationService::embedded($intent), $this->site->widgetOrigin());
    }

    /**
     * The answer of `pay()`: Shopware's return URL when nothing is payable, the same-origin handoff for
     * the checkout page script (carrying the frozen mode of the intent), or the Hosted Checkout page.
     */
    public static function redirect(string $next, ?string $token, string $salesChannelUrl, string $returnUrl,
        string $paymentId, bool $embeddedIntent, ?string $widgetOrigin): RedirectResponse
    {
        if ($next === 'fail') {
            throw new RuntimeException('TLY Pay Payment is no longer payable');
        }
        if ($next === 'return') {
            return new RedirectResponse($returnUrl);
        }
        if ($token === null || $token === '') {
            return new RedirectResponse(self::hostedUrl($widgetOrigin
                ?? throw new RuntimeException('TLY Pay release configuration is unavailable'), $paymentId));
        }
        return new RedirectResponse(rtrim($salesChannelUrl, '/') . self::HANDOFF_PATH . '?'
            . http_build_query(['token' => $token, 'return' => $returnUrl,
                'mode' => $embeddedIntent ? 'embedded' : 'hosted'], '', '&', PHP_QUERY_RFC3986));
    }

    public function finalize(Request $request, PaymentTransactionStruct $transaction,
        Context $context): void
    {
        $txId = $transaction->getOrderTransactionId();
        try {
            $this->methodId($txId, $context);
            $intent = $this->intent($txId);
            $payment = $this->service($this->authority, PaymentAuthorityService::class)
                ->readCurrent($intent, $context);
            $paidClaimed = $this->synchronizer->claimPaid($intent, $payment);
            $this->db->transactional(
                fn (): string => $this->synchronizer->applyLocked($intent, $payment, $context,
                    $paidClaimed)
            );
        } catch (Throwable $e) {
            if (isset($intent, $paidClaimed) && $paidClaimed) {
                try {
                    $this->synchronizer->reviewClaim($intent);
                } catch (Throwable $claimError) {
                    $this->logger->warning('TLY Pay settlement claim review deferred', [
                        'orderTransactionId' => $txId, 'exceptionType' => $claimError::class,
                    ]);
                }
            }
            // Shopware marks the transaction failed when finalize throws. The durable Webhook
            // can retry authority and native settlement without trusting browser parameters.
            $this->logger->warning('TLY Pay return reconciliation deferred', [
                'orderTransactionId' => $txId, 'exceptionType' => $e::class,
            ]);
        }
    }

    /**
     * An expired, cancelled, or review Payment cannot be reused by Complete payment, so pay()
     * fails and Shopware marks the transaction failed and offers another attempt. A payable
     * Payment launches (a token for the embedded handoff, '' for Hosted Checkout); any other outcome
     * returns to Shopware.
     */
    private static function nextStep(string $status, string $outcome, ?string $token): string
    {
        if (in_array($status, ['expired', 'cancelled', 'review_required'], true)) {
            return 'fail';
        }
        return $outcome === 'synchronized' && $token !== null ? 'launch' : 'return';
    }

    /**
     * Services that need release constants or the settings key resolve here, inside the
     * payment try blocks: Shopware builds every payment handler for each cart and checkout.
     *
     * @template T of object
     * @param Closure(): T $factory
     * @param class-string<T> $class
     * @return T
     */
    private function service(Closure $factory, string $class): object
    {
        $service = $factory();
        if (!$service instanceof $class) {
            throw new RuntimeException('TLY Pay service is unavailable');
        }
        return $service;
    }

    private function methodId(string $txId, Context $context): string
    {
        if (!Uuid::isValid($txId) || $context->getVersionId() !== Defaults::LIVE_VERSION) {
            throw new InvalidArgumentException('Live Shopware transaction is required');
        }
        $row = $this->db->fetchAssociative('SELECT LOWER(HEX(t.`payment_method_id`)) AS `method_id`, '
            . 'm.`handler_identifier` FROM `order_transaction` t '
            . 'INNER JOIN `payment_method` m ON m.`id` = t.`payment_method_id` '
            . 'WHERE t.`id` = ? AND t.`version_id` = ?', [
                Uuid::fromHexToBytes($txId), Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
            ]);
        if ($row === false || !Uuid::isValid($row['method_id'])
            || $row['handler_identifier'] !== self::class) {
            throw new RuntimeException('OrderTransaction does not use TLY Pay');
        }
        return $row['method_id'];
    }

    /** @return array<string, mixed> */
    private function intent(string $txId, ?string $paymentId = null): array
    {
        $intent = $this->intents->getByTransaction($txId, Defaults::LIVE_VERSION);
        if ($intent === null || $intent['payment_id'] === null
            || ($paymentId !== null && $intent['payment_id'] !== $paymentId)) {
            throw new RuntimeException('OrderTransaction Payment association is unavailable');
        }
        return $intent;
    }
}
