<?php

namespace App\Models;

use App\Enums\MembershipStatus;
use App\Enums\UserRole;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    protected $fillable = [
        'shop_id',
        'name',
        'email',
        'type',
        'password',
        'phone',
        'social',
        'image',
        'image_delete_url',
        'role',
        'address',
        'status',
        'nrc_no',
        'billing_way',
        'date_of_birth',
        'gender',
        'active_status',
        'is_verified',
        'failed_attempts',
        'locked_until',
        'last_login_at',
        'last_login_ip',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'date_of_birth' => 'date',
            'active_status' => 'boolean',
            'is_verified' => 'boolean',
            'failed_attempts' => 'integer',
            'locked_until' => 'datetime',
            'last_login_at' => 'datetime',
        ];
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    /**
     * The membership status, with legacy rows (`status = null`) read as active.
     *
     * The `users.status` column predates this concept and is nullable, so every
     * account created before shop approval existed has no value there. Treating
     * null as active is what lets the backfill be a convenience rather than a
     * requirement: a missed row degrades to today's behaviour instead of
     * locking a working cashier out of the shop.
     */
    public function membershipStatus(): MembershipStatus
    {
        $value = is_string($this->status) ? trim($this->status) : '';

        return MembershipStatus::tryFrom($value) ?? MembershipStatus::ACTIVE;
    }

    public function isActiveMember(): bool
    {
        return $this->membershipStatus() === MembershipStatus::ACTIVE;
    }

    public function isPendingMember(): bool
    {
        return $this->membershipStatus() === MembershipStatus::PENDING;
    }

    /**
     * Whether this account may approve or reject people for its shop.
     *
     * Owner and manager only. This is the single definition used by the member
     * endpoints, so widening it later (a new role, a permission flag) is a
     * one-line change rather than a hunt through controllers.
     */
    public function canApproveMembers(): bool
    {
        $role = strtolower(trim((string) $this->role));

        return in_array($role, [UserRole::OWNER->value, UserRole::MANAGER->value], true);
    }

    public function isShopOwner(): bool
    {
        return strtolower(trim((string) $this->role)) === UserRole::OWNER->value;
    }

    /** True while a credential-stuffing lockout is still in force. */
    public function isLockedOut(): bool
    {
        return $this->locked_until !== null && $this->locked_until->isFuture();
    }

    /** Minutes remaining on the lockout, rounded up. Zero when not locked. */
    public function lockoutMinutesRemaining(): int
    {
        if (! $this->isLockedOut()) {
            return 0;
        }

        return (int) ceil(now()->diffInMinutes($this->locked_until, false));
    }
}
