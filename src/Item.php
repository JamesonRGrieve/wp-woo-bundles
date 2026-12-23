<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooBundles;

use InvalidArgumentException;

/** One component of a bundle: a product (or a variation), how many of it, and whether the buyer may leave it out. */
final readonly class Item
{
    public function __construct(
        public int $productId,
        public int $quantity = 1,
        public bool $optional = false,
    ) {
        if ($productId < 1) {
            throw new InvalidArgumentException("A bundle item needs a product ID, got {$productId}.");
        }
        if ($quantity < 1) {
            throw new InvalidArgumentException("A bundle item's quantity must be at least 1, got {$quantity}.");
        }
    }

    /** @return array{product: int, quantity: int, optional: bool} */
    public function toArray(): array
    {
        return ['product' => $this->productId, 'quantity' => $this->quantity, 'optional' => $this->optional];
    }

    /** The item stored by toArray(), or null when the value isn't one. */
    public static function fromArray(mixed $value): ?self
    {
        if (!is_array($value)) {
            return null;
        }
        $product = $value['product'] ?? null;
        $quantity = $value['quantity'] ?? 1;
        $optional = $value['optional'] ?? false;
        if (!is_int($product) || !is_int($quantity) || !is_bool($optional) || $product < 1 || $quantity < 1) {
            return null;
        }

        return new self($product, $quantity, $optional);
    }
}
