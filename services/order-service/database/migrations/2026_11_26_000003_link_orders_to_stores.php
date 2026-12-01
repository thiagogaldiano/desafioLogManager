<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stores', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->collation('utf8mb4_bin')->unique();
            $table->dateTime('created_at', 6);
        });
        Schema::table('orders', function (Blueprint $table): void {
            $table->unsignedBigInteger('store_id')->nullable();
        });

        DB::statement('INSERT INTO stores (name, created_at) SELECT DISTINCT store, UTC_TIMESTAMP(6) FROM orders');
        DB::statement('UPDATE orders JOIN stores ON stores.name = orders.store SET orders.store_id = stores.id');

        Schema::table('orders', function (Blueprint $table): void {
            $table->unsignedBigInteger('store_id')->nullable(false)->change();
            $table->foreign('store_id')->references('id')->on('stores')->restrictOnDelete()->restrictOnUpdate();
        });
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn('store');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->string('store')->nullable();
        });
        DB::statement('UPDATE orders JOIN stores ON stores.id = orders.store_id SET orders.store = stores.name');
        Schema::table('orders', function (Blueprint $table): void {
            $table->string('store')->nullable(false)->change();
            $table->dropForeign(['store_id']);
            $table->dropColumn('store_id');
        });
        Schema::dropIfExists('stores');
    }
};
