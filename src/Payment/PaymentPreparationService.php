<?php declare(strict_types=1);

namespace TlyPay\Payment;

use RuntimeException;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use TlyPay\Connection\ConnectionService;
use TlyPay\Connection\PublicApiClient;
use TlyPay\Connection\SalesChannelScope;
use TlyPay\Connection\StoreBindingRepository;
use TlyPay\Connection\StoreView;

/**
 * Reads one live transaction and the Sales Channel connection before creating or reopening its Payment.
 * A new Payment needs a ready connection whose Store is priced in the Sales Channel currency. A retry
 * of a transaction whose creating or bound intent belongs to the connected Store reopens that Payment
 * in the currency and precision it was created in, also after the Store changed its pricing currency
 * and the check withdrew the connection from new Payments (`currency_mismatch` or `fiat_required`). The order must still
 * match the intent. A new intent takes the current checkout mode; an existing intent keeps its mode.
 */
final readonly class PaymentPreparationService
{
    public function __construct(
        private EntityRepository $transactions,
        private SalesChannelScope $scope,
        private StoreBindingRepository $bindings,
        private PaymentCreationService $creation,
        private PaymentIntentRepository $intents,
        private CheckoutSettings $settings,
        private HttpClientInterface $http,
        private int $timeoutSecs,
        private int $maxResponseBytes
    ) {
    }

    public function prepare(string $txId, string $methodId, string $returnUrl,
        Context $context): string
    {
        if (!Uuid::isValid($txId) || !Uuid::isValid($methodId)
            || $context->getVersionId() !== Defaults::LIVE_VERSION) {
            throw new RuntimeException('Live Shopware transaction is required');
        }
        $criteria = new Criteria([$txId]);
        $criteria->addAssociation('order.currency');
        $criteria->addAssociation('stateMachineState');
        $tx = $this->transactions->search($criteria, $context)->getEntities()->first();
        if (!$tx instanceof OrderTransactionEntity || $tx->getId() !== $txId
            || $tx->getOrder() === null) {
            throw new RuntimeException('Shopware OrderTransaction is unavailable');
        }
        $salesChannelId = $tx->getOrder()->getSalesChannelId();
        $binding = $this->bindings->get($salesChannelId, $context);
        if ($binding === null) {
            throw new RuntimeException('Sales Channel payment connection is unavailable');
        }
        $saved = $this->intents->getByTransaction($txId, Defaults::LIVE_VERSION);
        $reopen = $saved !== null && in_array($saved['creation_state'], ['creating', 'bound'], true)
            && $saved['tly_store_id'] === $binding['store_id'];
        if ($reopen ? !ConnectionService::reopens($binding) : (!$binding['ready'] || !$binding['payments_ready'])) {
            throw new RuntimeException('Sales Channel payment connection is unavailable');
        }
        $selected = $this->scope->resolve($salesChannelId, $binding['domain_id'], $context);
        // PaymentPreflight then requires the order currency, precision and amount of the reopened intent.
        $store = $reopen ? StoreView::forIntent($binding, $selected['url'], $saved)
            : StoreView::fromBinding($binding, $selected['url'], $selected['currency']);
        $callbackUrl = rtrim($selected['url'], '/') . '/tly-pay/webhook/'
            . $salesChannelId . '/' . $binding['webhook_selector'];
        if ($binding['endpoint_url'] !== $callbackUrl) {
            throw new RuntimeException('Webhook Endpoint URL differs from selected Sales Channel');
        }
        $intent = PaymentPreflight::prepare($tx, $store, $binding['domain_id'],
            $selected['url'], $methodId,
            $this->settings->mode($salesChannelId) === CheckoutSettings::EMBEDDED);
        if (!PaymentIntent::sameOriginUrl($returnUrl, $intent->checkoutOrigin)) {
            throw new RuntimeException('Shopware return URL differs from the Sales Channel');
        }
        $api = new PublicApiClient($this->http, $binding['api_origin'], $binding['api_key'],
            $this->timeoutSecs, $this->maxResponseBytes);
        return $this->creation->createOrRecover($intent, $api);
    }
}
