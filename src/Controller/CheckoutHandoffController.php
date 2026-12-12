<?php declare(strict_types=1);

namespace TlyPay\Controller;

use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Throwable;
use TlyPay\Payment\LaunchTokenRepository;
use TlyPay\Payment\PaymentIntent;
use TlyPay\Payment\TlyPaymentHandler;
use TlyPay\Site;

/**
 * Ends the redirect chain of an order placed by the checkout page script: resolves the short-lived
 * token of the same Sales Channel to the Payment the script opens in the Widget, its Hosted Checkout
 * fallback and Shopware's return URL for a paid close.
 */
#[Route(defaults: ['_routeScope' => ['storefront']])]
final readonly class CheckoutHandoffController
{
    public function __construct(private LaunchTokenRepository $tokens, private Site $site)
    {
    }

    #[Route(path: TlyPaymentHandler::HANDOFF_PATH, name: 'frontend.tly-pay.checkout.handoff',
        options: ['seo' => false], defaults: ['_noStore' => true], methods: ['GET'])]
    public function handoff(Request $request, SalesChannelContext $context): Response
    {
        try {
            $token = $request->query->get('token');
            $return = $request->query->get('return');
            $widgetOrigin = $this->site->widgetOrigin();
            if ($widgetOrigin === null || !is_string($token) || !is_string($return)
                || !PaymentIntent::sameOriginUrl($return, $request->getSchemeAndHttpHost())) {
                throw new \InvalidArgumentException('Invalid TLY Pay checkout handoff');
            }
            $paymentId = $this->tokens->resolve($context->getSalesChannelId(), $token);
            $body = ['payment_id' => $paymentId, 'return_url' => $return,
                'mode' => $request->query->get('mode') === 'embedded' ? 'embedded' : 'hosted',
                'hosted_url' => TlyPaymentHandler::hostedUrl($widgetOrigin, $paymentId)];
            $status = Response::HTTP_OK;
        } catch (Throwable) {
            [$body, $status] = [[], Response::HTTP_NOT_FOUND];
        }
        return new JsonResponse($body, $status, ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
    }
}
