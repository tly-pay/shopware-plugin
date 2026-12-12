<?php declare(strict_types=1);

namespace TlyPay\Controller;

use DomainException;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Messenger\MessageBusInterface;
use Throwable;
use TlyPay\Webhook\ConnectionCheck;
use TlyPay\Webhook\ConnectionCheckAnswer;
use TlyPay\Webhook\SignedEvent;
use TlyPay\Webhook\EventReconcileMessage;
use TlyPay\Webhook\WebhookIntakeService;

/**
 * Accepts bounded, signed Storefront callbacks without a browser Session. A stored, ignored or
 * duplicate Event answers `204`, a connection check `200` with its signed answer, invalid Payment
 * fields of a known Payment or a malformed check `400`, a request that fails header, timestamp,
 * signature or envelope verification `401` and a temporary failure `503`.
 */
#[Route(defaults: ['_routeScope' => ['storefront']])]
final readonly class WebhookController
{
    public function __construct(private WebhookIntakeService $intake,
        private MessageBusInterface $bus, private LoggerInterface $logger)
    {
    }

    #[Route(path: '/tly-pay/webhook/{salesChannelId}/{selector}',
        name: 'frontend.tly-pay.webhook.ready', defaults: ['_noStore' => true], methods: ['GET'])]
    public function ready(Request $request, SalesChannelContext $context,
        string $salesChannelId, string $selector): Response
    {
        $routeStatus = $this->routeStatus($request, $context, $salesChannelId, $selector);
        if ($routeStatus !== Response::HTTP_NO_CONTENT) {
            return self::reply($routeStatus);
        }
        return self::reply(Response::HTTP_NO_CONTENT, ['X-TLY-Webhook-Route' => 'ready']);
    }

    #[Route(path: '/tly-pay/webhook/{salesChannelId}/{selector}',
        name: 'frontend.tly-pay.webhook.receive', defaults: ['_noStore' => true], methods: ['POST'])]
    public function receive(Request $request, SalesChannelContext $context,
        string $salesChannelId, string $selector): Response
    {
        $routeStatus = $this->routeStatus($request, $context, $salesChannelId, $selector);
        if ($routeStatus !== Response::HTTP_NO_CONTENT) {
            return self::reply($routeStatus);
        }
        $length = $request->headers->get('Content-Length');
        if ($length !== null && (preg_match('/\A(?:0|[1-9][0-9]*)\z/D', $length) !== 1
            || strlen($length) > 10 || (int) $length > SignedEvent::MAX_BODY_BYTES)) {
            return self::reply(Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }
        $stream = $request->getContent(true);
        $raw = is_resource($stream) ? stream_get_contents($stream, SignedEvent::MAX_BODY_BYTES + 1) : false;
        if (!is_string($raw) || strlen($raw) > SignedEvent::MAX_BODY_BYTES) {
            return self::reply(Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }
        $eventId = $request->headers->all('X-TLY-Webhook-Id');
        $timestamp = $request->headers->all('X-TLY-Webhook-Timestamp');
        $signature = $request->headers->all('X-TLY-Webhook-Signature');
        if (count($eventId) !== 1 || count($timestamp) !== 1 || count($signature) !== 1) {
            return self::reply(Response::HTTP_UNAUTHORIZED);
        }
        try {
            $received = $this->intake->receive($salesChannelId, $selector, $request->getUri(), $raw,
                $eventId[0], $timestamp[0], $signature[0], $context->getContext(), time());
        } catch (DomainException) {
            // Invalid Payment fields of a known local Payment never become valid on retry.
            return self::reply(Response::HTTP_BAD_REQUEST);
        } catch (InvalidArgumentException) {
            return self::reply(Response::HTTP_UNAUTHORIZED);
        } catch (Throwable) {
            return self::reply(Response::HTTP_SERVICE_UNAVAILABLE);
        }
        if ($received instanceof ConnectionCheckAnswer) {
            // Sent byte for byte: the acknowledgment signs this exact body.
            return new Response($received->body, Response::HTTP_OK, [
                'Content-Type' => 'application/json',
                'Cache-Control' => 'no-store',
                ConnectionCheck::ACK_HEADER => $received->ack,
            ]);
        }
        if ($received !== null) {
            try {
                $this->bus->dispatch(new EventReconcileMessage($received['id']));
            } catch (Throwable $e) {
                // The Event is stored as pending; Event recovery dispatches it again.
                $this->logger->error('TLY Pay stored Webhook Event could not be queued', [
                    'event_id' => $eventId[0], 'error' => $e::class,
                ]);
            }
        }
        return self::reply(Response::HTTP_NO_CONTENT);
    }

    private function routeStatus(Request $request, SalesChannelContext $context,
        string $salesChannelId, string $selector): int
    {
        if ($context->getSalesChannelId() !== $salesChannelId) {
            return Response::HTTP_NOT_FOUND;
        }
        try {
            $this->intake->ready($salesChannelId, $selector, $request->getUri(), $context->getContext());
            return Response::HTTP_NO_CONTENT;
        } catch (InvalidArgumentException) {
            return Response::HTTP_NOT_FOUND;
        } catch (Throwable) {
            return Response::HTTP_SERVICE_UNAVAILABLE;
        }
    }

    /** @param array<string, string> $headers */
    private static function reply(int $status, array $headers = []): Response
    {
        $body = $status === Response::HTTP_NO_CONTENT ? '' : Response::$statusTexts[$status];
        return new Response($body, $status, ['Cache-Control' => 'no-store', ...$headers]);
    }
}
