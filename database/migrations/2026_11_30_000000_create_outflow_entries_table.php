<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('outflow_entries', function (Blueprint $table) {
            $table->id();
            // No foreign keys: TiDB does not enforce them and the rest of the
            // schema deliberately avoids adding decorative constraints.
            $table->unsignedBigInteger('shop_id');
            $table->string('source', 32);
            $table->unsignedBigInteger('source_id')->nullable();
            $table->unsignedBigInteger('product_id')->nullable();
            $table->integer('quantity')->default(0);
            $table->decimal('unit_cost', 12, 2)->default(0);
            $table->decimal('amount', 14, 2)->default(0);
            $table->dateTime('occurred_at');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['shop_id', 'occurred_at']);
            // Purchase and product-create rows have a stable source id, so a
            // retry cannot write the same cash outflow twice. Stock additions
            // leave source_id null (several additions can share a product).
            $table->unique(['source', 'source_id']);
        });

        // Existing purchase rows predate the ledger. Copy them so finance
        // keeps showing the purchase history already on record.
        DB::table('purchase_items as p')
            ->leftJoin('users as u', 'u.id', '=', 'p.user_id')
            ->select(
                'p.id',
                'p.shop_id',
                'p.quantity',
                'p.unit_price',
                'p.total_price',
                'p.date',
                'p.created_by',
                'u.shop_id as user_shop_id',
            )
            ->orderBy('p.id')
            ->chunk(500, function ($rows) {
                $entries = [];

                foreach ($rows as $row) {
                    $shopId = $row->shop_id ?? $row->user_shop_id;
                    if ($shopId === null) {
                        continue;
                    }

                    $amount = (float) ($row->total_price ?? 0);
                    if ($amount <= 0) {
                        continue;
                    }

                    $quantity = (int) ($row->quantity ?? 0);
                    $entries[] = [
                        'shop_id' => $shopId,
                        'source' => 'purchase',
                        'source_id' => $row->id,
                        'product_id' => null,
                        'quantity' => $quantity,
                        'unit_cost' => $quantity > 0
                            ? round($amount / $quantity, 2)
                            : (float) ($row->unit_price ?? 0),
                        'amount' => $amount,
                        'occurred_at' => $row->date,
                        'created_by' => $row->created_by,
                        'notes' => null,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
                }

                if ($entries !== []) {
                    DB::table('outflow_entries')->insertOrIgnore($entries);
                }
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('outflow_entries');
    }
};
