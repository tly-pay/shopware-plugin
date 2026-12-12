<?php declare(strict_types=1);

namespace TlyPay\Webhook;

use Closure;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskHandler;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Throwable;
use TlyPay\Connection\ConnectionService;
use TlyPay\Payment\OrderCancelledHandler;
use TlyPay\Payment\PaymentRecovery;

/**
 * Runs, on the native minutely Shopware schedule, a bounded retry of pending Event messages, a bounded
 * replay of creating Payment intents and the connection checks that are due (hourly, or earlier after
 * a transient API failure). One failing step never skips the others.
 */
#[AsMessageHandler(handles: EventRecoveryTask::class)]
final class EventRecoveryTaskHandler extends ScheduledTaskHandler
{
    /**
     * @param Closure(): EventRecovery $recovery Resolved per run: Shopware's task runner builds every handler.
     * @param Closure(): PaymentRecovery $payments Resolved per run like `$recovery`.
     * @param Closure(): ConnectionService $connections Resolved per run like `$recovery`.
     */
    public function __construct(EntityRepository $repository, LoggerInterface $logger,
        private readonly Closure $recovery, private readonly Closure $payments,
        private readonly Closure $connections)
    {
        parent::__construct($repository, $logger);
    }

    private readonly Closure $poller;
    private readonly ?int $batchSize;

    /** @param Closure(): OrderCancelledHandler $poller */
    public function setPaymentPoller(Closure $poller, ?int $batchSize): void
    {
        $this->poller = $poller;
        $this->batchSize = $batchSize;
    }

    public function run(): void
    {
        $failure = null;
        foreach ([
            fn () => $this->resolve($this->recovery, EventRecovery::class)->run(),
            fn () => $this->resolve($this->payments, PaymentRecovery::class)->run(Context::createCLIContext(), time()),
            fn () => $this->resolve($this->connections, ConnectionService::class)->checkDue(Context::createCLIContext(), time()),
            fn () => $this->resolve($this->poller, OrderCancelledHandler::class)
                ->poll(Context::createCLIContext(), time(), $this->batchSize ?? 0),
        ] as $step) {
            try {
                $step();
            } catch (Throwable $e) {
                $failure ??= $e;
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * @template T of object
     * @param Closure(): T $factory
     * @param class-string<T> $class
     * @return T
     */
    private function resolve(Closure $factory, string $class): object
    {
        $service = $factory();
        if (!$service instanceof $class) {
            throw new RuntimeException('TLY Pay scheduled service is unavailable');
        }
        return $service;
    }
}
