<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_keys', function (Blueprint $table): void {
            $table->string('order_id', 128)->collation('utf8mb4_bin')->primary();
        });
        Schema::create('orders', function (Blueprint $table): void {
            $table->string('order_id', 128)->collation('utf8mb4_bin')->primary();
            $table->string('store');
            $table->unsignedBigInteger('value_cents');
            $table->string('status', 32);
            $table->dateTime('created_occurred_at', 6);
            $table->dateTime('last_occurred_at', 6);
            $table->unsignedBigInteger('version');
            $table->dateTime('updated_at', 6);
            $table->index(['status', 'updated_at']);
        });
        Schema::create('inbound_events', function (Blueprint $table): void {
            $table->string('event_id', 128)->collation('utf8mb4_bin')->primary();
            $table->string('order_id', 128)->collation('utf8mb4_bin');
            $table->string('type', 32);
            $table->dateTime('occurred_at', 6);
            $table->longText('payload');
            $table->char('payload_hash', 64);
            $table->string('status', 32);
            $table->string('reason', 64)->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->dateTime('processed_at', 6)->nullable();
            $table->dateTime('received_at', 6);
            $table->string('correlation_id', 128);
            $table->index(['order_id', 'status', 'occurred_at', 'event_id'], 'inbound_order_replay');
            $table->index(['status', 'received_at']);
        });
        Schema::create('event_receipts', function (Blueprint $table): void {
            $table->id();
            $table->string('event_id', 128)->collation('utf8mb4_bin')->nullable();
            $table->string('result', 32);
            $table->string('reason', 64)->nullable();
            $table->dateTime('received_at', 6);
            $table->string('correlation_id', 128);
            $table->index(['event_id', 'received_at']);
        });
        Schema::create('outbox', function (Blueprint $table): void {
            $table->char('message_id', 64)->primary();
            $table->string('order_id', 128)->collation('utf8mb4_bin');
            $table->string('type', 48);
            $table->json('payload');
            $table->dateTime('published_at', 6)->nullable();
            $table->dateTime('created_at', 6);
            $table->dateTime('available_at', 6);
            $table->dateTime('lease_until', 6)->nullable();
            $table->uuid('claim_token')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->unique(['order_id', 'type']);
            $table->index(['published_at', 'available_at']);
        });
    }

    public function down(): void
    {
        foreach (['outbox', 'event_receipts', 'inbound_events', 'orders', 'order_keys'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
