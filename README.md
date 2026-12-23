# wp-woo-bundles

Product bundles for WooCommerce: fixed and optional items sold together.

A companion to [wp-woo-idempotent-importer](https://github.com/JamesonRGrieve/wp-woo-idempotent-importer):
the importer mirrors stores from Shopify, BigCommerce, Squarespace, Wix, Magento, Lightspeed, Ecwid, Etsy and
Square into WooCommerce, and must enforce everything the source store enforced. Where WooCommerce can't hold
a concern natively, a companion plugin like this one holds it, one plugin per concern.

## Scope

- Fixed and optional bundle items.
- Bundle pricing: fixed, or the sum of the items with a discount.
- Stock taken from the component products; order lines keep their components.

## Contract

- A stable data model and a PHP API the importer writes into idempotently: an unchanged source causes zero
  writes.
- Usable on its own as a WooCommerce plugin, with an admin UI to view and edit its records.
- Requires WooCommerce; it does nothing until they are active.

## What it does

A simple product with bundle items is a bundle (set on its General tab, or through the PHP API):

- its page lists what it contains, with a checkbox for each optional item;
- its price is its own, or the sum of the chosen items' prices less the bundle's discount (shown as "From" when
  optional items can add to it);
- it is in stock while every required component is, and only as many can go in the cart as the components'
  stock allows;
- in the cart it is one line with the price plus a free line per component, which can't be changed or removed on
  their own and follow the bundle's quantity;
- on the order, each component keeps its own line (and WooCommerce takes its stock), marked "Part of" the bundle;
  the bundle line records the items it included.

A bundle can't contain another bundle. Leave the bundle product itself not managing stock: its components carry it.

## PHP API

```php
use WooBundles\Bundle;
use WooBundles\Item;
use WooBundles\Pricing;
use WooBundles\Wp\Bundles;

// Saves only when the contents differ from what the product has (returns whether it saved).
Bundles::set($productId, new Bundle(
    [new Item(42, quantity: 2), new Item(57, optional: true)],
    Pricing::Sum,      // or Pricing::Fixed: the product's own price
    discount: 10.0,    // percent off the items' sum
));
Bundles::set($productId, null);      // an ordinary product again

Bundles::apply($product, $bundle);   // on the object, without saving (returns whether anything changed)
Bundles::get($product);              // its Bundle, or null
```

An item is a product or a variation ID. The contents are product meta (`_wcb_bundle`, JSON).

## Status

Bundle contents and pricing, storefront, cart and order lines are built, with unit tests. Tracked on the
importer's Deck card (http://192.168.1.12/index.php/apps/deck/board/12/card/460).

## Development

```
composer install   # also wires the pre-commit hook
composer check     # lint, format, PHPStan max, unit tests, audit, validate
```

## License

AGPL-3.0-or-later.
