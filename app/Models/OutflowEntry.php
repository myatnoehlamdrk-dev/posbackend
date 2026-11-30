<?php

namespace App\Models;

use App\Services\DashboardService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A cash outflow caused by bringing stock into the business.
 *
 * Purchases, product creation with opening stock and later stock additions
 * all land here, so finance can total them from one place instead of trying
 * to reconstruct stock history from mutable product rows.
 */
class OutflowEntry extends Model
{
    use HasFactory;

    public const SOURCE_PURCHASE = 'purchase';
    public const SOURCE_PRODUCT_CREATE = 'product_create';
    public const SOURCE_STOCK_ADD = 'stock_add';

    protected static function booted(): void
    {
        // Finance reads these rows through the dashboard cache, so any ledger
        // write has to invalidate it just like a product or purchase write.
        static::saved(fn () => DashboardService::bust());
        static::deleted(fn () => DashboardService::bust());
    }

    protected $fillable = [
        'shop_id',
        'source',
        'source_id',
        'product_id',
        'quantity',
        'unit_cost',
        'amount',
        'occurred_at',
        'created_by',
        'notes',
    ];

    protected $casts = [
        'quantity' => 'integer',
        'unit_cost' => 'decimal:2',
        'amount' => 'decimal:2',
        'occurred_at' => 'datetime',
    ];
}
