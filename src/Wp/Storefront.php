<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooBundles\Wp;

use WC_Product;
use WooBundles\Bundle;
use WooBundles\Item;
use WooBundles\MetaKeys;
use WooBundles\Pricing;

/**
 * A bundle on the shop: its price (its own, or its required items' sum less the discount), its stock (what its
 * components allow), and on its page the items it contains, with a checkbox for each optional one.
 */
final class Storefront
{
    private const DOMAIN = 'wp-woo-bundles';

    /** Guards the price filter while it reads component prices (a bundle never prices through another). */
    private static bool $pricing = false;
    /** @var \WeakMap<WC_Product, true>|null cart lines' bundles, priced by Cart::prices with their optional items */
    private static ?\WeakMap $cartPriced = null;

    public static function register(): void
    {
        add_filter('woocommerce_product_get_price', self::price(...), 20, 2);
        add_filter('woocommerce_is_purchasable', self::purchasable(...), 20, 2);
        add_filter('woocommerce_product_is_in_stock', self::inStock(...), 20, 2);
        add_filter('woocommerce_get_price_html', self::priceHtml(...), 20, 2);
        add_action('woocommerce_before_add_to_cart_button', self::contents(...));
        add_filter('woocommerce_add_to_cart_validation', self::validate(...), 20, 3);
    }

    /** A Sum-priced bundle's price from its required items; a fixed-price bundle keeps its own. */
    public static function price(mixed $price, mixed $product): mixed
    {
        if (!$product instanceof WC_Product) {
            return $price;
        }
        $bundle = Bundles::get($product);
        if ($bundle === null || $bundle->pricing !== Pricing::Sum || self::$pricing || isset(self::$cartPriced[$product])) {
            return $price;
        }

        return self::sum($bundle, []) ?? $price;
    }

    /** Marks a cart line's bundle as priced with its optional items, so its own price stands. */
    public static function pricedInCart(WC_Product $product): void
    {
        self::$cartPriced ??= self::none();
        self::$cartPriced[$product] = true;
    }

    /** @return \WeakMap<WC_Product, true> */
    private static function none(): \WeakMap
    {
        /** @var \WeakMap<WC_Product, true> $none */
        $none = new \WeakMap();

        return $none;
    }

    /**
     * The price of one bundle with the given optional items, for Sum pricing; null for a fixed-price one or when
     * an item has no price.
     *
     * @param list<int> $optionalIds
     */
    public static function sum(Bundle $bundle, array $optionalIds): ?float
    {
        if ($bundle->pricing !== Pricing::Sum) {
            return null;
        }
        self::$pricing = true;
        try {
            return $bundle->price(Bundles::unitPrices(Bundles::products($bundle->chosen($optionalIds))), $optionalIds);
        } finally {
            self::$pricing = false;
        }
    }

    public static function purchasable(mixed $purchasable, mixed $product): mixed
    {
        if (!$product instanceof WC_Product) {
            return $purchasable;
        }
        $bundle = Bundles::get($product);
        if ($bundle === null || $bundle->pricing !== Pricing::Sum) {
            return $purchasable;
        }

        return $product->exists() && $product->get_status() === 'publish' && self::sum($bundle, []) !== null;
    }

    public static function inStock(mixed $inStock, mixed $product): mixed
    {
        $bundle = $product instanceof WC_Product ? Bundles::get($product) : null;
        if ($bundle === null || $inStock !== true) {
            return $inStock;
        }
        $required = $bundle->required();
        $products = Bundles::products($required);

        return count($products) === count($required) && $bundle->available(Bundles::stock($products)) !== 0;
    }

    /** "From" before a Sum-priced bundle's price when optional items can add to it. */
    public static function priceHtml(mixed $html, mixed $product): mixed
    {
        $bundle = $product instanceof WC_Product ? Bundles::get($product) : null;
        if (!is_string($html) || $html === '' || $bundle === null || $bundle->pricing !== Pricing::Sum || count($bundle->required()) === count($bundle->items)) {
            return $html;
        }

        return sprintf(
            /* translators: %s: the bundle's price without its optional items */
            esc_html__('From %s', self::DOMAIN),
            $html,
        );
    }

    /** On a bundle's page, before its add-to-cart button: what it contains, with checkboxes for optional items. */
    public static function contents(): void
    {
        global $product;
        $bundle = $product instanceof WC_Product ? Bundles::get($product) : null;
        if ($bundle === null) {
            return;
        }
        $products = Bundles::products($bundle->items);
        echo '<div class="wcb-contents"><p class="wcb-contents__title">' . esc_html__('This bundle contains:', self::DOMAIN) . '</p><ul class="wcb-contents__items">';
        foreach ($bundle->items as $item) {
            $component = $products[$item->productId] ?? null;
            if ($component === null) {
                continue;
            }
            $label = esc_html(sprintf('%d × %s', $item->quantity, $component->get_name()));
            if ($item->optional) {
                $extra = $bundle->pricing === Pricing::Sum && is_numeric($component->get_price())
                    ? ' (+' . wp_strip_all_tags(wc_price((float) $component->get_price() * (float) $item->quantity * (100.0 - $bundle->discount) / 100.0)) . ')'
                    : '';
                printf(
                    '<li class="wcb-contents__item wcb-contents__item--optional"><label><input type="checkbox" name="%s[]" value="%d"> %s%s</label></li>',
                    esc_attr(MetaKeys::CART_OPTIONAL),
                    $item->productId,
                    $label,
                    esc_html($extra),
                );
            } else {
                echo '<li class="wcb-contents__item">' . $label . '</li>';
            }
        }
        echo '</ul></div>';
    }

    /** A bundle goes into the cart only when every component it includes can be bought in that quantity. */
    public static function validate(mixed $valid, mixed $productId, mixed $quantity): mixed
    {
        $product = is_int($productId) || is_string($productId) ? wc_get_product((int) $productId) : null;
        if (!$product instanceof WC_Product) {
            return $valid;
        }
        $bundle = Bundles::get($product);
        if ($valid !== true || $bundle === null) {
            return $valid;
        }
        $sets = is_numeric($quantity) ? max(1, (int) $quantity) : 1;
        $items = $bundle->chosen(self::postedChoices($bundle));
        $products = Bundles::products($items);
        foreach ($items as $item) {
            $component = $products[$item->productId] ?? null;
            if ($component === null || !$component->is_purchasable() || !$component->is_in_stock() || !$component->has_enough_stock($item->quantity * $sets)) {
                wc_add_notice(sprintf(
                    /* translators: 1: bundle name, 2: component name */
                    __('%1$s can\'t be added: there isn\'t enough of %2$s.', self::DOMAIN),
                    $product->get_name(),
                    $component === null ? self::missing($item) : $component->get_name(),
                ), 'error');

                return false;
            }
        }

        return true;
    }

    /**
     * The optional items the add-to-cart form ticked, limited to the bundle's own optional items.
     *
     * @return list<int>
     */
    public static function postedChoices(Bundle $bundle): array
    {
        // WooCommerce's add-to-cart handler reads the same request; this only reads which boxes were ticked.
        $posted = $_POST[MetaKeys::CART_OPTIONAL] ?? $_REQUEST[MetaKeys::CART_OPTIONAL] ?? [];
        $ids = is_array($posted) ? array_values(array_map(static fn(mixed $id): int => is_numeric($id) ? (int) $id : 0, $posted)) : [];

        return $bundle->validChoices($ids);
    }

    private static function missing(Item $item): string
    {
        return sprintf(
            /* translators: %d: product ID */
            __('product %d', self::DOMAIN),
            $item->productId,
        );
    }
}
