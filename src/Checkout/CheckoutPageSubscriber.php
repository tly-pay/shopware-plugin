<?php declare(strict_types=1);

namespace TlyPay\Checkout;

use Closure;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Struct\ArrayStruct;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Page\Account\Order\AccountEditOrderPageLoadedEvent;
use Shopware\Storefront\Page\Checkout\Confirm\CheckoutConfirmPageLoadedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Throwable;
use TlyPay\Connection\StoreBindingRepository;
use TlyPay\Payment\CheckoutSettings;
use TlyPay\Payment\TlyPaymentHandler;
use TlyPay\Site;

/**
 * Adds the `tlyPay` page extension on the checkout confirm and after-order payment pages: the checkout
 * icons the merchant selected for the payment method list, whether the coin names are shown under the
 * title with the labels that sentence lists and, while crypto payment is selected in embedded mode, the
 * public configuration of the checkout script that preloads and opens the Widget.
 */
final readonly class CheckoutPageSubscriber implements EventSubscriberInterface
{
    public const EXTENSION = 'tlyPay';
    /** Widget close outcomes that send the customer on to the order. */
    public const PAID_STATUSES = ['paid', 'overpaid'];

    /** @param Closure(): StoreBindingRepository $bindings */
    public function __construct(
        private Closure $bindings,
        private CheckoutSettings $settings,
        private LoggerInterface $logger,
        private Site $site,
        private ?int $widgetActionTimeoutSecs
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            CheckoutConfirmPageLoadedEvent::class => 'onPage',
            AccountEditOrderPageLoadedEvent::class => 'onPage',
        ];
    }

    public function onPage(CheckoutConfirmPageLoadedEvent|AccountEditOrderPageLoadedEvent $event): void
    {
        $page = $event->getPage();
        $offered = false;
        foreach ($page->getPaymentMethods() as $method) {
            $offered = $offered || $method->getHandlerIdentifier() === TlyPaymentHandler::class;
        }
        if (!$offered) {
            return;
        }
        $data = $this->data($event->getSalesChannelContext());
        if ($data !== null) {
            $page->addExtension(self::EXTENSION, new ArrayStruct($data));
        }
    }

    /** @return array<string, mixed>|null */
    public function data(SalesChannelContext $context): ?array
    {
        try {
            $bindings = ($this->bindings)();
            $binding = $bindings instanceof StoreBindingRepository
                ? $bindings->get($context->getSalesChannelId(), $context->getContext()) : null;
        } catch (Throwable $e) {
            $this->logger->warning('TLY Pay checkout presentation is unavailable', ['exceptionType' => $e::class]);
            return null;
        }
        if ($binding === null) {
            return null;
        }
        $salesChannelId = $context->getSalesChannelId();
        $assets = $binding['payment_assets'];
        $icons = $this->settings->icons($salesChannelId, $assets);
        $data = [
            'icons' => CheckoutIcons::shown($assets, $icons),
            'coinNames' => $this->settings->coinNames($salesChannelId),
            'coinLabels' => CheckoutIcons::coinLabels($assets, $icons),
            'embedded' => null,
        ];
        $selected = $context->getPaymentMethod()->getHandlerIdentifier() === TlyPaymentHandler::class;
        $widgetOrigin = $this->site->widgetOrigin();
        if ($selected && $widgetOrigin !== null && $this->widgetActionTimeoutSecs !== null
            && $this->settings->mode($salesChannelId) === CheckoutSettings::EMBEDDED) {
            $data['embedded'] = [
                'scriptUrl' => rtrim($widgetOrigin, '/') . '/widget/crypto-pay.js',
                'timeoutMs' => $this->widgetActionTimeoutSecs * 1000,
                'paidStatuses' => self::PAID_STATUSES,
                'header' => TlyPaymentHandler::EMBEDDED_HEADER,
                'handoffPath' => TlyPaymentHandler::HANDOFF_PATH,
            ];
        }
        return $data;
    }
}
