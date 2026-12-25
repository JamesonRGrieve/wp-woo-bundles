<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooBundles\Wp;

use WC_Cart;
use WC_Order_Item_Product;
use WC_Product;
use WC_Product_Variation;
use WooBundles\Item;
use WooBundles\MetaKeys;

/**
 * A bundle in the cart is its own line plus one line per component it includes. The bundle line carries the
 * price; component lines cost nothing, can't be changed or removed on their own, follow the bundle's quantity,
 * and go with it. Because they are real lines of real products, WooCommerce takes their stock at checkout.
 */
final class Cart
{
    private const DOMAIN = 'wp-woo-bundles';
    /** The bundle of a component line from an order that is placed again, until rebuild() makes the line anew. */
    private const PAST = 'past-order';

    /** Whether a bundle is being removed, and its components with it. */
    private static bool $removing = false;

    public static function register(): void
    {
        add_filter('woocommerce_add_cart_item_data', self::itemData(...), 10, 2);
        add_action('woocommerce_add_to_cart', self::addComponents(...), 10, 6);
        add_action('woocommerce_before_calculate_totals', self::prices(...), 20);
        add_action('woocommerce_after_cart_item_quantity_update', self::syncQuantity(...), 10, 2);
        add_action('woocommerce_remove_cart_item', self::removeComponents(...), 10, 2);
        add_action('woocommerce_cart_item_removed', self::removeBundle(...), 10, 2);
        add_action('woocommerce_check_cart_items', self::check(...), 10, 0);
        add_filter('woocommerce_order_again_cart_item_data', self::again(...), 10, 2);
        add_action('woocommerce_ordered_again', self::rebuild(...), 10, 3);
        add_action('woocommerce_cart_item_restored', self::restoreComponents(...), 10, 2);
        add_action('woocommerce_cart_loaded_from_session', self::dropOrphans(...));
        add_filter('woocommerce_cart_item_quantity', self::fixedQuantity(...), 10, 3);
        add_filter('woocommerce_store_api_product_quantity_editable', self::editable(...), 10, 3);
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
        $product = self::product($line);
        $bundle = $product === null ? null : Bundles::get($product);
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
        self::settle($cart);
        foreach ($cart->get_cart() as $line) {
            $product = self::product($line);
            if (!is_array($line) || $product === null) {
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

    /**
     * Before every total: a component line, which costs nothing, holds exactly the units its bundle includes. A line that is
     * no part of its bundle goes. The block cart and the Store API can set any quantity on any line.
     */
    private static function settle(WC_Cart $cart): void
    {
        $lines = $cart->cart_contents;
        $seen = [];
        foreach ($lines as $key => $line) {
            if (!is_array($line) || !isset($line[MetaKeys::CART_PARENT])) {
                continue;
            }
            $parent = self::parent($line);
            $bundle = $parent === null ? [] : $cart->get_cart_item($parent);
            $id = self::productId($line);
            $units = (self::units($bundle)[$id] ?? 0) * self::int($bundle['quantity'] ?? 0);
            if ($parent === null || $units === 0 || isset($seen[$parent][$id])) {
                unset($cart->cart_contents[$key]);
                continue;
            }
            $seen[$parent][$id] = true;
            $line['quantity'] = $units;
            $cart->cart_contents[$key] = $line;
        }
    }

    /** In the cart and at both checkouts: a bundle that lacks a component, or whose contents changed, can't be ordered. */
    public static function check(): void
    {
        $lines = self::cart()?->get_cart() ?? [];
        $parts = [];
        foreach ($lines as $line) {
            $parent = self::parent($line);
            if (is_array($line) && $parent !== null) {
                $parts[$parent][self::productId($line)] = true;
            }
        }
        foreach ($lines as $key => $line) {
            $product = self::product($line);
            if (is_array($line) && $product !== null && !isset($line[MetaKeys::CART_PARENT])
                && array_diff_key(self::units($line), $parts[$key] ?? []) !== []) {
                wc_add_notice(esc_html(sprintf(
                    /* translators: %s: bundle name */
                    __('%s isn\'t complete any more. Please remove it and add it again.', self::DOMAIN),
                    $product->get_name(),
                )), 'error');
            }
        }
    }

    /**
     * An order placed again: its bundle lines remember their choices, and its component lines are made anew from them.
     *
     * @return array<array-key, mixed>|mixed
     */
    public static function again(mixed $data, mixed $item): mixed
    {
        if (!is_array($data) || !$item instanceof WC_Order_Item_Product || $item->get_meta(MetaKeys::ORDER_GROUP) === '') {
            return $data;
        }
        $stored = $item->get_meta(MetaKeys::ORDER_ITEMS);
        if (!is_string($stored) || $stored === '') {
            $data[MetaKeys::CART_PARENT] = self::PAST;

            return $data;
        }
        $product = $item->get_product();
        $bundle = $product instanceof WC_Product ? Bundles::get($product) : null;
        if ($bundle !== null) {
            $before = json_decode($stored, true);
            $ids = array_map(
                static fn(mixed $past): int => Item::fromArray($past)->productId ?? 0,
                is_array($before) ? array_values($before) : [],
            );
            $data[MetaKeys::CART_OPTIONAL] = $bundle->validChoices($ids);
        }

        return $data;
    }

    /** @param mixed $cart the new cart's lines, which WooCommerce hands over to be changed */
    public static function rebuild(mixed $orderId, mixed $items, mixed &$cart): void
    {
        $session = self::cart();
        if (!is_array($cart) || $session === null) {
            return;
        }
        $lines = array_filter($cart, static fn(mixed $line): bool => !is_array($line) || ($line[MetaKeys::CART_PARENT] ?? null) !== self::PAST);
        foreach ($lines as $key => $line) {
            if (!is_array($line) || isset($line[MetaKeys::CART_PARENT]) || self::children($line) !== []) {
                continue;
            }
            $children = [];
            foreach (self::units($line) as $id => $units) {
                $product = wc_get_product($id);
                if (!$product instanceof WC_Product || !$product->is_purchasable()) {
                    continue;
                }
                $variation = $product instanceof WC_Product_Variation ? $product->get_variation_attributes() : [];
                [$productId, $variationId] = $product instanceof WC_Product_Variation ? [$product->get_parent_id(), $id] : [$id, 0];
                $data = [MetaKeys::CART_PARENT => (string) $key];
                $child = $session->generate_cart_id($productId, $variationId, $variation, $data);
                $lines[$child] = [
                    ...$data,
                    'key' => $child,
                    'product_id' => $productId,
                    'variation_id' => $variationId,
                    'variation' => $variation,
                    'quantity' => $units * self::int($line['quantity'] ?? 1),
                    'data' => $product,
                    'data_hash' => wc_get_cart_item_data_hash($product),
                ];
                $children[] = $child;
            }
            if ($children !== []) {
                $lines[$key] = [...$line, MetaKeys::CART_CHILDREN => $children];
            }
        }
        $cart = $lines;
    }

    /** A bundle line's quantity carries to its components. */
    public static function syncQuantity(mixed $key, mixed $quantity): void
    {
        $cart = self::cart();
        if (!is_string($key) || !is_numeric($quantity) || $cart === null) {
            return;
        }
        $line = $cart->get_cart_item($key);
        $product = self::product($line);
        $bundle = $product === null ? null : Bundles::get($product);
        if ($bundle === null) {
            return;
        }
        $perSet = [];
        foreach ($bundle->items as $item) {
            $perSet[$item->productId] = $item->quantity;
        }
        foreach (self::children($line) as $childKey) {
            $child = $cart->get_cart_item($childKey);
            $id = self::productId($child);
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
        $removing = self::$removing;
        self::$removing = true;
        foreach (self::children($cart->get_cart_item($key)) as $childKey) {
            if (isset($cart->cart_contents[$childKey])) {
                $cart->remove_cart_item($childKey);
            }
        }
        self::$removing = $removing;
    }

    /** Removing a component on its own, which the block cart offers, removes its whole bundle. */
    public static function removeBundle(mixed $key, mixed $cart): void
    {
        if (self::$removing || !is_string($key) || !$cart instanceof WC_Cart) {
            return;
        }
        $parent = self::parent($cart->removed_cart_contents[$key] ?? null);
        if ($parent !== null && isset($cart->cart_contents[$parent])) {
            $cart->remove_cart_item($parent);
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
            $parent = self::parent($line);
            if ($parent !== null && !isset($cart->cart_contents[$parent])) {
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

    /** The same in the block cart. */
    public static function editable(mixed $editable, mixed $product, mixed $line = null): mixed
    {
        return is_array($line) && isset($line[MetaKeys::CART_PARENT]) ? false : $editable;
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
        $parent = self::parent($line);
        if (!is_array($data) || $parent === null || $cart === null) {
            return $data;
        }
        $bundle = self::product($cart->get_cart_item($parent));
        if ($bundle !== null) {
            $data[] = ['key' => __('Part of', self::DOMAIN), 'value' => $bundle->get_name()];
        }

        return $data;
    }

    /** A cart line's product. */
    public static function product(mixed $line): ?WC_Product
    {
        $product = is_array($line) ? ($line['data'] ?? null) : null;

        return $product instanceof WC_Product ? $product : null;
    }

    /** The key of the bundle line that a component line belongs to. */
    public static function parent(mixed $line): ?string
    {
        $parent = is_array($line) ? ($line[MetaKeys::CART_PARENT] ?? null) : null;

        return is_string($parent) ? $parent : null;
    }

    /** The session's cart, or null where WooCommerce has none (admin, REST, cron). */
    public static function cart(): ?WC_Cart
    {
        /** @var WC_Cart|null $cart */
        $cart = WC()->cart;

        return $cart;
    }

    /**
     * The units of each product that a cart line's bundle includes, as it is now; none when it isn't a bundle.
     *
     * @param array<array-key, mixed> $line
     * @return array<int, int> by product ID
     */
    private static function units(array $line): array
    {
        $product = self::product($line);

        return ($product === null ? null : Bundles::get($product))?->units(self::choices($line)) ?? [];
    }

    /** @param array<array-key, mixed> $line */
    private static function productId(array $line): int
    {
        return self::int($line['variation_id'] ?? 0) ?: self::int($line['product_id'] ?? 0);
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
