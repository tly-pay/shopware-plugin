<?php declare(strict_types=1);

namespace TlyPay\Connection;

use RuntimeException;

/**
 * One failed Public API request. The exception code is the HTTP status (0 without a response), the
 * public code is TLY Pay's stable `err` value or a transport classification, and `retryable` says
 * whether the same request may succeed later without any change (408, 425, 429, 5xx, transport).
 */
final class ApiError extends RuntimeException
{
    public function __construct(
        public readonly string $publicCode,
        public readonly bool $retryable,
        int $httpStatus = 0,
        public readonly ?int $retryAfterSecs = null,
        string $message = 'Public API request failed'
    ) {
        parent::__construct($message, $httpStatus);
    }

    /** Reads a `Retry-After` header as a non-negative delay; unparseable values are ignored. */
    public static function retryAfterSecs(?string $header, int $nowSecs): ?int
    {
        $header = $header === null ? '' : trim($header);
        if ($header === '') {
            return null;
        }
        if (preg_match('/\A[0-9]{1,9}\z/D', $header) === 1) {
            return (int) $header;
        }
        $at = strtotime($header);
        return $at === false ? null : max(0, $at - $nowSecs);
    }
}
