<?php

namespace App\Support;

/**
 * Reads buying cost out of a product's variant JSON.
 *
 * Products written by the current app use `costPrice`; older rows used
 * `cost_price`. Both keys are accepted here so one call site can cover the
 * whole catalogue.
 */
final class VariantCost
{
    /**
     * The unit cost of the variant matching a sale line's size and colour.
     */
    public static function unitCost(?array $variants, ?string $size, ?string $color): float
    {
        if (! is_array($variants)) {
            return 0.0;
        }

        $wantedSize = self::normalize($size);
        $wantedColor = self::normalize($color);

        foreach ($variants as $variant) {
            if (! is_array($variant)) {
                continue;
            }

            if (self::normalize($variant['size'] ?? null) !== $wantedSize) {
                continue;
            }

            if (self::normalize($variant['color'] ?? null) !== $wantedColor) {
                continue;
            }

            return self::variantCost($variant);
        }

        return 0.0;
    }

    /**
     * Same as [unitCost], for a raw JSON column.
     */
    public static function unitCostFromJson(?string $json, ?string $size, ?string $color): float
    {
        if ($json === null || $json === '') {
            return 0.0;
        }

        $variants = json_decode($json, true);

        return is_array($variants)
            ? self::unitCost($variants, $size, $color)
            : 0.0;
    }

    /**
     * Total buying cost represented by a variant list.
     *
     * This is quantity-aware, so it is the right figure for a product's
     * opening stock or a batch of added stock.
     */
    public static function totalCost(?array $variants): float
    {
        if (! is_array($variants)) {
            return 0.0;
        }

        $total = 0.0;

        foreach ($variants as $variant) {
            if (! is_array($variant)) {
                continue;
            }

            $quantity = (int) ($variant['quantity'] ?? 0);
            if ($quantity <= 0) {
                continue;
            }

            $total += $quantity * self::variantCost($variant);
        }

        return $total;
    }

    /**
     * Average unit cost across the variants that carry a cost.
     *
     * Used when a simple product has no variant of its own and the caller
     * needs a fallback for a stock increase.
     */
    public static function averageCost(?array $variants): float
    {
        if (! is_array($variants)) {
            return 0.0;
        }

        $sum = 0.0;
        $count = 0;

        foreach ($variants as $variant) {
            if (! is_array($variant)) {
                continue;
            }

            $cost = self::variantCost($variant);
            if ($cost <= 0) {
                continue;
            }

            $sum += $cost;
            $count++;
        }

        return $count > 0 ? $sum / $count : 0.0;
    }

    public static function variantCost(array $variant): float
    {
        return (float) ($variant['costPrice'] ?? $variant['cost_price'] ?? 0);
    }

    private static function normalize(mixed $value): string
    {
        return trim((string) ($value ?? ''));
    }
}
