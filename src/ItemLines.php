<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooBundles;

use InvalidArgumentException;

/**
 * The admin's text form of a bundle's items, one per line: `product ID, quantity[, optional]`, e.g.
 * `42, 2` or `57, 1, optional`. Blank lines are skipped.
 */
final class ItemLines
{
    public const OPTIONAL = 'optional';

    /**
     * @return list<Item>
     * @throws InvalidArgumentException naming the first line that can't be read
     */
    public static function parse(string $text): array
    {
        $items = [];
        foreach (preg_split('/\R/', $text) ?: [] as $index => $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $parts = array_map(trim(...), explode(',', $line));
            $number = $index + 1;
            $optional = ($parts[2] ?? '') === self::OPTIONAL;
            if (count($parts) > 3 || (isset($parts[2]) && !$optional)
                || preg_match('/^\d+$/', $parts[0]) !== 1 || preg_match('/^\d+$/', $parts[1] ?? '1') !== 1) {
                throw new InvalidArgumentException("Line {$number} isn't \"product ID, quantity\" or \"product ID, quantity, optional\": {$line}");
            }
            try {
                $items[] = new Item((int) $parts[0], (int) ($parts[1] ?? '1'), $optional);
            } catch (InvalidArgumentException $e) {
                throw new InvalidArgumentException("Line {$number}: {$e->getMessage()}", 0, $e);
            }
        }

        return $items;
    }

    /** @param list<Item> $items */
    public static function format(array $items): string
    {
        return implode("\n", array_map(
            static fn(Item $item): string => "{$item->productId}, {$item->quantity}" . ($item->optional ? ', ' . self::OPTIONAL : ''),
            $items,
        ));
    }
}
