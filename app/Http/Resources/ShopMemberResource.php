<?php

namespace App\Http\Resources;

use App\Enums\MembershipStatus;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One row in the shop's team list.
 *
 * Deliberately narrower than UserResource: the team screen needs identity and
 * membership, not the profile image, address, NRC or billing details that
 * belong to the person themselves. Returning less here also means a manager
 * cannot read a colleague's personal data through an endpoint they gained
 * access to only for approvals.
 */
class ShopMemberResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->id,
            'fullName' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'role' => strtolower(trim((string) $this->role)),
            // Null is active: rows written before membership status existed.
            'status' => $this->membershipStatus()->value,
            'isVerified' => (bool) $this->is_verified,
            'activeStatus' => (bool) $this->active_status,
            'joinedAt' => optional($this->created_at)->toIso8601String(),
        ];
    }

    private function membershipStatus(): MembershipStatus
    {
        return $this->resource->membershipStatus();
    }
}
