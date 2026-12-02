<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A role the shop defined for itself, on top of the built-in three.
 *
 * Custom roles are labels only: `User::canApproveMembers()` still recognises
 * `owner` and `manager` and nothing else, so assigning somebody "Stock Keeper"
 * cannot hand them the team screen.
 */
class ShopRole extends Model
{
    use HasFactory;

    protected $fillable = [
        'shop_id',
        'name',
        'label',
        'created_by',
    ];

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * The role catalogue the Team & Access screen renders: the built-ins first,
     * then this shop's own roles.
     *
     * Returned as plain arrays rather than resources because the built-ins have
     * no database rows to wrap.
     */
    public static function catalogue(?int $shopId): array
    {
        $builtIn = [
            ['id' => 'manager', 'name' => 'manager', 'label' => 'Manager', 'builtIn' => true],
            ['id' => 'cashier', 'name' => 'cashier', 'label' => 'Cashier', 'builtIn' => true],
            ['id' => 'viewer', 'name' => 'viewer', 'label' => 'Viewer', 'builtIn' => true],
        ];

        if ($shopId === null) {
            return $builtIn;
        }

        $custom = static::query()
            ->where('shop_id', $shopId)
            ->orderBy('label')
            ->orderBy('id')
            ->get()
            ->map(fn (self $role): array => $role->toCatalogueArray())
            ->all();

        return array_merge($builtIn, $custom);
    }

    public function toCatalogueArray(): array
    {
        return [
            'id' => (string) $this->id,
            'name' => $this->name,
            'label' => $this->label,
            'builtIn' => false,
        ];
    }
}
