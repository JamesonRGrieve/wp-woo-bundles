<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooBundles\Wp;

use InvalidArgumentException;
use WC_Admin_Meta_Boxes;
use WC_Product;
use WooBundles\Bundle;
use WooBundles\ItemLines;
use WooBundles\Pricing;

/**
 * The bundle's contents in the product editor, on the General tab: its items (one per line, `product ID,
 * quantity[, optional]`), its pricing and its discount. Clearing the items makes it an ordinary product again.
 * WooCommerce checks the editor's nonce and the user's capability before the save hook runs. An entry that
 * can't be saved is refused with a notice and the old contents are kept.
 */
final class AdminFields
{
    private const DOMAIN = 'wp-woo-bundles';
    private const ITEMS = '_wcb_items_text';
    private const PRICING = '_wcb_pricing';
    private const DISCOUNT = '_wcb_discount';

    public static function register(): void
    {
        add_action('woocommerce_product_options_general_product_data', self::fields(...));
        add_action('woocommerce_admin_process_product_object', self::save(...));
    }

    public static function fields(): void
    {
        global $product_object;
        if (!$product_object instanceof WC_Product || $product_object->get_type() !== 'simple') {
            return;
        }
        $bundle = Bundles::get($product_object);
        // WooCommerce prints a field's help beside a half-width textarea, where a long one runs into the box edge:
        // put it on its own line under the field.
        echo '<style>.wcb-settings .form-field .description{display:block;clear:both;padding:.4em 0 0;margin:0}</style>';
        echo '<div class="options_group wcb-settings">';
        woocommerce_wp_textarea_input([
            'id' => self::ITEMS,
            'label' => __('Bundle items', self::DOMAIN),
            'description' => __('One per line: product ID, quantity, and "optional" for an item the buyer may leave out (e.g. "42, 2" or "57, 1, optional"). Leave empty for an ordinary product. A bundle takes its stock from these products; it can\'t contain another bundle.', self::DOMAIN),
            'desc_tip' => false,
            'rows' => 4,
            'value' => $bundle === null ? '' : ItemLines::format($bundle->items),
        ]);
        woocommerce_wp_select([
            'id' => self::PRICING,
            'label' => __('Bundle price', self::DOMAIN),
            'options' => [
                Pricing::Fixed->value => __('This product\'s price', self::DOMAIN),
                Pricing::Sum->value => __('Sum of the chosen items, less the discount', self::DOMAIN),
            ],
            'value' => ($bundle === null ? Pricing::Fixed : $bundle->pricing)->value,
        ]);
        woocommerce_wp_text_input([
            'id' => self::DISCOUNT,
            'label' => __('Bundle discount (%)', self::DOMAIN),
            'type' => 'number',
            'custom_attributes' => ['min' => '0', 'max' => '99.99', 'step' => '0.01'],
            'value' => $bundle === null || $bundle->discount === 0.0 ? '' : (string) $bundle->discount,
        ]);
        echo '</div>';
    }

    public static function save(mixed $product): void
    {
        if (!$product instanceof WC_Product || $product->get_type() !== 'simple') {
            return;
        }
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verified the editor's nonce.
        $text = is_string($_POST[self::ITEMS] ?? null) ? wp_unslash($_POST[self::ITEMS]) : '';
        $pricing = Pricing::tryFrom(is_string($_POST[self::PRICING] ?? null) ? sanitize_key($_POST[self::PRICING]) : '') ?? Pricing::Fixed;
        $discount = is_string($_POST[self::DISCOUNT] ?? null) && is_numeric($_POST[self::DISCOUNT]) ? (float) $_POST[self::DISCOUNT] : 0.0;
        // phpcs:enable
        try {
            $items = ItemLines::parse($text);
            Bundles::apply($product, $items === [] ? null : new Bundle($items, $pricing, $pricing === Pricing::Sum ? $discount : 0.0));
        } catch (InvalidArgumentException $e) {
            WC_Admin_Meta_Boxes::add_error(sprintf(
                /* translators: %s: what is wrong with the bundle */
                __('The bundle wasn\'t saved: %s', self::DOMAIN),
                $e->getMessage(),
            ));
        }
    }
}
