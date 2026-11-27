<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Give every shop a single owning account.
     *
     * Before this, ownership was inferred from `users.role = 'owner'`, a value
     * that nothing ever wrote: registration hardcoded `cashier` for everyone,
     * so `ShopController@update` rejected every request including the
     * creator's. A column is also what makes "first sign-up becomes owner"
     * enforceable -- the unique index means a shop cannot end up with two.
     */
    public function up(): void
    {
        Schema::table('shops', function (Blueprint $table) {
            // Nullable because shops created before this migration are
            // backfilled in the next one, and because `nullOnDelete` has to
            // leave the shop standing if the owning account is ever removed.
            $table->foreignId('owner_user_id')
                ->nullable()
                ->unique()
                ->after('id')
                ->constrained('users')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('shops', function (Blueprint $table) {
            $table->dropUnique(['owner_user_id']);
            $table->dropConstrainedForeignId('owner_user_id');
        });
    }
};
