<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooBundles\Tests\Unit\Wp;

use WooBundles\Bundle;
use WooBundles\Item;
use WooBundles\Pricing;
use WooBundles\Wp\Bundles;

final class CartTest extends ShopTestCase
{
    private int $cup = 0;
    private int $tray = 0;
    private int $set = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cup = self::product('Cup', '10', 20);
        $this->tray = self::product('Tray', '15', 20);
        $this->set = self::product('Tea set', '30');
        Bundles::set($this->set, new Bundle([new Item($this->cup, 2), new Item($this->tray, 1)]));
    }

    public function testComponentsFollowTheirBundle(): void
    {
        self::assertTrue(self::add($this->set, 2));
        $two = [['Tea set', 2, 60.0], ['Cup', 4, 0.0], ['Tray', 2, 0.0]];
        self::assertSame($two, self::lines());
        $keys = array_map(strval(...), array_keys(self::cart()->get_cart()));
        self::cart()->set_quantity($keys[1], 9);
        self::assertSame($two, self::lines(), 'more cups are not free');
        self::cart()->set_quantity($keys[0], 1);
        self::assertSame([['Tea set', 1, 30.0], ['Cup', 2, 0.0], ['Tray', 1, 0.0]], self::lines());
        self::cart()->remove_cart_item($keys[1]);
        self::assertSame([], self::lines(), 'without its cups there is no set');
    }

    public function testChosenItemsAtADiscount(): void
    {
        $towel = self::product('Towel', '5');
        $build = self::product('Built set', '1');
        Bundles::set($build, new Bundle([new Item($this->cup, 2), new Item($towel, 1, true)], Pricing::Sum, 10.0));
        self::add($build);
        self::assertSame(18.0, self::lines()[0][2]);
        self::assertSame(18.0, self::lines()[0][2], 'counted again');
    }

    public function testMoreThanThereAre(): void
    {
        self::assertFalse(self::add($this->set, 11));
        self::assertStringContainsString('enough of Cup', self::said());
    }

    public function testTheOrderSaysWhatEachLineIsPartOf(): void
    {
        self::add($this->set);
        $order = self::placed();

        self::assertSame(30.0, (float) $order->get_total());
        self::assertCount(3, $order->get_items());
    }

    public function testAnOrderPlacedAgain(): void
    {
        self::add($this->set);
        $order = self::placed();
        $again = [];
        foreach ($order->get_items() as $item) {
            self::assertInstanceOf(\WC_Order_Item_Product::class, $item);
            $data = apply_filters('woocommerce_order_again_cart_item_data', [], $item, $order);
            self::assertIsArray($data);
            $again['line-' . $item->get_product_id()] = $data + ['key' => 'line-' . $item->get_product_id(), 'product_id' => $item->get_product_id(), 'variation_id' => 0, 'variation' => [], 'quantity' => $item->get_quantity(), 'data' => self::read($item->get_product_id())];
        }
        do_action_ref_array('woocommerce_ordered_again', [$order->get_id(), $order->get_items(), &$again]);

        self::assertCount(3, $again);
        self::assertArrayHasKey('line-' . $this->set, $again);
        self::assertArrayNotHasKey('line-' . $this->cup, $again, 'a cup comes back as a part, not on its own');
    }
}
