<?php declare(strict_types=1);

namespace TlyPay\Connection;

use InvalidArgumentException;

/**
 * A connection or Store validation outcome with a stable, non-sensitive code shown by the
 * Administration. `retryable` keeps a saved connection ready and asks for an earlier check.
 */
final class ConnectionError extends InvalidArgumentException
{
    public function __construct(
        public readonly string $publicCode,
        public readonly bool $retryable = false,
        public readonly ?int $retryAfterSecs = null,
        public readonly bool $rejected = false
    ) {
        parent::__construct($publicCode);
    }

    /**
     * Wraps an API failure, keeping its retry classification; a non-retryable 4xx is a definitive
     * rejection of the request.
     */
    public static function fromApi(ApiError $err, ?string $code = null): self
    {
        $status = $err->getCode();
        return new self($code ?? $err->publicCode, $err->retryable, $err->retryAfterSecs,
            !$err->retryable && $status >= 400 && $status < 500);
    }
}
