<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('physio_payment_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_entry_id')->constrained('physio_ledger_entries')->cascadeOnDelete();
            $table->foreignId('charge_entry_id')->constrained('physio_ledger_entries')->cascadeOnDelete();
            $table->decimal('allocated_amount', 10, 2);
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            $table->timestamps();

            $table->index(['payment_entry_id']);
            $table->index(['charge_entry_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('physio_payment_allocations');
    }
};
