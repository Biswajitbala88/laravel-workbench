<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Each index exists for a specific query (see doc/performance/database-indexing.md):
     *  - products.created_at       → GET /products (ORDER BY created_at DESC LIMIT 15)
     *  - orders (status, created_at) → orders:expire-unpaid and the top-products report
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->index('created_at');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['created_at']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['status', 'created_at']);
        });
    }
};
