<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooBundles;

use InvalidArgumentException;
use JsonException;

/**
 * What a bundle product contains and how it is priced. Its items are other products (or variations), each
 * required or optional; its stock is what its components allow. Stored as JSON product meta.
 */
final readonly class Bundle
{
    /** @var list<Item> */
    public array $items;

    /**
     * @param list<Item> $items in the order the store shows them; a product appears once
     * @param float $discount percent taken off the items' sum (Sum pricing only)
     */
    public function __construct(
        array $items,
        public Pricing $pricing = Pricing::Fixed,
        public float $discount = 0.0,
    ) {
        if ($items === []) {
            throw new InvalidArgumentException('A bundle needs at least one item.');
        }
        $ids = array_map(static fn(Item $item): int => $item->productId, $items);
        if (count(array_unique($ids)) !== count($ids)) {
            throw new InvalidArgumentException('A product appears more than once in the bundle; give it one item with its quantity.');
        }
        if ($discount < 0.0 || $discount >= 100.0) {
            throw new InvalidArgumentException("A bundle discount is a percentage from 0 up to (not including) 100, got {$discount}.");
        }
        if ($pricing === Pricing::Fixed && $discount > 0.0) {
            throw new InvalidArgumentException('A discount applies to a bundle priced as the sum of its items, not one with a fixed price.');
        }
        $this->items = $items;
    }

    /** @return list<Item> */
    public function required(): array
    {
        return array_values(array_filter($this->items, static fn(Item $item): bool => !$item->optional));
    }

    /**
     * The items a purchase includes: every required item and the optional ones chosen (unknown or required IDs
     * among the choices are ignored).
     *
     * @param list<int> $optionalIds
     * @return list<Item>
     */
    public function chosen(array $optionalIds): array
    {
        return array_values(array_filter(
            $this->items,
            static fn(Item $item): bool => !$item->optional || in_array($item->productId, $optionalIds, true),
        ));
    }

    /**
     * The optional product IDs among the given ones, in the bundle's order.
     *
     * @param list<int> $ids
     * @return list<int>
     */
    public function validChoices(array $ids): array
    {
        $optional = array_filter($this->items, static fn(Item $item): bool => $item->optional && in_array($item->productId, $ids, true));

        return array_values(array_map(static fn(Item $item): int => $item->productId, $optional));
    }

    /**
     * How many of each product one bundle includes with the given choices.
     *
     * @param list<int> $optionalIds
     * @return array<int, int> by product ID
     */
    public function units(array $optionalIds = []): array
    {
        $units = [];
        foreach ($this->chosen($optionalIds) as $item) {
            $units[$item->productId] = $item->quantity;
        }

        return $units;
    }

    /**
     * One bundle's price with the given choices, for Sum pricing: each chosen item's unit price times its
     * quantity, less the discount, to the cent. Null for a fixed-price bundle (its product's own price applies)
     * or when a chosen item has no price.
     *
     * @param array<int, float|null> $unitPrices by product ID
     * @param list<int> $optionalIds
     */
    public function price(array $unitPrices, array $optionalIds = []): ?float
    {
        if ($this->pricing === Pricing::Fixed) {
            return null;
        }
        $sum = 0.0;
        foreach ($this->chosen($optionalIds) as $item) {
            $unit = $unitPrices[$item->productId] ?? null;
            if ($unit === null) {
                return null;
            }
            $sum += $unit * $item->quantity;
        }

        return round($sum * (100.0 - $this->discount) / 100.0, 2);
    }

    /**
     * How many of the bundle the components' stock allows with the given choices: the fewest whole sets any
     * stock-managed component can fill. Null when no chosen component limits it.
     *
     * @param array<int, int|null> $stock units on hand by product ID; null (or absent) when not limited
     * @param list<int> $optionalIds
     */
    public function available(array $stock, array $optionalIds = []): ?int
    {
        $available = null;
        foreach ($this->chosen($optionalIds) as $item) {
            $units = $stock[$item->productId] ?? null;
            if ($units !== null) {
                $sets = intdiv(max(0, $units), $item->quantity);
                $available = $available === null ? $sets : min($available, $sets);
            }
        }

        return $available;
    }

    public function equals(self $other): bool
    {
        return $this->toJson() === $other->toJson();
    }

    public function toJson(): string
    {
        return json_encode([
            'pricing' => $this->pricing->value,
            'discount' => $this->discount,
            'items' => array_map(static fn(Item $item): array => $item->toArray(), $this->items),
        ], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }

    /** The bundle stored by toJson(), or null when the value is empty or isn't one. */
    public static function fromJson(mixed $json): ?self
    {
        if (!is_string($json) || $json === '') {
            return null;
        }
        try {
            $data = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        if (!is_array($data) || !is_array($data['items'] ?? null)) {
            return null;
        }
        $items = [];
        foreach ($data['items'] as $value) {
            $item = Item::fromArray($value);
            if ($item === null) {
                return null;
            }
            $items[] = $item;
        }
        $pricing = Pricing::tryFrom(is_string($data['pricing'] ?? null) ? $data['pricing'] : '') ?? Pricing::Fixed;
        $discount = $data['discount'] ?? 0.0;
        try {
            return new self($items, $pricing, is_float($discount) || is_int($discount) ? (float) $discount : 0.0);
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
