<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Roles a shop defines for itself.
     *
     * `manager`, `cashier` and `viewer` stay built in because the backend
     * checks the manager role when deciding who may approve members. Anything
     * in this table is a label: it is stored in `users.role` exactly like a
     * built-in role but grants no extra authority. That keeps a custom role
     * from silently becoming a second owner.
     *
     * The unique index is per shop, so two shops can both define "stock
     * keeper" without colliding.
     */
    public function up(): void
    {
        Schema::create('shop_roles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            // Slug written to `users.role`; `label` is what the client shows.
            $table->string('name', 50);
            $table->string('label', 60);
            $table->foreignId('created_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamps();

            $table->unique(['shop_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_roles');
    }
};
