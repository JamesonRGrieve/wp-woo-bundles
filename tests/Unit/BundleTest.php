<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooBundles\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use WooBundles\Bundle;
use WooBundles\Item;
use WooBundles\Pricing;

final class BundleTest extends TestCase
{
    public function testUnitsAreThoseOfTheRequiredAndTheChosenItems(): void
    {
        $bundle = new Bundle([new Item(42, 2), new Item(57, 3, true), new Item(58, 1, true)]);

        self::assertSame([42 => 2], $bundle->units());
        self::assertSame([42 => 2, 57 => 3], $bundle->units([57, 99]));
    }

    private static function kit(Pricing $pricing = Pricing::Sum, float $discount = 10.0): Bundle
    {
        return new Bundle([new Item(10, 2), new Item(11), new Item(12, 1, true)], $pricing, $discount);
    }

    /**
     * @param list<Item> $items
     * @return list<int>
     */
    private static function ids(array $items): array
    {
        return array_map(static fn(Item $item): int => $item->productId, $items);
    }

    public function testChosenHasRequiredItemsAndTheOptionalOnesPicked(): void
    {
        self::assertSame([10, 11], self::ids(self::kit()->chosen([])));
        self::assertSame([10, 11, 12], self::ids(self::kit()->chosen([12, 99])));
        self::assertSame([12], self::kit()->validChoices([99, 10, 12]), 'only optional items can be chosen');
    }

    public function testSumPricingAddsChosenItemsLessTheDiscount(): void
    {
        $prices = [10 => 5.0, 11 => 20.0, 12 => 7.5];

        self::assertSame(27.0, self::kit()->price($prices), '(2 × 5 + 20) less 10%');
        self::assertSame(33.75, self::kit()->price($prices, [12]));
        self::assertNull(self::kit()->price([10 => 5.0, 11 => null]), 'an item without a price leaves the bundle unpriced');
        self::assertNull(self::kit(Pricing::Fixed, 0.0)->price($prices), 'a fixed-price bundle keeps its own price');
    }

    public function testAvailableIsTheFewestWholeSetsTheComponentsAllow(): void
    {
        self::assertSame(3, self::kit()->available([10 => 7, 11 => 5]), 'seven of a two-per-set item make three sets');
        self::assertSame(0, self::kit()->available([10 => 7, 11 => 5, 12 => 0], [12]));
        self::assertSame(3, self::kit()->available([10 => 7, 11 => 5, 12 => 0]), 'an optional item not chosen doesn\'t limit it');
        self::assertNull(self::kit()->available([]), 'no stock-managed component: no limit');
        self::assertSame(0, self::kit()->available([10 => -4]), 'negative stock counts as none');
    }

    public function testRoundTripsThroughJson(): void
    {
        $bundle = self::kit();
        $back = Bundle::fromJson($bundle->toJson());

        self::assertNotNull($back);
        self::assertTrue($bundle->equals($back));
        self::assertFalse($bundle->equals(self::kit(Pricing::Sum, 5.0)));
    }

    public function testUnreadableJsonIsNoBundle(): void
    {
        self::assertNull(Bundle::fromJson(''));
        self::assertNull(Bundle::fromJson(null));
        self::assertNull(Bundle::fromJson('{"items":[]}'), 'no items');
        self::assertNull(Bundle::fromJson('{"items":[{"product":"x"}]}'));
        self::assertNull(Bundle::fromJson('not json'));
        self::assertSame(Pricing::Fixed, Bundle::fromJson('{"items":[{"product":3}]}')?->pricing, 'defaults fill what is missing');
    }

    /** @return iterable<string, array{0: callable(): mixed}> */
    public static function invalid(): iterable
    {
        yield 'no items' => [static fn(): Bundle => new Bundle([])];
        yield 'a product twice' => [static fn(): Bundle => new Bundle([new Item(1), new Item(1, 2)])];
        yield 'discount of 100%' => [static fn(): Bundle => new Bundle([new Item(1)], Pricing::Sum, 100.0)];
        yield 'negative discount' => [static fn(): Bundle => new Bundle([new Item(1)], Pricing::Sum, -1.0)];
        yield 'discount on a fixed price' => [static fn(): Bundle => new Bundle([new Item(1)], Pricing::Fixed, 5.0)];
        yield 'no product' => [static fn(): Item => new Item(0)];
        yield 'no quantity' => [static fn(): Item => new Item(1, 0)];
    }

    /** @param callable(): mixed $make */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalid')]
    public function testRefusesWhatCantBeSold(callable $make): void
    {
        $this->expectException(InvalidArgumentException::class);
        $make();
    }
}
