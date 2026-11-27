<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Shop extends Model
{
    use HasFactory;

    protected $fillable = [
        'owner_user_id',
        'shop_image',
        'shop_name',
        'shop_type',
        'shop_physical_address',
        'owner_name',
        'owner_email',
        'owner_phone',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /**
     * The account that owns this shop.
     *
     * The authority for "who is the owner" is this column, not
     * `users.role = 'owner'`. The role string is convenient for the client and
     * for `User::isShopOwner()`, but it is not unique and it is writable from
     * admin endpoints; an owned-shop relationship has to be one row to one
     * shop, which is what the unique index on this column enforces.
     *
     * `owner_name` / `owner_email` on this table are free-typed contact details
     * from the sign-up form and may belong to somebody else entirely. Never use
     * them to decide who may manage the shop.
     */
    public function ownerUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }
}
