<?php

namespace App\Enums;

/**
 * A user's relationship to the shop they are attached to.
 *
 * Stored in the existing `users.status` column, which was created with the
 * users table and read by nothing. Reusing it keeps the schema honest: there
 * is exactly one place that answers "may this person use the shop".
 *
 * `null` is treated as ACTIVE by `User::isActiveMember()` so a row written
 * before this enum existed cannot be locked out by a missed backfill.
 */
enum MembershipStatus: string
{
    /** Linked to a shop, waiting for the owner or a manager to approve. */
    case PENDING = 'pending';

    /** Normal member. Also the value every pre-existing account is given. */
    case ACTIVE = 'active';

    /** Request declined or withdrawn. The account is deactivated too. */
    case REJECTED = 'rejected';
}
