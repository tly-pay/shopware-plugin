<?php declare(strict_types=1);

namespace TlyPay\Checkout;

/**
 * The checkout icons the merchant chooses. The options are the fixed catalog of coins TLY Pay supports,
 * then any other mark the Store accepts in Store order, then any other selected mark. Each asset of the
 * Store's `payment_assets` maps to a mark (`USDT0` shares `usdt`, any other symbol uses its lowercase
 * symbol), so USDT and USDT0 show one Tether icon. Checkout shows every selected mark in option order,
 * whether or not the Store accepts it; while no selection was saved, the selection is every mark the
 * Store accepts.
 */
final class CheckoutIcons
{
    /** Coins TLY Pay supports, in the order checkout shows their icons. */
    public const CATALOG = ['usdt', 'usdc', 'dai', 'eth', 'btc', 'bnb', 'pol', 'trx', 'ltc'];
    private const MARK = '/\A[a-z0-9_]{1,32}\z/D';
    /** Symbols that use another asset's mark, as the platform's icon keys do: USDT0 (Arbitrum One) is Tether USD. */
    private const ASSET_MARKS = ['USDT0' => 'usdt'];
    private const COINS_DIR = __DIR__ . '/../Resources/public/coins/';

    /**
     * One option per mark in the order checkout shows the icons: the catalog, the Store's other marks
     * in Store order, then other selected marks, so every selected mark stays listed and can be
     * unchecked. The label is the uppercase mark (`USDT` also covers USDT0), the file is the bundled
     * artwork of the mark or the generic coin, and `accepted` tells whether the Store accepts it now.
     *
     * @param list<array{symbol: string, name: string, networks: list<string>}> $assets
     * @param array<mixed> $selected
     * @return list<array{mark: string, label: string, file: string, accepted: bool}>
     */
    public static function options(array $assets, array $selected = []): array
    {
        $accepted = self::storeMarks($assets);
        $options = [];
        foreach (array_unique([...self::CATALOG, ...$accepted, ...self::sanitize($selected)]) as $mark) {
            $options[] = [
                'mark' => $mark,
                'label' => strtoupper($mark),
                'file' => 'coins/' . (is_file(self::COINS_DIR . $mark . '.svg') ? $mark : 'coin') . '.svg',
                'accepted' => in_array($mark, $accepted, true),
            ];
        }
        return $options;
    }

    /**
     * The marks the Store accepts now, in option order: catalog marks first, then the others in Store
     * order. This is the selection while none was saved and the one "Sync with TLY Pay store" saves.
     *
     * @param list<array{symbol: string, name: string, networks: list<string>}> $assets
     * @return list<string>
     */
    public static function accepted(array $assets): array
    {
        $accepted = self::storeMarks($assets);
        return array_values(array_intersect(array_unique([...self::CATALOG, ...$accepted]), $accepted));
    }

    /**
     * The selection in effect: the saved one, which may be empty, or every accepted mark while none
     * was saved.
     *
     * @param list<string>|null $saved
     * @param list<array{symbol: string, name: string, networks: list<string>}> $assets
     * @return list<string>
     */
    public static function selection(?array $saved, array $assets): array
    {
        return $saved ?? self::accepted($assets);
    }

    /**
     * The icons checkout shows: every selected option, accepted by the Store or not, in option order.
     *
     * @param list<array{symbol: string, name: string, networks: list<string>}> $assets
     * @param list<string> $selected
     * @return list<array{mark: string, label: string, file: string, accepted: bool}>
     */
    public static function shown(array $assets, array $selected): array
    {
        return array_values(array_filter(self::options($assets, $selected),
            static fn (array $option): bool => in_array($option['mark'], $selected, true)));
    }

    /**
     * The labels the coin names sentence lists, which always agrees with the icons: the labels of the
     * icons shown or, while no icon is selected, of the marks the Store accepts. Empty when the Store
     * accepts none either; checkout then shows the generic sentence.
     *
     * @param list<array{symbol: string, name: string, networks: list<string>}> $assets
     * @param list<string> $selected
     * @return list<string>
     */
    public static function coinLabels(array $assets, array $selected): array
    {
        $labels = array_column(self::shown($assets, $selected), 'label');
        return $labels !== [] ? $labels : array_map('strtoupper', self::accepted($assets));
    }

    /**
     * A submitted selection as it is saved: lowercase marks matching `[a-z0-9_]{1,32}`, the first of
     * each, in the submitted order. Other entries are dropped.
     *
     * @param array<mixed> $marks
     * @return list<string>
     */
    public static function sanitize(array $marks): array
    {
        $clean = [];
        foreach ($marks as $mark) {
            $mark = is_string($mark) ? strtolower(trim($mark)) : '';
            if (preg_match(self::MARK, $mark) === 1 && !in_array($mark, $clean, true)) {
                $clean[] = $mark;
            }
        }
        return $clean;
    }

    /**
     * The saved selection of a stored setting value (a JSON list string), or null when none was saved
     * or the value cannot be read.
     *
     * @return list<string>|null
     */
    public static function decode(mixed $stored): ?array
    {
        $marks = is_string($stored) ? json_decode($stored, true) : null;
        return is_array($marks) && array_is_list($marks) ? self::sanitize($marks) : null;
    }

    /**
     * Marks of the payable assets, the first of each, in Store order. A symbol whose mark is not a
     * valid mark is skipped; it would also name a file outside the coins directory.
     *
     * @param list<array{symbol: string, name: string, networks: list<string>}> $assets
     * @return list<string>
     */
    private static function storeMarks(array $assets): array
    {
        $marks = [];
        foreach ($assets as $asset) {
            $mark = self::ASSET_MARKS[strtoupper($asset['symbol'])] ?? strtolower($asset['symbol']);
            if (preg_match(self::MARK, $mark) === 1 && !in_array($mark, $marks, true)) {
                $marks[] = $mark;
            }
        }
        return $marks;
    }
}
