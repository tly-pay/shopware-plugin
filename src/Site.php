<?php declare(strict_types=1);

namespace TlyPay;

use InvalidArgumentException;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * The TLY Pay site of this installation, chosen in Settings > Advanced: the packaged site (`standard`,
 * the default) or the packaged shared test site (`test`). Every API call, consent and account link,
 * Widget script and Hosted URL reads its Origin here when it is used, so running workers follow a switch.
 * Without the settings storage (packaging checks, CLI) or with a missing or unknown stored value the
 * standard site is in effect; a null Origin means the release file is incomplete.
 */
final readonly class Site
{
    public const STANDARD = 'standard';
    public const TEST = 'test';
    public const MODES = [self::STANDARD, self::TEST];
    public const CONFIG_KEY = 'TlyPay.site.mode';

    public function __construct(
        private ?SystemConfigService $config,
        private ?string $apiOrigin,
        private ?string $consoleOrigin,
        private ?string $widgetOrigin,
        private ?string $testApiOrigin = null,
        private ?string $testConsoleOrigin = null,
        private ?string $testWidgetOrigin = null
    ) {
    }

    public function mode(): string
    {
        return $this->config?->get(self::CONFIG_KEY) === self::TEST ? self::TEST : self::STANDARD;
    }

    /** Saves the site for the whole installation; saved connections are kept. */
    public function save(string $mode): void
    {
        if ($this->config === null || !in_array($mode, self::MODES, true)) {
            throw new InvalidArgumentException('Invalid TLY Pay site');
        }
        $this->config->set(self::CONFIG_KEY, $mode);
    }

    public function apiOrigin(): ?string
    {
        return $this->mode() === self::TEST ? $this->testApiOrigin : $this->apiOrigin;
    }

    public function consoleOrigin(): ?string
    {
        return $this->mode() === self::TEST ? $this->testConsoleOrigin : $this->consoleOrigin;
    }

    public function widgetOrigin(): ?string
    {
        return $this->mode() === self::TEST ? $this->testWidgetOrigin : $this->widgetOrigin;
    }
}
