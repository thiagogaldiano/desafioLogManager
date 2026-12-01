<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inbox', function (Blueprint $table): void {
            $table->string('message_id', 128)->collation('utf8mb4_bin')->primary();
            $table->char('payload_hash', 64);
            $table->dateTime('received_at', 6);
        });
        Schema::create('payments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('order_id', 128)->collation('utf8mb4_bin')->unique();
            $table->string('message_id', 128);
            $table->string('correlation_id', 128);
            $table->unsignedBigInteger('amount_cents');
            $table->string('status', 24);
            $table->string('idempotency_key', 160)->collation('utf8mb4_bin')->unique();
            $table->unsignedInteger('attempts')->default(0);
            $table->unsignedInteger('attempt_limit')->default(8);
            $table->boolean('uncertain')->default(false);
            $table->dateTime('next_attempt_at', 6)->nullable();
            $table->dateTime('lease_until', 6)->nullable();
            $table->uuid('claim_token')->nullable();
            $table->string('provider_reference')->nullable();
            $table->string('last_error', 64)->nullable();
            $table->dateTime('paid_at', 6)->nullable();
            $table->timestamps(6);
            $table->index(['status', 'next_attempt_at']);
            $table->index(['status', 'lease_until']);
        });
        Schema::create('payment_attempts', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('payment_id')->constrained('payments');
            $table->unsignedInteger('attempt_number');
            $table->string('outcome', 24);
            $table->string('error_code', 64)->nullable();
            $table->dateTime('started_at', 6);
            $table->dateTime('finished_at', 6)->nullable();
            $table->unique(['payment_id', 'attempt_number']);
        });
        Schema::create('payment_reconciliations', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('payment_id')->constrained('payments');
            $table->string('actor', 128);
            $table->string('result', 64);
            $table->string('provider_reference')->nullable();
            $table->dateTime('created_at', 6);
        });
    }

    public function down(): void
    {
        foreach (['payment_reconciliations', 'payment_attempts', 'payments', 'inbox'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
