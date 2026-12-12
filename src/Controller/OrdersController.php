<?php declare(strict_types=1);

namespace TlyPay\Controller;

use InvalidArgumentException;
use Shopware\Core\Framework\Context;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use TlyPay\Admin\OrdersView;

/** Administration Orders tab: list, detail and Reconcile of crypto payment orders. */
#[Route(defaults: ['_routeScope' => ['api']])]
final readonly class OrdersController
{
    public function __construct(private OrdersView $orders)
    {
    }

    #[Route(path: '/api/_action/tly-pay/orders', name: 'api.action.tly-pay.orders.list',
        defaults: ['auth_required' => true, '_acl' => ['order:read']], methods: ['GET'])]
    public function list(Request $request): Response
    {
        try {
            $list = $this->orders->list((string) $request->query->get('sales_channel_id', ''),
                (string) $request->query->get('status', 'all'), (int) $request->query->get('page', '1'));
        } catch (InvalidArgumentException) {
            throw new BadRequestHttpException('Invalid TLY Pay orders request');
        }
        return new JsonResponse($list, Response::HTTP_OK, ['Cache-Control' => 'no-store']);
    }

    #[Route(path: '/api/_action/tly-pay/orders/{transactionId}', name: 'api.action.tly-pay.orders.detail',
        requirements: ['transactionId' => '[0-9a-f]{32}'],
        defaults: ['auth_required' => true, '_acl' => ['order:read']], methods: ['GET'])]
    public function detail(string $transactionId, Context $context): Response
    {
        $detail = $this->orders->detail($transactionId, $context)
            ?? throw new NotFoundHttpException('No TLY Pay payment is linked to this order');
        return new JsonResponse($detail, Response::HTTP_OK, ['Cache-Control' => 'no-store']);
    }

    #[Route(path: '/api/_action/tly-pay/orders/{transactionId}/reconcile', name: 'api.action.tly-pay.orders.reconcile',
        requirements: ['transactionId' => '[0-9a-f]{32}'],
        defaults: ['auth_required' => true, '_acl' => ['order:update']], methods: ['POST'])]
    public function reconcile(string $transactionId, Context $context): Response
    {
        return new JsonResponse(['result' => $this->orders->reconcile($transactionId, $context)],
            Response::HTTP_OK, ['Cache-Control' => 'no-store']);
    }
}
