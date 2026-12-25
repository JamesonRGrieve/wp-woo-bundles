<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooBundles\Wp;

use WC_Order_Item_Product;
use WooBundles\Item;
use WooBundles\MetaKeys;

/**
 * A bundle's order lines: the bundle line records what it included, and each component line keeps its own
 * product, quantity and stock, marked with the bundle it is part of. Both carry the same group key, so the
 * lines can be put back together.
 */
final class Orders
{
    private const DOMAIN = 'wp-woo-bundles';

    public static function register(): void
    {
        add_action('woocommerce_checkout_create_order_line_item', self::markLine(...), 10, 3);
        add_filter('woocommerce_order_item_display_meta_key', self::label(...), 10, 2);
    }

    public static function markLine(mixed $item, mixed $key, mixed $line): void
    {
        if (!$item instanceof WC_Order_Item_Product || !is_string($key) || !is_array($line)) {
            return;
        }
        $parent = Cart::parent($line);
        if ($parent !== null) {
            $item->add_meta_data(MetaKeys::ORDER_GROUP, $parent, true);
            $cart = Cart::cart();
            $bundle = $cart === null ? null : Cart::product($cart->get_cart_item($parent));
            if ($bundle !== null) {
                $item->add_meta_data(MetaKeys::ORDER_PART_OF, $bundle->get_name(), true);
            }

            return;
        }
        $product = Cart::product($line);
        $bundle = $product === null ? null : Bundles::get($product);
        if ($bundle === null) {
            return;
        }
        $chosen = array_map(static fn(Item $chosen): array => $chosen->toArray(), $bundle->chosen(Cart::choices($line)));
        $item->add_meta_data(MetaKeys::ORDER_GROUP, $key, true);
        $item->add_meta_data(MetaKeys::ORDER_ITEMS, (string) wp_json_encode($chosen), true);
    }

    public static function label(mixed $key, mixed $meta): mixed
    {
        return $key === MetaKeys::ORDER_PART_OF ? __('Part of', self::DOMAIN) : $key;
    }
}
