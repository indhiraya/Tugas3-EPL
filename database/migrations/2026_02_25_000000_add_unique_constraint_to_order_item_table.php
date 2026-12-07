<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $duplicates = DB::table('order_item')
            ->select('order_id', 'product_id')
            ->selectRaw('COUNT(*) as occurrences')
            ->whereNotNull('order_id')
            ->whereNotNull('product_id')
            ->groupBy('order_id', 'product_id')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        if ($duplicates->isNotEmpty()) {
            $list = $duplicates
                ->map(fn ($row): string => "order_id={$row->order_id}, product_id={$row->product_id} ({$row->occurrences}x)")
                ->implode('; ');

            throw new RuntimeException(
                "Tidak bisa menambah constraint unique(order_id, product_id) pada tabel order_item: ditemukan baris duplikat yang harus dibersihkan terlebih dahulu (data TIDAK diubah oleh migrasi ini): {$list}"
            );
        }

        Schema::table('order_item', function (Blueprint $table) {
            $table->unique(['order_id', 'product_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('order_item', function (Blueprint $table) {
            $table->dropUnique(['order_id', 'product_id']);
        });
    }
};
