<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooBundles\Wp;

use WC_Product;
use WooBundles\Bundle;
use WooBundles\Item;
use WooBundles\MetaKeys;

/**
 * The plugin's PHP API: read and write what a bundle product contains. A product with a Bundle is a bundle; it
 * stays a simple product in every other way. Writes are idempotent: applying the bundle a product already has
 * changes nothing and saves nothing.
 *
 * ```php
 * use WooBundles\Bundle;
 * use WooBundles\Item;
 * use WooBundles\Pricing;
 * use WooBundles\Wp\Bundles;
 *
 * Bundles::set($productId, new Bundle([new Item(42, 2), new Item(57, 1, optional: true)], Pricing::Sum, 10.0));
 * Bundles::set($productId, null); // no longer a bundle
 * ```
 */
final class Bundles
{
    public static function get(WC_Product $product): ?Bundle
    {
        return Bundle::fromJson($product->get_meta(MetaKeys::BUNDLE, true, 'edit'));
    }

    /** Sets (or with null, removes) the bundle on the product object without saving it; returns whether anything changed. */
    public static function apply(WC_Product $product, ?Bundle $bundle): bool
    {
        $current = self::get($product);
        if ($bundle === null ? $current === null : $current !== null && $current->equals($bundle)) {
            return false;
        }
        if ($bundle === null) {
            $product->delete_meta_data(MetaKeys::BUNDLE);
        } else {
            $product->update_meta_data(MetaKeys::BUNDLE, $bundle->toJson());
        }

        return true;
    }

    /**
     * Sets (or with null, removes) the bundle on a product and saves it when it changed; returns whether it saved.
     *
     * @api
     */
    public static function set(int $productId, ?Bundle $bundle): bool
    {
        $product = wc_get_product($productId);
        if (!$product instanceof WC_Product || !self::apply($product, $bundle)) {
            return false;
        }
        $product->save();

        return true;
    }

    /**
     * The components' products by ID, for the given items. Missing and trashed products are left out, and so are
     * bundles: a bundle can't contain another, so the store treats such an item as missing.
     *
     * @param list<Item> $items
     * @return array<int, WC_Product>
     */
    public static function products(array $items): array
    {
        $products = [];
        foreach ($items as $item) {
            $product = wc_get_product($item->productId);
            if ($product instanceof WC_Product && $product->get_status() !== 'trash' && self::get($product) === null) {
                $products[$item->productId] = $product;
            }
        }

        return $products;
    }

    /**
     * Unit prices of the given components, by product ID (null for one without a price), for Bundle::price().
     *
     * @param array<int, WC_Product> $products
     * @return array<int, float|null>
     */
    public static function unitPrices(array $products): array
    {
        return array_map(static function (WC_Product $product): ?float {
            $price = $product->get_price();

            return is_numeric($price) ? (float) $price : null;
        }, $products);
    }

    /**
     * Stock of the given components, by product ID, for Bundle::available(): units on hand for one managing
     * stock (0 when it allows no backorders and is out), 0 for one out of stock, otherwise null.
     *
     * @param array<int, WC_Product> $products
     * @return array<int, int|null>
     */
    public static function stock(array $products): array
    {
        return array_map(static function (WC_Product $product): ?int {
            if (!$product->is_in_stock() || !$product->is_purchasable()) {
                return 0;
            }
            if (!$product->managing_stock() || $product->backorders_allowed()) {
                return null;
            }

            return (int) $product->get_stock_quantity();
        }, $products);
    }
}
