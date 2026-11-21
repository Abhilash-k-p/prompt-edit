<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Append-only ledger; the source of truth for a user's balance. Entry types:
        //   grant    (+) free starting credit on signup
        //   purchase (+) fake "Buy credits" top-up
        //   hold     (-) estimated max reserved when a generation is submitted
        //   release  (+) hold returned once the generation reaches a terminal state
        //   settle   (-) the actual charge (provider cost * 1.25) on success
        // A successful generation nets to -actual (release + settle); a failed one nets to 0.
        Schema::create('credit_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->uuid('generation_id')->nullable();
            $table->string('type');
            $table->decimal('amount', 20, 9);        // signed
            $table->decimal('balance_after', 20, 9);
            $table->string('description')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'id']);
            $table->index('generation_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_transactions');
    }
};
