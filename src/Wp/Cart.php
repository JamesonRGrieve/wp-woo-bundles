<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooBundles\Wp;

use WC_Cart;
use WC_Product;
use WooBundles\MetaKeys;

/**
 * A bundle in the cart is its own line plus one line per component it includes. The bundle line carries the
 * price; component lines cost nothing, can't be changed or removed on their own, follow the bundle's quantity,
 * and go with it. Because they are real lines of real products, WooCommerce takes their stock at checkout.
 */
final class Cart
{
    private const DOMAIN = 'wp-woo-bundles';

    public static function register(): void
    {
        add_filter('woocommerce_add_cart_item_data', self::itemData(...), 10, 2);
        add_action('woocommerce_add_to_cart', self::addComponents(...), 10, 6);
        add_action('woocommerce_before_calculate_totals', self::prices(...), 20);
        add_action('woocommerce_after_cart_item_quantity_update', self::syncQuantity(...), 10, 2);
        add_action('woocommerce_remove_cart_item', self::removeComponents(...), 10, 2);
        add_action('woocommerce_cart_item_restored', self::restoreComponents(...), 10, 2);
        add_action('woocommerce_cart_loaded_from_session', self::dropOrphans(...));
        add_filter('woocommerce_cart_item_quantity', self::fixedQuantity(...), 10, 3);
        add_filter('woocommerce_cart_item_remove_link', self::noRemoveLink(...), 10, 2);
        add_filter('woocommerce_get_item_data', self::partOf(...), 10, 2);
    }

    /**
     * A bundle's cart item remembers its optional choices (so two different choices are two lines).
     *
     * @return array<array-key, mixed>|mixed
     */
    public static function itemData(mixed $data, mixed $productId): mixed
    {
        $product = is_int($productId) || is_string($productId) ? wc_get_product((int) $productId) : null;
        $bundle = $product instanceof WC_Product ? Bundles::get($product) : null;
        if (!is_array($data) || $bundle === null || isset($data[MetaKeys::CART_PARENT])) {
            return $data;
        }
        $data[MetaKeys::CART_OPTIONAL] ??= Storefront::postedChoices($bundle);

        return $data;
    }

    /** After a bundle line is added, add (or top up) a line for each component it includes. */
    public static function addComponents(mixed $key, mixed $productId, mixed $quantity, mixed $variationId, mixed $variation, mixed $data): void
    {
        $cart = self::cart();
        if (!is_string($key) || !is_array($data) || isset($data[MetaKeys::CART_PARENT]) || $cart === null) {
            return;
        }
        $line = $cart->get_cart_item($key);
        $product = $line['data'] ?? null;
        $bundle = $product instanceof WC_Product ? Bundles::get($product) : null;
        if ($bundle === null) {
            return;
        }
        $sets = self::int($line['quantity'] ?? 1);
        $children = self::children($line);
        if ($children !== []) {
            self::syncQuantity($key, $sets);

            return;
        }
        foreach ($bundle->chosen(self::choices($line)) as $item) {
            $child = $cart->add_to_cart($item->productId, $item->quantity * $sets, 0, [], [MetaKeys::CART_PARENT => $key]);
            if (is_string($child)) {
                $children[] = $child;
            }
        }
        $contents = $cart->get_cart_contents();
        if (is_array($contents[$key] ?? null)) {
            $contents[$key][MetaKeys::CART_CHILDREN] = $children;
            $cart->set_cart_contents($contents);
        }
    }

    /** Component lines cost nothing; a Sum-priced bundle line costs its chosen items' sum less the discount. */
    public static function prices(mixed $cart): void
    {
        if (!$cart instanceof WC_Cart) {
            return;
        }
        foreach ($cart->get_cart() as $line) {
            $product = is_array($line) ? ($line['data'] ?? null) : null;
            if (!is_array($line) || !$product instanceof WC_Product) {
                continue;
            }
            if (isset($line[MetaKeys::CART_PARENT])) {
                $product->set_price('0');
                continue;
            }
            $bundle = Bundles::get($product);
            $price = $bundle === null ? null : Storefront::sum($bundle, self::choices($line));
            if ($price !== null) {
                $product->set_price((string) $price);
                Storefront::pricedInCart($product);
            }
        }
    }

