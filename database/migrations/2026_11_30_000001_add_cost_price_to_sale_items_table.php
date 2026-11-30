<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sale_items', function (Blueprint $table) {
            // Nullable on purpose: null means "no cost was known when this
            // line was sold". The finance query can then fall back to the
            // product's current variant cost for older rows, while new rows
            // keep a true historical snapshot.
            $table->decimal('cost_price', 12, 2)->nullable()->after('subtotal');
        });

        // Best-effort backfill from the product's variants. Rows whose
        // product has no matching variant cost stay null.
        DB::table('sale_items')
            ->select('id', 'product_id', 'size', 'color')
            ->whereNull('cost_price')
            ->chunkById(500, function ($rows) {
                $productIds = collect($rows)
                    ->pluck('product_id')
                    ->filter()
                    ->unique()
                    ->values()
                    ->all();

                if ($productIds === []) {
                    return;
                }

                $products = DB::table('products')
                    ->whereIn('id', $productIds)
                    ->select('id', 'variants')
                    ->get()
                    ->keyBy('id');

                foreach ($rows as $row) {
                    $product = $products->get($row->product_id);
                    if ($product === null) {
                        continue;
                    }

                    $variants = json_decode($product->variants ?? '', true);
                    if (! is_array($variants)) {
                        continue;
                    }

                    $cost = self::variantUnitCost($variants, $row->size, $row->color);
                    if ($cost <= 0) {
                        continue;
                    }

                    DB::table('sale_items')
                        ->where('id', $row->id)
                        ->update(['cost_price' => $cost]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('sale_items', function (Blueprint $table) {
            $table->dropColumn('cost_price');
        });
    }

    private static function variantUnitCost(array $variants, ?string $size, ?string $color): float
    {
        $wantedSize = trim((string) ($size ?? ''));
        $wantedColor = trim((string) ($color ?? ''));

        foreach ($variants as $variant) {
            if (! is_array($variant)) {
                continue;
            }

            if (trim((string) ($variant['size'] ?? '')) !== $wantedSize) {
                continue;
            }

            if (trim((string) ($variant['color'] ?? '')) !== $wantedColor) {
                continue;
            }

            return (float) ($variant['costPrice'] ?? $variant['cost_price'] ?? 0);
        }

        return 0.0;
    }
};
