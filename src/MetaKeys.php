<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooBundles;

/** Where the plugin keeps its data: product meta, cart item data and order item meta. */
final class MetaKeys
{
    /** Product meta: the Bundle as JSON. A product with it is a bundle. */
    public const BUNDLE = '_wcb_bundle';

    /** Cart item data of a bundle: the optional product IDs chosen. */
    public const CART_OPTIONAL = 'wcb_optional';
    /** Cart item data of a bundle: its component lines' cart keys. */
    public const CART_CHILDREN = 'wcb_children';
    /** Cart item data of a component line: its bundle line's cart key. */
    public const CART_PARENT = 'wcb_parent';

    /** Order item meta of a bundle line: the chosen items as JSON. */
    public const ORDER_ITEMS = '_wcb_items';
    /** Order item meta of a bundle line and its components: the cart key that ties them together. */
    public const ORDER_GROUP = '_wcb_group';
    /** Order item meta of a component line, shown to the buyer: the bundle's name. */
    public const ORDER_PART_OF = 'wcb_part_of';
}
