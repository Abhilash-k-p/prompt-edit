<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_admin')->default(false)->after('email');
            // Cached balance. Source of truth is the credit_transactions ledger; this column is
            // kept in sync transactionally for fast reads. NUMERIC(20,9) => exact, no floats.
            $table->decimal('credit_balance', 20, 9)->default(0)->after('is_admin');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['is_admin', 'credit_balance']);
        });
    }
};
