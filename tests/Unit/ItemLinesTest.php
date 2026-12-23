<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooBundles\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use WooBundles\Item;
use WooBundles\ItemLines;

final class ItemLinesTest extends TestCase
{
    public function testParsesOneItemPerLine(): void
    {
        $items = ItemLines::parse("42, 2\n\n  57 ,1, optional \r\n61");

        self::assertEquals([new Item(42, 2), new Item(57, 1, true), new Item(61, 1)], $items);
    }

    public function testFormatsBackToTheSameText(): void
    {
        $text = "42, 2\n57, 1, optional";

        self::assertSame($text, ItemLines::format(ItemLines::parse($text)));
        self::assertSame([], ItemLines::parse("  \n"));
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function unreadable(): iterable
    {
        yield 'a name instead of an ID' => ['mug, 2', 'Line 1'];
        yield 'an unknown flag' => ["1, 1\n2, 1, maybe", 'Line 2'];
        yield 'a zero quantity' => ['3, 0', 'Line 1: A bundle item\'s quantity'];
        yield 'too many parts' => ['3, 1, optional, x', 'Line 1'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unreadable')]
    public function testNamesTheLineItCantRead(string $text, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        ItemLines::parse($text);
    }
}
