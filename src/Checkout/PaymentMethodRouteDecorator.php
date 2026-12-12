<?php declare(strict_types=1);

namespace TlyPay\Checkout;

use Closure;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Payment\SalesChannel\AbstractPaymentMethodRoute;
use Shopware\Core\Checkout\Payment\SalesChannel\PaymentMethodRouteResponse;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;
use Throwable;
use TlyPay\Connection\ConnectionService;
use TlyPay\Payment\PaymentIntentRepository;
use TlyPay\Payment\TlyPaymentHandler;

/**
 * Lists the crypto payment method only while the Sales Channel connection can take payments in the
 * current currency. The checkout, after-order payment and Store API all read payment methods here,
 * so Shopware's own cart validation blocks a selected method that is not offered. After-order payment
 * (a request naming `orderId`, in the order's currency) also lists it while the order's latest
 * transaction has an open Payment of the connected Store in that currency, so Complete payment reopens
 * a Payment created before the Store changed its pricing currency; new Payments stay withheld.
 */
final class PaymentMethodRouteDecorator extends AbstractPaymentMethodRoute
{
    /** @param Closure(): ConnectionService $connections Resolved per request; it needs release constants. */
    public function __construct(
        private readonly AbstractPaymentMethodRoute $decorated,
        private readonly Closure $connections,
        private readonly LoggerInterface $logger,
        private readonly PaymentIntentRepository $intents
    ) {
    }

    public function getDecorated(): AbstractPaymentMethodRoute
    {
        return $this->decorated;
    }

    public function load(Request $request, SalesChannelContext $context, Criteria $criteria): PaymentMethodRouteResponse
    {
        $response = $this->decorated->load($request, $context, $criteria);
        $methods = $response->getPaymentMethods();
        foreach ($methods as $id => $method) {
            if ($method->getHandlerIdentifier() === TlyPaymentHandler::class && !$this->available($request, $context)) {
                $methods->remove($id);
            }
        }
        return $response;
    }

    private function available(Request $request, SalesChannelContext $context): bool
    {
        try {
            $connections = ($this->connections)();
            if (!$connections instanceof ConnectionService) {
                return false;
            }
            $salesChannelId = $context->getSalesChannelId();
            $currency = $context->getCurrency()->getIsoCode();
            if ($connections->available($salesChannelId, $currency, $context->getContext())) {
                return true;
            }
            $orderId = self::orderId($request);
            $storeId = $orderId === null ? null : $connections->reopenStore($salesChannelId, $context->getContext());
            return $storeId !== null && $this->intents->reopenable($orderId, $salesChannelId, $storeId, $currency);
        } catch (Throwable $e) {
            $this->logger->warning('TLY Pay checkout availability could not be read', ['exceptionType' => $e::class]);
            return false;
        }
    }

    /**
     * The order of an after-order payment request: the `orderId` route attribute of the account order
     * page, or the `orderId` body field of the order payment update and the Store API.
     */
    private static function orderId(Request $request): ?string
    {
        foreach ([$request->attributes->all(), $request->request->all()] as $values) {
            $orderId = $values['orderId'] ?? null;
            if (is_string($orderId) && Uuid::isValid($orderId)) {
                return strtolower($orderId);
            }
        }
        return null;
    }
}
