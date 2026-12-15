<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {
            $table = 'content.homepage_sections';

            // 1. Hapus section duplikat / tidak terpakai di homepage
            DB::table($table)
                ->whereIn('section_key', ['categories', 'recommendations', 'top_reviews', 'spotlight'])
                ->delete();

            // 2. Pastikan section new_arrival bertitle "Produk Terbaru" dan tampil
            $now = now();
            $existingNewArrival = DB::table($table)->where('section_key', 'new_arrival')->first();
            if ($existingNewArrival) {
                DB::table($table)
                    ->where('section_key', 'new_arrival')
                    ->update([
                        'title' => 'Produk Terbaru',
                        'sort_order' => 4,
                        'is_visible' => true,
                        'updated_at' => $now,
                    ]);
            } else {
                DB::table($table)->insert([
                    'id' => (string) Str::uuid(),
                    'section_key' => 'new_arrival',
                    'title' => 'Produk Terbaru',
                    'sort_order' => 4,
                    'is_visible' => true,
                    'meta' => json_encode(['platform' => 'all', 'content_type' => 'product', 'selected_products' => []]),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            // 3. Rapikan urutan section dan pastikan Rekomendasi Produk paling bawah (sort_order = 99)
            $orderMap = [
                'hero' => 1,
                'kategori' => 2,
                'best_seller' => 3,
                'pilihan_brand' => 5,
                'promo_brand' => 6,
                'bundling' => 7,
                'rekomendasi' => 99,
            ];

            foreach ($orderMap as $key => $sortOrder) {
                DB::table($table)
                    ->where('section_key', $key)
                    ->update([
                        'sort_order' => $sortOrder,
                        'updated_at' => $now,
                    ]);
            }
        });
    }

    public function down(): void
    {
        // Non-destructive rollback: hanya kembalikan title new_arrival jika diperlukan
        DB::table('content.homepage_sections')
            ->where('section_key', 'new_arrival')
            ->update(['title' => 'New Arrival', 'updated_at' => now()]);
    }
};