    /** A bundle line's quantity carries to its components. */
    public static function syncQuantity(mixed $key, mixed $quantity): void
    {
        $cart = self::cart();
        if (!is_string($key) || !is_numeric($quantity) || $cart === null) {
            return;
        }
        $line = $cart->get_cart_item($key);
        $product = $line['data'] ?? null;
        $bundle = $product instanceof WC_Product ? Bundles::get($product) : null;
        if ($bundle === null) {
            return;
        }
        $perSet = [];
        foreach ($bundle->items as $item) {
            $perSet[$item->productId] = $item->quantity;
        }
        foreach (self::children($line) as $childKey) {
            $child = $cart->get_cart_item($childKey);
            $id = self::int($child['variation_id'] ?? 0) ?: self::int($child['product_id'] ?? 0);
            if ($child !== [] && isset($perSet[$id])) {
                $cart->set_quantity($childKey, $perSet[$id] * (int) $quantity, false);
            }
        }
    }

    /** Removing a bundle line removes its components. */
    public static function removeComponents(mixed $key, mixed $cart): void
    {
        if (!is_string($key) || !$cart instanceof WC_Cart) {
            return;
        }
        foreach (self::children($cart->get_cart_item($key)) as $childKey) {
            if (isset($cart->cart_contents[$childKey])) {
                $cart->remove_cart_item($childKey);
            }
        }
    }

    /** Undoing a bundle line's removal brings its components back. */
    public static function restoreComponents(mixed $key, mixed $cart): void
    {
        if (!is_string($key) || !$cart instanceof WC_Cart) {
            return;
        }
        foreach (self::children($cart->get_cart_item($key)) as $childKey) {
            if (isset($cart->removed_cart_contents[$childKey])) {
                $cart->restore_cart_item($childKey);
            }
        }
    }

    /** A component line whose bundle line is gone (an old session) is dropped. */
    public static function dropOrphans(mixed $cart): void
    {
        if (!$cart instanceof WC_Cart) {
            return;
        }
        foreach ($cart->cart_contents as $key => $line) {
            $parent = is_array($line) ? ($line[MetaKeys::CART_PARENT] ?? null) : null;
            if (is_string($parent) && !isset($cart->cart_contents[$parent])) {
                unset($cart->cart_contents[$key]);
            }
        }
    }

    /** A component line's quantity is shown, not editable. */
    public static function fixedQuantity(mixed $html, mixed $key, mixed $line): mixed
    {
        return is_array($line) && isset($line[MetaKeys::CART_PARENT]) && is_numeric($line['quantity'] ?? null)
            ? (string) (int) $line['quantity']
            : $html;
    }

    /** A component line has no remove link of its own. */
    public static function noRemoveLink(mixed $link, mixed $key): mixed
    {
        $cart = self::cart();

        return is_string($key) && $cart !== null && isset($cart->get_cart_item($key)[MetaKeys::CART_PARENT]) ? '' : $link;
    }

    /**
     * Under a component line: the bundle it is part of.
     *
     * @return array<array-key, mixed>|mixed
     */
    public static function partOf(mixed $data, mixed $line): mixed
    {
        $cart = self::cart();
        $parent = is_array($line) ? ($line[MetaKeys::CART_PARENT] ?? null) : null;
        if (!is_array($data) || !is_string($parent) || $cart === null) {
            return $data;
        }
        $bundle = $cart->get_cart_item($parent)['data'] ?? null;
        if ($bundle instanceof WC_Product) {
            $data[] = ['key' => __('Part of', self::DOMAIN), 'value' => $bundle->get_name()];
        }

        return $data;
    }

    /** The session's cart, or null where WooCommerce has none (admin, REST, cron). */
    public static function cart(): ?WC_Cart
    {
        /** @var WC_Cart|null $cart */
        $cart = WC()->cart;

        return $cart;
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * @param array<array-key, mixed> $line
     * @return list<int>
     */
    public static function choices(array $line): array
    {
        $choices = $line[MetaKeys::CART_OPTIONAL] ?? [];

        return is_array($choices) ? array_values(array_filter($choices, is_int(...))) : [];
    }

    /**
     * @param array<array-key, mixed> $line
     * @return list<string>
     */
    public static function children(array $line): array
    {
        $children = $line[MetaKeys::CART_CHILDREN] ?? [];

        return is_array($children) ? array_values(array_filter($children, is_string(...))) : [];
    }
}
