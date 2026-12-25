# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 Jameson Grieve
"""Bundles from the product page to the order and the stock, on a real WordPress and WooCommerce.

python3 -I tests/WordPress <site url>, with WP set to the wp command.
"""

import json
import re
import secrets
import sys

from shop import Shop, Visitor, at

SETUP = r"""
use WooBundles\Bundle;
use WooBundles\Item;
use WooBundles\Pricing;
use WooBundles\Wp\Bundles;
$make = static function (string $name, string $price, ?int $stock = null): int {
    $product = new WC_Product_Simple();
    $product->set_name($name);
    $product->set_regular_price($price);
    if ($stock !== null) {
        $product->set_manage_stock(true);
        $product->set_stock_quantity($stock);
    }
    return $product->save();
};
$cup = $make('Cup', '10', 20);
$tray = $make('Tray', '15', 20);
$towel = $make('Towel', '5');
$set = $make('Tea set', '30');
Bundles::set($set, new Bundle([new Item($cup, 2), new Item($tray, 1)]));
$build = $make('Built set', '1');
Bundles::set($build, new Bundle([new Item($cup, 2), new Item($towel, 1, true)], Pricing::Sum, 10.0));
$buyer = wc_create_new_customer('sam@example.com', 'sam', wp_generate_password());
echo wp_json_encode(['cup' => $cup, 'tray' => $tray, 'towel' => $towel, 'set' => $set, 'build' => $build,
    'buyer' => $buyer]);
"""
SET_OF_TWO = [("Tea set", 2, 6000), ("Cup", 4, 0), ("Tray", 2, 0)]


def key(who: Visitor, name: str) -> str:
    """Find a cart line's key by its name."""
    items = at(who.store("cart")[1], "items")
    return (
        next((str(at(item, "key")) for item in items if at(item, "name") == name), "")
        if isinstance(items, list)
        else ""
    )


def stock(shop: Shop) -> str:
    """Read how many cups and trays are left."""
    left = [shop.php(f"echo wc_get_product({shop.id[name]})->get_stock_quantity();") for name in ("cup", "tray")]
    return " ".join(left)


def free(shop: Shop) -> None:
    """Try to get more of a component, which costs nothing, than its bundle includes."""
    who = shop.visitor()
    who.add(shop.id["set"], 2)
    shop.check("a bundle brings its components", passed=who.lines() == SET_OF_TWO, found=who.lines())
    who.store("cart/update-item", {"key": key(who, "Cup"), "quantity": 9})
    shop.check("more of a component can't be had for nothing", passed=who.lines() == SET_OF_TWO, found=who.lines())
    items = at(who.store("cart")[1], "items")
    editable = [at(item, "quantity_limits", "editable") for item in items] if isinstance(items, list) else None
    shop.check("the block cart shows it as fixed", passed=editable == [True, False, False], found=editable)
    who.change(0, 1)
    one = [("Tea set", 1, 3000), ("Cup", 2, 0), ("Tray", 1, 0)]
    shop.check("components follow their bundle", passed=who.lines() == one, found=who.lines())
    parent = key(who, "Tea set")
    who.add(shop.id["towel"], 3, cart_item_data={"wcb_parent": parent}, wcb_parent=parent)
    paid = [line for line in who.lines() if line[0] == "Towel"]
    shop.check("nothing else can pose as a component", passed=paid in ([], [("Towel", 3, 1500)]), found=who.lines())


def removed(shop: Shop) -> None:
    """Remove a component, then a bundle."""
    who = shop.visitor()
    who.add(shop.id["set"])
    who.store("cart/remove-item", {"key": key(who, "Tray")})
    shop.check("without a component the bundle goes", passed=who.lines() == [], found=who.lines())
    who.add(shop.id["set"])
    who.store("cart/remove-item", {"key": key(who, "Tea set")})
    shop.check("components go with their bundle", passed=who.lines() == [], found=who.lines())


