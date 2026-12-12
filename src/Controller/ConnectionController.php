<?php declare(strict_types=1);

namespace TlyPay\Controller;

use InvalidArgumentException;
use RuntimeException;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use TlyPay\Checkout\CheckoutIcons;
use TlyPay\Connection\ConnectFlow;
use TlyPay\Connection\ConnectionError;
use TlyPay\Connection\ConnectionService;
use TlyPay\Payment\CheckoutSettings;
use TlyPay\Site;

/**
 * Administration actions of the TLY Pay page. Every answer is `no-store`; outcomes the page shows are
 * returned as a stable `result` code, never as Secret values.
 */
#[Route(defaults: ['_routeScope' => ['api']])]
final readonly class ConnectionController
{
    public function __construct(
        private ConnectFlow $flow,
        private ConnectionService $connections,
        private CheckoutSettings $settings,
        private UrlGeneratorInterface $router,
        private Site $site
    ) {
    }

    /**
     * Rechecks the saved connection, as the WooCommerce Settings tab does, and returns its view with the
     * checkout settings: the icon selection in effect, one icon option per catalog coin and other mark
     * (also without a connection, when none is accepted) and the coin names switch.
     */
    #[Route(path: '/api/_action/tly-pay/connection', name: 'api.action.tly-pay.connection.status',
        defaults: ['auth_required' => true, '_acl' => ['system_config:read']], methods: ['GET'])]
    public function status(Request $request, Context $context): Response
    {
        $salesChannelId = self::string($request->query->all(), 'sales_channel_id');
        try {
            if ($this->connections->releaseComplete()) {
                $this->connections->refresh($salesChannelId, $context);
            }
            $status = $this->connections->status($salesChannelId, $context);
        } catch (InvalidArgumentException|RuntimeException $e) {
            $status = ['connected' => false, 'state' => 'warn', 'unverified' => false,
                'last_err' => $e instanceof ConnectionError ? $e->publicCode : 'connection_invalid'];
        }
        $assets = ($status['connected'] ?? false) === true ? ($status['payment_assets'] ?? []) : [];
        $icons = $this->settings->icons($salesChannelId, $assets);
        return self::json($status + [
            'release_complete' => $this->connections->releaseComplete(),
            'console_origin' => $this->site->consoleOrigin(),
            'checkout_mode' => $this->settings->mode($salesChannelId),
            'checkout_icons' => $icons,
            'checkout_icon_options' => CheckoutIcons::options($assets, $icons),
            'checkout_coin_names' => $this->settings->coinNames($salesChannelId),
            'site_mode' => $this->site->mode(),
        ]);
    }

    /** Connection states of every Sales Channel for the dashboard banner; no API request. */
    #[Route(path: '/api/_action/tly-pay/connections', name: 'api.action.tly-pay.connection.overview',
        defaults: ['auth_required' => true, '_acl' => ['system_config:read']], methods: ['GET'])]
    public function overview(Context $context): Response
    {
        $states = [];
        foreach ($this->connections->salesChannelIds() as $salesChannelId) {
            try {
                $states[$salesChannelId] = $this->connections->status($salesChannelId, $context)['state'];
            } catch (InvalidArgumentException|RuntimeException) {
                $states[$salesChannelId] = 'warn';
            }
        }
        return self::json(['connections' => $states, 'release_complete' => $this->connections->releaseComplete()]);
    }

    #[Route(path: '/api/_action/tly-pay/connect/start', name: 'api.action.tly-pay.connect.start',
        defaults: ['auth_required' => true, '_acl' => ['system_config:update']], methods: ['POST'])]
    public function start(Request $request, Context $context): Response
    {
        $body = self::body($request, ['domain_id', 'popup', 'sales_channel_id']);
        try {
            $url = $this->flow->start($body['sales_channel_id'], $body['domain_id'], self::userId($context),
                $this->router->generate('administration.index', [], UrlGeneratorInterface::ABSOLUTE_URL),
                $body['popup'] === '1', $context);
        } catch (ConnectionError $err) {
            return self::json(['result' => $err->publicCode]);
        }
        return self::json(['redirect_url' => $url]);
    }

    /** Completes with the callback `code` (empty when the merchant cancelled). */
    #[Route(path: '/api/_action/tly-pay/connect/complete', name: 'api.action.tly-pay.connect.complete',
        defaults: ['auth_required' => true, '_acl' => ['system_config:update']], methods: ['POST'])]
    public function complete(Request $request, Context $context): Response
    {
        $body = self::body($request, ['code', 'sales_channel_id', 'state']);
        return self::json($this->flow->complete($body['sales_channel_id'], $body['state'], $body['code'],
            self::userId($context), $context));
    }

    /** Retries the exchange or validation of the same authorization. */
    #[Route(path: '/api/_action/tly-pay/connect/retry', name: 'api.action.tly-pay.connect.retry',
        defaults: ['auth_required' => true, '_acl' => ['system_config:update']], methods: ['POST'])]
    public function retry(Request $request, Context $context): Response
    {
        $body = self::body($request, ['sales_channel_id', 'state']);
        return self::json($this->flow->complete($body['sales_channel_id'], $body['state'], null,
            self::userId($context), $context));
    }

    #[Route(path: '/api/_action/tly-pay/connection/disconnect', name: 'api.action.tly-pay.connection.disconnect',
        defaults: ['auth_required' => true, '_acl' => ['system_config:update', 'system_config:delete']],
        methods: ['POST'])]
    public function disconnect(Request $request): Response
    {
        $body = self::body($request, ['confirm', 'sales_channel_id']);
        if ($body['confirm'] !== '1') {
            return self::json(['result' => 'disconnect_unconfirmed']);
        }
        $this->connections->disconnect($body['sales_channel_id']);
        return self::json(['result' => 'disconnected']);
    }

    /**
     * Saves the Checkout panel: the mode, the coin names switch and the icon marks. A list of marks,
     * which may be empty, replaces the selection exactly after sanitizing, including marks the Store
     * does not accept now; `null` keeps the selection, which the page sends while it offers no icons.
     */
    #[Route(path: '/api/_action/tly-pay/settings', name: 'api.action.tly-pay.settings',
        defaults: ['auth_required' => true, '_acl' => ['system_config:update']], methods: ['POST'])]
    public function settings(Request $request): Response
    {
        $body = $request->toArray();
        $icons = $body['checkout_icons'] ?? null;
        $coinNames = $body['checkout_coin_names'] ?? null;
        if (!array_key_exists('checkout_icons', $body) || !is_bool($coinNames)
            || ($icons !== null && (!is_array($icons) || !array_is_list($icons) || count($icons) > 100))) {
            throw new BadRequestHttpException('Invalid TLY Pay request');
        }
        unset($body['checkout_icons'], $body['checkout_coin_names']);
        $body = self::fields($body, ['checkout_mode', 'sales_channel_id']);
        try {
            $this->settings->setMode($body['sales_channel_id'], $body['checkout_mode']);
        } catch (InvalidArgumentException) {
            return self::json(['result' => 'checkout_mode_invalid']);
        }
        if ($icons !== null) {
            $this->settings->setIcons($body['sales_channel_id'], $icons);
        }
        $this->settings->setCoinNames($body['sales_channel_id'], $coinNames);
        return self::json(['result' => 'checkout_saved']);
    }

    /**
     * "Sync with TLY Pay store": runs the connection check, which re-reads the Store, then saves the
     * marks the Store accepts now as the icon selection (`checkout_icons_synced`). A failed check
     * answers its result code and keeps the selection.
     */
    #[Route(path: '/api/_action/tly-pay/checkout-icons/sync', name: 'api.action.tly-pay.checkout-icons.sync',
        defaults: ['auth_required' => true, '_acl' => ['system_config:update']], methods: ['POST'])]
    public function syncIcons(Request $request, Context $context): Response
    {
        $salesChannelId = self::body($request, ['sales_channel_id'])['sales_channel_id'];
        if (!$this->connections->releaseComplete()) {
            return self::json(['result' => 'connection_unavailable']);
        }
        try {
            $this->connections->refresh($salesChannelId, $context);
            $code = $this->settings->syncIcons($salesChannelId, $this->connections->status($salesChannelId, $context));
        } catch (InvalidArgumentException|RuntimeException $e) {
            $code = $e instanceof ConnectionError ? $e->publicCode : 'connection_invalid';
        }
        return self::json(['result' => $code]);
    }

    /** Saves the TLY Pay site of the installation; saved connections are kept and reconnect on that site. */
    #[Route(path: '/api/_action/tly-pay/site', name: 'api.action.tly-pay.site',
        defaults: ['auth_required' => true, '_acl' => ['system_config:update']], methods: ['POST'])]
    public function site(Request $request): Response
    {
        $body = self::body($request, ['site_mode']);
        try {
            $this->site->save($body['site_mode']);
        } catch (InvalidArgumentException) {
            return self::json(['result' => 'site_invalid']);
        }
        return self::json(['result' => 'site_saved']);
    }

    private static function userId(Context $context): string
    {
        $source = $context->getSource();
        return $source instanceof AdminApiSource ? (string) $source->getUserId() : '';
    }

    /** @param list<string> $fields Exact sorted body fields. @return array<string, string> */
    private static function body(Request $request, array $fields): array
    {
        return self::fields($request->toArray(), $fields);
    }

    /** @param array<mixed> $body @param list<string> $fields Exact sorted string fields. @return array<string, string> */
    private static function fields(array $body, array $fields): array
    {
        $keys = array_keys($body);
        sort($keys);
        if ($keys !== $fields) {
            throw new BadRequestHttpException('Invalid TLY Pay request');
        }
        foreach ($fields as $field) {
            self::string($body, $field);
        }
        return $body;
    }

    /** @param array<mixed> $values */
    private static function string(array $values, string $field): string
    {
        if (!is_string($values[$field] ?? null) || strlen($values[$field]) > 1024) {
            throw new BadRequestHttpException('Invalid TLY Pay request');
        }
        return $values[$field];
    }

    /** @param array<string, mixed> $body */
    private static function json(array $body): JsonResponse
    {
        return new JsonResponse($body, Response::HTTP_OK, ['Cache-Control' => 'no-store']);
    }
}
