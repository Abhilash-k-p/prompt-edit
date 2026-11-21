<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('generations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            // Pixelforge's id (gen_...). Null until the create call returns; unique so webhook/poll
            // can upsert-correlate. We also pass our own id in metadata.local_id for early arrivals.
            $table->string('pixelforge_id')->nullable()->unique();
            $table->string('idempotency_key')->nullable()->unique();

            // queued -> processing -> succeeded | failed
            $table->string('status')->default('queued')->index();

            // Request parameters (with defaults filled in).
            $table->text('prompt');
            $table->string('size');
            $table->string('quality');
            $table->json('reference_images');
            $table->json('metadata')->nullable();

            // Up-front estimate range (max is what we hold against the user's balance).
            $table->decimal('estimated_cost_min', 20, 9);
            $table->decimal('estimated_cost_max', 20, 9);

            // Settled figures (null until a terminal webhook/poll records them).
            $table->decimal('provider_cost', 20, 9)->nullable();
            $table->decimal('user_charge', 20, 9)->nullable();

            // Rate snapshot (USD per 1M tokens) and integer token counts, taken from the settling
            // payload so provider cost matches GET /v1/usage exactly (sum tokens, then * rate).
            $table->json('rates')->nullable();
            $table->unsignedInteger('input_text_tokens')->nullable();
            $table->unsignedInteger('input_image_tokens')->nullable();
            $table->unsignedInteger('output_tokens')->nullable();
            $table->unsignedInteger('reasoning_tokens')->nullable();
            $table->unsignedInteger('total_tokens')->nullable();

            $table->text('image_url')->nullable();
            $table->timestamp('image_url_expires_at')->nullable();
            $table->json('error')->nullable();

            $table->timestamp('queued_at')->nullable();
            $table->timestamp('started_at')->nullable();
            // UTC completion time; drives admin-report day grouping to match Pixelforge billing.
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('settled_at')->nullable();

            $table->timestamps();

            $table->index('completed_at');
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('generations');
    }
};