def bought(shop: Shop) -> int:
    """Order two sets: the price is the bundle's and the stock is the components'."""
    who = shop.visitor()
    who.add(shop.id["set"], 2)
    before = stock(shop)
    status, answer = who.pay()
    number = at(answer, "order_id")
    shop.check("the order goes through", passed=status == 200 and isinstance(number, int), found=answer)
    shop.check("its components leave the stock", passed=(before, stock(shop)) == ("20 20", "16 18"), found=stock(shop))
    lines = shop.php(
        f"foreach (wc_get_order({number})->get_items() as $item) {{"
        "echo $item->get_name(), ' ', $item->get_quantity(), ' ', $item->get_total(), ' ',"
        "$item->get_meta('wcb_part_of'), '|'; }"
    )
    expected = "Tea set 2 60 |Cup 4 0 Tea set|Tray 2 0 Tea set|"
    shop.check("each line says what it is part of", passed=lines == expected, found=lines)
    return number if isinstance(number, int) else 0


def sum_priced(shop: Shop) -> None:
    """Choose an optional item of a bundle priced by its contents."""
    page = shop.visitor().page(shop.id["build"])
    shop.check("the page starts from the required items", passed="From" in page and "18.00" in page and "Towel" in page)
    who = shop.visitor()
    build = str(shop.id["build"])
    fields = {"add-to-cart": build, "quantity": "1", "wcb_optional[]": str(shop.id["towel"])}
    who.post(f"/?p={build}", fields)
    chosen = [("Built set", 1, 2250), ("Cup", 2, 0), ("Towel", 1, 0)]
    shop.check("the chosen item is added at its discount", passed=who.lines() == chosen, found=who.lines())


def short(shop: Shop) -> None:
    """Want more sets than the components allow."""
    who = shop.visitor()
    status, answer = who.add(shop.id["set"], 9)
    told = "enough of Cup" in str(answer)
    shop.check(
        "nine sets can't be made of sixteen cups", passed=status >= 400 and told and who.lines() == [], found=answer
    )
    who.add(shop.id["set"], 8)
    who.change(0, 9)
    status, answer = who.pay()
    shop.check("nor ordered by raising the quantity", passed=status >= 400, found=answer)


def changed(shop: Shop) -> None:
    """Change what a bundle contains while it is in a cart."""
    who = shop.visitor()
    who.add(shop.id["set"])
    item = "new WooBundles\\Item"
    contents = f"[{item}({shop.id['cup']}, 2), {item}({shop.id['towel']}, 1)]"
    shop.php(f"WooBundles\\Wp\\Bundles::set({shop.id['set']}, new WooBundles\\Bundle({contents}));")
    status, answer = who.pay()
    told = "Tea set isn" in str(answer) and "complete any more" in str(answer)
    shop.check("an incomplete bundle can't be ordered", passed=status >= 400 and told, found=answer)


def again(shop: Shop, number: int) -> None:
    """Place an old order again."""
    shop.php(
        f"$order = wc_get_order({number}); $order->set_customer_id({shop.id['buyer']});"
        "$order->set_status('completed'); $order->save();"
    )
    who = shop.visitor()
    password = secrets.token_urlsafe()
    shop.php(f"wp_set_password('{password}', {shop.id['buyer']});")
    login = who.ask("/?pagename=my-account")[1]
    token = re.search(r'name="woocommerce-login-nonce" value="([^"]+)"', login)
    fields = {"username": "sam", "password": password, "login": "Log in"}
    who.post("/?pagename=my-account", fields | {"woocommerce-login-nonce": token[1] if token else ""})
    who.nonce = ""
    address = f"wc_get_order({number})->get_view_order_url()"
    url: str = json.loads(shop.php(f"wp_set_current_user({shop.id['buyer']}); echo wp_json_encode({address});"))
    view = who.ask(url.removeprefix(shop.site))[1]
    link = re.search(r'href="([^"]*order_again=[^"]*)"', view)
    shop.check("the old order offers to be placed again", passed=link is not None, found=view[-900:])
    if link is not None:
        who.ask(link[1].replace("&#038;", "&").replace("&amp;", "&").removeprefix(shop.site))
    expected = [("Tea set", 2, 6000), ("Cup", 4, 0), ("Towel", 2, 0)]
    shop.check("it comes back as the bundle is now", passed=who.lines() == expected, found=who.lines())


def main() -> int:
    """Run every check; 1 when one failed."""
    shop = Shop(sys.argv[1], SETUP)
    free(shop)
    removed(shop)
    number = bought(shop)
    sum_priced(shop)
    short(shop)
    changed(shop)
    again(shop, number)
    return shop.finish("WooBundles", "wp-woo-bundles")


if __name__ == "__main__":
    sys.exit(main())
