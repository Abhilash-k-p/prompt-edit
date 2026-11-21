<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // De-duplication ledger. The Pixelforge event id is the primary key, so a second delivery
        // of the same event hits a unique-constraint violation and is skipped — never recorded twice.
        Schema::create('webhook_events', function (Blueprint $table) {
            $table->string('event_id')->primary();
            $table->string('type');
            $table->uuid('generation_id')->nullable();
            $table->unsignedInteger('delivery_attempt')->nullable();
            $table->json('payload');
            $table->timestamp('received_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_events');
    }
};
