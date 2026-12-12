<?php declare(strict_types=1);

namespace TlyPay\Controller;

use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;
use TlyPay\Connection\ConnectFlow;

/**
 * The callback registered for Shopware (`/tly-pay/connect/return` on the Sales Channel domain). It
 * needs no session: it forwards `state` and `code` into the Administration of the pending
 * authorization, where the user who started completes it. Without a pending authorization the window
 * is unknown: the page relays `connection_expired` and closes a popup, and a tab that stays open goes
 * on to the Administration page, so no dead page stays in the popup.
 */
#[Route(defaults: ['_routeScope' => ['storefront']])]
final readonly class ConnectReturnController
{
    public function __construct(private ConnectFlow $flow, private TranslatorInterface $translator,
        private UrlGeneratorInterface $router)
    {
    }

    #[Route(path: '/tly-pay/connect/return', name: 'frontend.tly-pay.connect.return',
        options: ['seo' => false], defaults: ['_noStore' => true], methods: ['GET'])]
    public function return(Request $request, SalesChannelContext $context): Response
    {
        $state = $request->query->get('state');
        $code = $request->query->get('code');
        try {
            $target = is_string($state) ? $this->flow->returnTarget($context->getSalesChannelId(), $state,
                is_string($code) ? $code : '', $context->getContext()) : null;
        } catch (Throwable) {
            $target = null;
        }
        if ($target !== null) {
            return new RedirectResponse($target, Response::HTTP_FOUND,
                ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
        }
        return new Response(ConnectFlow::unknownWindowPage($context->getSalesChannelId(),
            $this->router->generate('administration.index', [], UrlGeneratorInterface::ABSOLUTE_URL),
            $this->translator->trans('tlyPay.connect.expired')), Response::HTTP_OK,
            ['Cache-Control' => 'no-store', 'Content-Type' => 'text/html; charset=utf-8',
                'Referrer-Policy' => 'no-referrer']);
    }
}
