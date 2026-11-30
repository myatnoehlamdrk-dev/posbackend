<?php

namespace App\Services;

use App\Models\OutflowEntry;
use App\Models\PurchaseItem;
use Carbon\CarbonInterface;

class OutflowService
{
    /**
     * Record one cash outflow. Zero-value rows are skipped so finance is not
     * polluted with entries that carry no money.
     */
    public function record(
        int $shopId,
        string $source,
        ?int $sourceId,
        ?int $productId,
        int $quantity,
        float $unitCost,
        CarbonInterface|string $occurredAt,
        ?int $createdBy = null,
        ?string $notes = null,
    ): ?OutflowEntry {
        $amount = round($quantity * $unitCost, 2);

        if ($quantity <= 0 || $amount <= 0) {
            return null;
        }

        return OutflowEntry::create([
            'shop_id' => $shopId,
            'source' => $source,
            'source_id' => $sourceId,
            'product_id' => $productId,
            'quantity' => $quantity,
            'unit_cost' => $unitCost,
            'amount' => $amount,
            'occurred_at' => $occurredAt,
            'created_by' => $createdBy,
            'notes' => $notes,
        ]);
    }

    public function recordPurchase(PurchaseItem $item, ?int $shopId = null): ?OutflowEntry
    {
        $resolvedShopId = $shopId ?? $item->shop_id;
        if ($resolvedShopId === null) {
            return null;
        }

        $quantity = (int) $item->quantity;
        $amount = (float) $item->total_price;
        $unitCost = $quantity > 0
            ? $amount / $quantity
            : (float) $item->unit_price;

        return $this->record(
            shopId: (int) $resolvedShopId,
            source: OutflowEntry::SOURCE_PURCHASE,
            sourceId: (int) $item->id,
            productId: $item->product_id ? (int) $item->product_id : null,
            quantity: $quantity,
            unitCost: $unitCost,
            occurredAt: $item->date ?? now(),
            createdBy: $item->created_by ? (int) $item->created_by : null,
        );
    }

    /**
     * Re-point an existing purchase's ledger row after an edit, so changing a
     * quantity, price or date is reflected in finance instead of leaving the
     * original amount behind.
     */
    public function syncPurchase(PurchaseItem $item, ?int $shopId = null): ?OutflowEntry
    {
        $resolvedShopId = $shopId ?? $item->shop_id;
        if ($resolvedShopId === null) {
            return null;
        }

        $quantity = (int) $item->quantity;
        $amount = (float) $item->total_price;

        if ($quantity <= 0 || $amount <= 0) {
            $this->forgetPurchase($item);

            return null;
        }

        return OutflowEntry::updateOrCreate(
            [
                'source' => OutflowEntry::SOURCE_PURCHASE,
                'source_id' => (int) $item->id,
            ],
            [
                'shop_id' => (int) $resolvedShopId,
                'product_id' => $item->product_id ? (int) $item->product_id : null,
                'quantity' => $quantity,
                'unit_cost' => $amount / $quantity,
                'amount' => $amount,
                'occurred_at' => $item->date ?? now(),
                'created_by' => $item->created_by ? (int) $item->created_by : null,
            ],
        );
    }

    public function forgetPurchase(PurchaseItem $item): void
    {
        OutflowEntry::query()
            ->where('source', OutflowEntry::SOURCE_PURCHASE)
            ->where('source_id', $item->id)
            ->delete();
    }
}
