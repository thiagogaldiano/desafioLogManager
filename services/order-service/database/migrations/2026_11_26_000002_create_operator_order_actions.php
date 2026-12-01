<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('operator_order_actions', function (Blueprint $table): void {
            $table->char('action_key', 64)->primary();
            $table->char('fingerprint', 64);
            $table->json('result')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('operator_order_actions');
    }
};
