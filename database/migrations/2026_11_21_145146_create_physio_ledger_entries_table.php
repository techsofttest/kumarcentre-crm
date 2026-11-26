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
        Schema::create('physio_ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_id')->constrained('patients')->cascadeOnDelete();
            $table->foreignId('referral_id')->constrained('physiotherapy_referrals')->cascadeOnDelete();
            $table->foreignId('session_id')->nullable()->constrained('physio_sessions')->nullOnDelete();
            $table->string('transaction_type', 40); // package_charge, session_charge, payment_received, advance_credit, discount, adjustment, refund, reversal
            $table->decimal('amount', 10, 2);
            $table->string('description', 255);
            $table->date('transaction_date');
            $table->string('reference_number', 50)->unique();
            $table->string('payment_method', 40)->nullable(); // cash, upi, card, bank_transfer, other
            $table->string('payment_reference', 100)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reversed_entry_id')->nullable()->constrained('physio_ledger_entries')->nullOnDelete();
            $table->text('reversal_reason')->nullable();
            $table->timestamps();

            $table->index(['patient_id', 'transaction_date']);
            $table->index(['referral_id', 'transaction_date']);
            $table->index(['transaction_type', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('physio_ledger_entries');
    }
};
