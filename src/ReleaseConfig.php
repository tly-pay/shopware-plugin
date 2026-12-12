<?php declare(strict_types=1);

namespace TlyPay;

/** Validates the public release constants that packaging writes into the plugin. */
final class ReleaseConfig
{
    public const FILE = __DIR__ . '/Resources/config/release-config.php';

    /** The packaged site, then the shared test site of Settings > Advanced (see Site). */
    private const ORIGINS = ['api_origin', 'console_origin', 'widget_origin',
        'test_api_origin', 'test_console_origin', 'test_widget_origin'];

    /** Inclusive ranges of the integer constants. */
    private const INTEGERS = [
        'connection_ttl_secs' => [60, 3600],
        'api_timeout_secs' => [1, 120],
        'api_max_response_bytes' => [1024, 1048576],
        'launch_ttl_secs' => [60, 3600],
        'widget_action_timeout_secs' => [5, 120],
        'webhook_tolerance_secs' => [1, 3600],
        'recovery_batch_size' => [1, 100],
        'recovery_retry_secs' => [60, 3600],
        'recovery_max_attempts' => [1, 100],
        'payment_recovery_delay_secs' => [30, 86400],
    ];

    /**
     * Container parameters for the services; every value is null when the generated file is
     * missing or invalid, so the dependent services fail closed when they are first used.
     *
     * @return array<string, string|int|null>
     */
    public static function parameters(string $file = self::FILE): array
    {
        $values = self::load($file);
        $parameters = [];
        foreach ([...self::ORIGINS, ...array_keys(self::INTEGERS)] as $key) {
            $parameters['tly_pay.release.' . $key] = $values[$key] ?? null;
        }
        return $parameters;
    }

    /** @return array<string, string|int>|null */
    public static function load(string $file): ?array
    {
        if (!is_file($file)) {
            return null;
        }
        $values = require $file;
        $expected = [...self::ORIGINS, ...array_keys(self::INTEGERS)];
        if (!is_array($values)) {
            return null;
        }
        $keys = array_keys($values);
        sort($keys);
        sort($expected);
        if ($keys !== $expected) {
            return null;
        }
        foreach (self::ORIGINS as $key) {
            if (!self::origin($values[$key])) {
                return null;
            }
        }
        foreach (self::INTEGERS as $key => [$min, $max]) {
            if (!is_int($values[$key]) || $values[$key] < $min || $values[$key] > $max) {
                return null;
            }
        }
        return $values;
    }

    public static function origin(mixed $value): bool
    {
        if (!is_string($value) || preg_match('#\Ahttps://([a-z0-9.-]+)\z#D', $value, $match) !== 1) {
            return false;
        }
        return filter_var($match[1], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false
            && filter_var($match[1], FILTER_VALIDATE_IP) === false && str_contains($match[1], '.');
    }
}
