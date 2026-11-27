<?php

use App\Enums\MembershipStatus;
use App\Enums\UserRole;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    /**
     * Backfill ownership and membership for shops that predate approval.
     *
     * Decision: existing members stay active. The approval gate only applies to
     * links made from now on, so a working cashier is not logged out by a
     * deployment. The owner still gets a member list in the app and can remove
     * anyone they do not recognise -- the join dates make that review possible,
     * which is the honest alternative to guessing retroactively who consented.
     *
     * The shop creator is "the earliest user attached to the shop". There is no
     * `created_by` on shops to consult, and registration always wrote the shop
     * and its account in one transaction, so the earliest user is the creator.
     */
    public function up(): void
    {
        DB::table('users')
            ->whereNull('status')
            ->update(['status' => MembershipStatus::ACTIVE->value]);

        $unowned = [];

        DB::table('shops')
            ->whereNull('owner_user_id')
            ->orderBy('id')
            ->each(function (object $shop) use (&$unowned): void {
                $owner = DB::table('users')
                    ->where('shop_id', $shop->id)
                    ->orderBy('created_at')
                    ->orderBy('id')
                    ->first();

                if ($owner === null) {
                    // A shop created through the authenticated POST /shops
                    // path, before it was restricted, never got a user. There
                    // is nothing to promote; report it for manual follow-up
                    // instead of inventing an owner.
                    $unowned[] = $shop->id;

                    return;
                }

                DB::table('shops')
                    ->where('id', $shop->id)
                    ->update(['owner_user_id' => $owner->id]);

                DB::table('users')
                    ->where('id', $owner->id)
                    ->update([
                        'role' => UserRole::OWNER->value,
                        'status' => MembershipStatus::ACTIVE->value,
                    ]);
            });

        if ($unowned !== []) {
            Log::warning('Shops left without an owner by the membership backfill; assign one manually.', [
                'shop_ids' => $unowned,
            ]);
        }
    }

    public function down(): void
    {
        // Ownership promoted from the creator is real data, not a derived
        // index. Reverting would hand shop editing back to nobody, so this
        // migration deliberately does not undo it.
    }
};
