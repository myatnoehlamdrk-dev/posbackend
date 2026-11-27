<?php

namespace App\Services;

use App\Models\User;

/**
 * @deprecated Ownership must come from the authenticated account. Display names
 * are not unique, so resolving an owner by name can attach a row to the wrong
 * user (and therefore the wrong shop). Kept only for backwards compatibility.
 */
class UserResolutionService
{
    /**
     * Resolve a user ID from either a direct ID or a user name.
     * Returns null if neither is provided or found.
     */
    public function resolveId(?int $userId, ?string $userName): ?int
    {
        if (!empty($userId)) {
            return $userId;
        }

        if (!empty($userName)) {
            $foundId = User::where('name', $userName)->value('id');
            if ($foundId) {
                return (int) $foundId;
            }
        }

        return null;
    }
}
