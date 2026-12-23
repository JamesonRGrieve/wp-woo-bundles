<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooBundles;

/** How a bundle is priced. */
enum Pricing: string
{
    /** The bundle product's own price, whatever is in it. */
    case Fixed = 'fixed';
    /** The sum of the chosen items' prices, less the bundle's discount. */
    case Sum = 'sum';
}
